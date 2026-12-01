# D. Financial Calculation Documentation

All amounts are BDT (৳). The database stores `decimal(12,2)`. Line totals and subtotals are added in **integer poisha** (`Money::poisha`, `Money::lineTotal`, `Money.php:27-50`). The remaining float steps are listed in D.4.

## D.1 Formula catalogue (as implemented)

| Value | Formula | Where |
|---|---|---|
| Unit price (retail) | tier price for the line quantity, replaced by the live flash price when one applies | `CartSessionService::putItem/linePricing`, `FlashSalePricing::retailLinePrice` |
| Unit price (wholesale) | tier price for the **lot total** (all variations of the product) | `repriceWholesaleGroup` |
| Unit price (RFQ) | the accepted quoted price, never re-priced | `putItem` (`is_quoted`) |
| Line total | `poisha(unit_price) × quantity / 100` | `Money::lineTotal` |
| Seller subtotal `S_k` | Σ line totals of seller k | `OrderSplitterService.php:199-203` |
| Order subtotal `S` | Σ `S_k` | `CartSessionService::getSubtotal` |
| Coupon discount `D` | fixed: `min(value, S)`; percent: `min(round(S × p/100, 2), cap, S)` | `Coupon::calculateDiscount` |
| Parcel delivery fee `F_k` | 0 if `S_k ≥ threshold_k`, else seller zone rate, else admin zone default | `ShippingCalculatorService` |
| Order total `T` | `max(0, round(S + ΣF_k − D, 2))` | `OrderSplitterService.php:147` |
| Commission `C_k` | `round(Σ line_poisha × rate_line/100) / 100`, rate fixed per line at order time | `:205-224` |
| Coupon share `D_k` | `round(D × S_k / S, 2)`; the parcel with the largest `S_k` takes the remainder | `SubOrder::allocatedDiscount` |
| Buyer pays per parcel `P_k` | `S_k + F_k − D_k` (Σ `P_k` = `T`) | `SubOrder::paidAmount` |
| COD to collect | `P_k` for COD, 0 for prepaid | `SubOrder::codCollectAmount` |
| Seller net `N_k` | `S_k − C_k` | `SubOrder::getNetEarningsAttribute` |
| Seller payable `Y_k` | `N_k` (+ `F_k` if self-delivered) | `SubOrder::sellerPayableAmount` |
| Self-collected COD charge | `P_k − Y_k` = `C_k − D_k` (negative = credit to seller) | `EscrowLedgerService::settleSelfCollectedCod` |
| Partial-return line | goods `g = unit × qty`; commission back `C_k × g/S_k`; coupon back `D_k × g/S_k`; seller loses `g − commission back`; buyer gets `g − coupon back`; `F_k` refunded only with the final return; the final return takes all remainders | `PartialReturnService::priceLines` |
| Cancellation / whole return refund | `P_k` (only if the order is `paid`) | `RefundRecorder::recordIfPaid` |
| Platform revenue (per parcel) | `C_k` + `F_k` (courier-delivered) − `D_k` (coupon expense) − courier charge (at remittance) − gateway fee (at transfer) | journal handlers, `SettlementService` |
| Tax / VAT | always 0 (owner-deferred) | `OrderSplitterService.php:162` |

**Not implemented (no field, no formula):** seller-funded discounts, platform campaign discounts other than coupons, stacked coupons, per-order gateway charges (booked only at transfer), partial payments or deposits, per-listing fees, fixed per-order fees. Flash-sale prices simply lower `unit_price`, so **the seller funds a flash discount** and commission is charged on the discounted price.

## D.2 Worked examples

Defaults used: retail commission 10%, wholesale commission 5% (a plan rate), delivery fee ৳70 inside Dhaka per parcel, free-shipping threshold ৳10,000, escrow 48 h. Courier charge assumed ৳60 per parcel.

### Example 1: the three-product, two-seller order (COD, courier, ৳350 fixed coupon)

| | Seller 1 (A ৳1,000 + C ৳500) | Seller 2 (B ৳2,000) | Order |
|---|---:|---:|---:|
| Subtotal `S_k` | 1,500.00 | 2,000.00 | **3,500.00** |
| Delivery fee `F_k` | 70.00 | 70.00 | 140.00 |
| Coupon share `D_k` (350 × S_k/S; S2 holds the remainder) | 150.00 | 200.00 | 350.00 |
| **Buyer pays / COD to collect `P_k`** | **1,420.00** | **1,870.00** | **3,290.00** |
| Commission `C_k` (10%) | 150.00 | 200.00 | 350.00 |
| Seller net = seller payable `N_k` | **1,350.00** | **1,800.00** | 3,150.00 |

Customer payable: 3,500 + 140 − 350 = **৳3,290**.
Platform revenue: commission 350 + delivery fees 140 − coupon 350 − courier charges 120 = **৳20**.
Check: 3,290 cash in = 3,150 to sellers + 120 to couriers + 20 platform. ✔

Journal at delivery, Seller 1 parcel (`CodDeliveryJournalHandler::recordCourierCodDelivery`):

| Account | Dr | Cr |
|---|---:|---:|
| courier_cod_receivable | 1,420.00 | |
| promotional_discount_expense | 150.00 | |
| seller_escrow_payable | | 1,350.00 |
| commission_revenue | | 150.00 |
| shipping_service_revenue | | 70.00 |
| **Total** | **1,570.00** | **1,570.00** |

Then +48 h: Dr seller_escrow_payable 1,350 / Cr seller_wallet_payable 1,350. At courier remittance: Dr bank 1,360 + Dr courier_delivery_expense 60 / Cr courier_cod_receivable 1,420.

### Example 2: same order, bKash (prepaid)

At admin verification (`OrderPaymentJournalHandler::recordPrepaidPayment`), one entry for the order:

| Account | Dr | Cr |
|---|---:|---:|
| gateway_clearing | 3,290.00 | |
| promotional_discount_expense | 350.00 | |
| seller_escrow_payable (S1 1,350 + S2 1,800) | | 3,150.00 |
| deferred_commission_revenue (150 + 200) | | 350.00 |
| shipping_service_revenue (70 + 70) | | 140.00 |
| **Total** | **3,640.00** | **3,640.00** |

At each delivery: Dr deferred_commission_revenue / Cr commission_revenue. **Observation:** shipping is recognised as revenue at payment, before the parcel moves, while commission waits for delivery (see F, ACC finding).

### Example 3: Seller 1 delivers it themselves, COD

The seller collects ৳1,420 at the door. Seller payable `Y_1` = 1,350 + 70 = 1,420. Charge to the seller = `P_1 − Y_1` = 1,420 − 1,420 = **৳0** (commission 150 − coupon share 150). With no coupon the seller would be charged ৳150 against their available balance, and if that leaves the balance below zero the COD-deficit billing takes over after 7 days.

### Example 4: partial return of product C (৳500) from Seller 1

Share = 500 / 1,500 = 1/3. Commission back = 150 × 1/3 = 50.00. Coupon back = 150 × 1/3 = 50.00.

| | Amount |
|---|---:|
| Buyer refund (500 − 50); delivery fee not refunded (not the final return) | **450.00** |
| Seller loses (500 − 50 commission back) | **450.00** |
| Platform: commission given up 50, coupon expense recovered 50 | 0.00 |

If the escrow was still held, the hold drops by 450. If already released, `available_balance` drops by 450 and may go negative (`EscrowLedgerService::reversePartialReturn`). If product A comes back later (the final return), it takes the remainder: goods 1,000, commission 100, coupon 100, **plus the ৳70 delivery fee**, so the buyer gets 1,000 − 100 + 70 = ৳970.

### Example 5: buyer cancels Seller 2's parcel before dispatch (prepaid)

Refund row = `P_2` = **৳1,870** (`RefundRecorder`). Escrow hold of 1,800 is reversed (`refundCancelledEscrow`), and the journal moves the commission and delivery fee back out. Seller 1's parcel is unaffected. **The coupon use is not given back** (`CouponService` only ever increments `used_count`).

### Example 6: wholesale tier order

Tiers: 50–99 @ ৳110, 100–249 @ ৳95, 250+ @ ৳85. Buyer orders 70 red + 50 blue = lot 120, so every line is priced at ৳95.

| | Amount |
|---|---:|
| Subtotal 120 × 95 | 11,400.00 |
| Delivery (11,400 ≥ 10,000 threshold) | 0.00 |
| Commission 5% | 570.00 |
| Seller net | 10,830.00 |
| Order total (COD allowed up to ৳50,000) | 11,400.00 |

Removing 30 units (lot 90) re-prices every line to ৳110: 90 × 110 = 9,900, which is below the threshold, so the ৳70 fee returns.

### Example 7: mixed-rate parcel and the partial-return commission defect (WA-MNY-02)

One seller parcel: retail line ৳1,000 @ 10% = 100, wholesale line ৳3,000 @ 5% = 150. `C_k` = 250, `S_k` = 4,000. The buyer returns the retail line.

| | Today (pro-rata) | At the line's own rate |
|---|---:|---:|
| Commission given back | 250 × 1,000/4,000 = **62.50** | **100.00** |
| Seller loses | 937.50 | 900.00 |
| Effective rate on the kept wholesale line | (250 − 62.5)/3,000 = 6.25% | 5.00% |

### Example 8: percentage coupon rounding

10% on S = ৳3,333.33 → 333.333 → `round(…, 2)` = ৳333.33. Two parcels of 1,111.11 and 2,222.22: shares 111.11 (rounded) and 333.33 − 111.11 = 222.22 (remainder). Σ = 333.33. ✔

## D.3 Accuracy checks performed (findings)

| Check | Result |
|---|---|
| Double deduction of the coupon from the seller | **None.** Seller net = `S_k − C_k`; the coupon is platform expense. |
| Self-collected COD charge | **Correct.** Equals `C_k − D_k` algebraically, and the wallet row and journal mirror each other (`CodDeliveryJournalHandler.php:107-171`). |
| Σ parcel payments = order total | **Holds** (remainder rule), as long as the order's `shipping_amount` equals Σ `F_k`. That is true for checkout today, but the splitter does not check it (WA-MNY-03). |
| Journals balance | Enforced by the PostgreSQL trigger at posting (`…journal_integrity_guards.php:64-74`). |
| Wallet ↔ ledger agreement | Checkable on demand (`AccountingReconciliationService::verifySellerWallet`). Not scheduled. |
| Escrow released twice | **Prevented:** unique `(sub_order_id, transaction_type)` + `findTransaction` + idempotency key. |
| Payout paid twice / TrxID reused | **Prevented:** row lock, status check, `Cache::lock`, TrxID lookup in posted journals. |
| Refund recorded twice | Whole-parcel: unique `refunds.sub_order_id` + `firstOrCreate`. Partial: unique `return_request_id`. **But** one refund TrxID can be reused across refunds (DB-7). |
| Negative quantities | **Not prevented** (WA-CHK-02): `10 × 250 + (−9) × 250 = ৳250` for 10 units. |
| Partial-return commission at mixed rates | **Inaccurate** (Example 7, WA-MNY-02). |

## D.4 Rounding and floating point (findings)

- **Exact (integer poisha):** line totals, subtotals, seller subtotals, the shipping calculator's vendor subtotal.
- **Float then `round(…, 2)`:** coupon percentage (`Coupon.php:124`), coupon shares (`SubOrder.php:163`), commission accumulator (`OrderSplitterService.php:213`, float poisha then `round`), partial-return shares (`PartialReturnService.php:212-215`), order total (`:147`), wallet `increment/decrement` with PHP floats against `decimal` columns.
- Maximum error is ৳0.01 at an exact half-poisha. The remainder rules keep totals consistent. **Recommendation:** move these to `Money::poisha` integer arithmetic with an explicit half-up rule (WA-MNY-04). Low priority.
