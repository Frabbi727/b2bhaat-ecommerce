# F. Risk Assessment

**Severity:** Critical = financial loss, security breach or data corruption · High = wrong business workflow or serious operational issue · Medium = scalability, maintainability or UX problem · Low = minor improvement.
**Evidence:** *Probe* = a test in `tests/Feature/WholesaleAudit/` asserts the defect and passed on 2026-11-18 · *Traced* = followed in code, not reproduced by a test.
`WA-*` IDs come from the 2026-11-14 wholesale audit and were re-checked today. `AR-*` IDs are new in this audit.

## Critical

| ID | Finding | Evidence | Failure scenario |
|---|---|---|---|
| WA-CHK-02 | Negative cart quantity from the catalog quick view lowers the order total. | Probe `CheckoutProbeTest::test_wa_chk_02…`; `ProductCatalog.php:71,163,194`; no guard in `CartSessionService::putItem` (`:107-206`); negative lines are skipped by stock reservation (`StockReservationService.php:84`) | Buyer adds 10 × ৳250, then a −9 line through the quick view: pays ৳250 for 10 units. Seller subtotal, commission, escrow and journals are all understated. |
| WA-PRC-01 | A normal wholesale add merges into an accepted RFQ line and inherits the quoted price, skipping the MOQ. | Probe `PricingProbeTest::test_wa_prc_01…`; `CartSessionService.php:146-149,168-171` | A ৳70 quote for 40 units lets the buyer add any number at ৳70 instead of ৳110/95/85. |

## High

| ID | Finding | Evidence | Failure scenario |
|---|---|---|---|
| WA-CHK-01 | Coupon validated by code from a browser-held array, then redeemed and stored by the id from the same array. | Probe `CheckoutProbeTest::test_wa_chk_01…`; `CheckoutComponent.php:70,354,357-371,407-409,460-467` | Send a limited coupon's code with another coupon's id: the discount applies every time and the limited coupon never fills. |
| WA-PRC-02 | Wholesale eligibility is checked only at add-to-cart, never at checkout. | Probe `test_wa_prc_02…`; `CheckoutComponent.php:288-318` | A buyer whose trade-licence approval was withdrawn still checks out at wholesale prices. |
| WA-PRC-03 | Accepting a quote on a product with options adds a line with `variation_id = null`: no option named, **no stock deducted**. | Probe `test_wa_prc_03…`; `QuotationController.php:98-104`; `OrderSplitterService.php:109-119` | 60 units sold without leaving inventory; the seller doesn't know which colour or size to send. |
| WA-ORD-01 | Sellers and admins cannot cancel or decline a parcel. | Traced: only callers are `OrderTracking.php:201,227` and payment reject/expiry | A COD parcel the seller can't fill sits "unfulfilled" forever, holding stock; support has no tool. |
| AR-01 | The test suite runs on SQLite in memory, but production is PostgreSQL. `lockForUpdate()` does nothing on SQLite, and the journal triggers and partial unique indexes exist only on PostgreSQL. A few tests skip themselves when not on PostgreSQL. | `phpunit.xml:27-28`; `JournalDatabaseGuardsTest.php:126`, `PaymentExpiryRunTest.php:129`, `PerformanceIndexRebuildTest.php:28` | A change that breaks a row lock, a trigger or a PostgreSQL-only query passes CI and fails in production. All concurrency guarantees (stock, coupons, payouts) are untested. |

## Medium

| ID | Finding | Evidence | Impact |
|---|---|---|---|
| AR-02 | A delivered parcel can be moved to `returned` at any time, including after escrow release and outside the 48 h return window. Doing so refunds the buyer in full and debits the seller. | `CourierStatusService.php:39` (`delivered → ['returned']`), `:112-114`; reachable from the courier webhook | A late or mistaken courier "returned" event reverses a settled sale; the seller's balance goes negative. |
| AR-03 | `CourierStatusService::updateStatus` (webhook and admin path) has no payment-clearance check, unlike `handOver`. An MFS parcel still awaiting verification can be moved `unfulfilled → shipped → delivered`, which calls `holdInEscrow` for an unpaid order. | `CourierStatusService.php:76-115` vs `:140-142`; `handleDeliveredSettlement` `:217-228` | Escrow is held, and released 48 h later, for money never received. Needs a signed courier call addressing the parcel by `sub_order_number`. |
| AR-04 | Coupon usage is never given back on cancellation, payment rejection or expiry. | `CouponService.php:103` only increments; no decrement anywhere | A buyer whose order is cancelled has used up a one-per-customer coupon. Owner should decide the policy. |
| AR-05 | When every parcel is cancelled or returned, the payment status becomes `refunded` although the refund is only recorded as pending (paid out manually later). | `OrderStatusReconciler.php:62-69` vs `RefundResource::markPaid` | Buyer and staff see "Refunded" before any money is sent. |
| AR-06 | The hourly escrow job loads **every** delivered parcel ever, then runs 2–3 queries per parcel. | `ReleaseDeliveredEscrowCommand.php:49-94` | Grows linearly forever. With 100k delivered parcels it is ~300k queries per hour on shared hosting. |
| AR-07 | `sub_orders.tracking_number` has no index and no per-courier uniqueness; the webhook and tracking search look it up. | `…000005…:43`; `CourierWebhookController.php:42-49`; `OrderTracking.php:147` | Slow webhooks at scale; a reused tracking number updates the wrong parcel. |
| AR-08 | No stock-movement ledger. Stock is one mutable integer; adjustments are in the audit log only. | `StockReservationService`, `StockAdjustmentService.php:54-66` | Stock disputes can't be answered or stock rebuilt. |
| AR-09 | No database `CHECK` on `order_items.quantity > 0`, `unit_price >= 0`, or `stock_quantity >= 0`. | migrations `…000004…:45`, `…000005…:56-57` | No last line of defence against WA-CHK-02-type bugs. |
| AR-10 | Wallet ↔ ledger reconciliation runs only when an admin presses the button. | `FinancialReconciliationPage`; no schedule in `routes/console.php` | A drift is found weeks later, if at all. |
| AR-11 | Deleting a seller user cascades their billing, subscription, suspension and seller-books history. | DB-4 in Part C | Loss of financial history for sellers without orders. |
| AR-12 | The cancel/restock/flash-release/log/reconcile sequence is copied in 5 places. | `OrderDisputeService.php:72-104,287-312`; `PaymentVerificationService.php:123-156`; `CourierStatusService.php:183-198`; `ReleaseExpiredStockReservationsCommand.php:91-125` | A fix applied to one copy is missed in the others (e.g. the RFQ null-variation gap applies to all five). |
| AR-13 | Prepaid orders book shipping as revenue at payment; COD books it at delivery. Commission is deferred to delivery in both. | `OrderPaymentJournalHandler.php:81-104` vs `CodDeliveryJournalHandler.php:77-87` | The income statement shows shipping revenue for parcels not yet shipped (and later reversed on cancel). |
| AR-17 | Delivery fee is flat per parcel (no weight or quantity). Lots over the free-shipping threshold (৳10,000 default) ship free, and under the owner's rule the courier charge is the platform's expense. | `ShippingCalculatorService.php:97-113` | A heavy wholesale lot (e.g. 40 kg outside Dhaka) costs the platform more in courier charges than its 5% commission earns. Owner decision needed. |
| AR-19 | Header search is `ILIKE '%term%'` across title, SKU, model, description, brand, category, store name and variation SKU. | `HeaderSearch.php:55-69` | Sequential scans; slow beyond a few tens of thousands of products. |
| WA-CHK-03 | No idempotency on Place order (double tap, two tabs). | `CheckoutComponent.php:279-505` | Two identical orders and two stock deductions. |
| WA-ORD-02 | A seller's rejection of a return is final; the admin can't overturn it. | Probe `LifecycleProbeTest::test_wa_ord_02…`; `OrderDisputeService.php:224-226` | No buyer recourse for damaged lots. |
| WA-ORD-03 | An approved replacement takes no stock, records no shipment and doesn't delay escrow. | Probe `test_wa_ord_03…`; `OrderDisputeService.php:248-260` | Stock overstated; seller paid before the replacement ships. |
| WA-MNY-02 | Partial-return commission given back pro-rata, not at the line's own rate. | Probe `MoneyFlowProbeTest::test_wa_mny_02…`; `PartialReturnService.php:211-215` | Mixed-rate parcels mis-credit the seller (Part D, Example 7). |
| WA-PRC-04 | A quote is marked accepted before the cart add; a failed add leaves an accepted quote with no order. | Probe `test_wa_prc_04…` | Buyer loses the negotiated price. |
| WA-ADM-01 | One `super_admin` role holds every money power; no second approver for payouts or refunds. | `User.php:226-228` | One compromised login can pay out balances. |
| WA-ADM-02 | Status label "Confirmed & Paid" shown on unpaid COD and MFS orders. | `SystemLookupSeeder.php:32` | Staff may treat unpaid lots as paid. |
| WA-ADM-03 | ~20 views format timestamps in UTC while panels show Dhaka time. | see wholesale register | Orders between 00:00 and 06:00 Dhaka show the previous day on invoices. |

## Low

| ID | Finding | Evidence |
|---|---|---|
| AR-14 | `inventory:release-expired-reservations` (every 5 min) can't match any order: checkout always moves orders to `confirmed` in the creating transaction. | `CheckoutComponent.php:433-456`; command `:62-66` |
| AR-15 | Refund reference (TrxID) not unique, unlike payouts. | `refunds.reference`; `RefundResource.php:86-103` |
| AR-16 | No packing or "processing" step in production; buyers can cancel for 24 h even after the seller has packed. | `CourierBookingService.php:30-32`; `OrderDisputeService.php:43-46` |
| AR-18 | Cache, session and queue all use the database driver; checkout `render()` recomputes shipping 4× and re-validates the coupon several times per request. | `.env.example:39-52`; `CheckoutComponent.php:620-655` |
| AR-20 | Refund-to-original-method is manual (expected without a gateway). | `RefundResource` |
| AR-21 | Admin orders list has a `CreateAction` that the policy always hides (dead UI). | `ListOrders.php:16`; `OrderPolicy::create` |
| WA-MNY-03 | Splitter takes order shipping and discount from the caller and doesn't check them against the parcels. | Probe `test_wa_mny_03…` |
| WA-MNY-04 | Remaining float rounding steps (max ৳0.01). | Part D.4 |
| WA-SEC-01 | Coupon codes can be guessed without throttling. | Probe `SecurityProbeTest::test_wa_sec_01…` |
| WA-PRC-05/06, WA-ORD-04, WA-ADM-04/05/06 | See `documents/audit-2026-11-wholesale/ISSUE_REGISTER.md`. | |

## Owner-deferred (not defects)

VAT/BIN and tax; payment gateway; courier API (courier parcels are completed through the admin "Record update" screen until then).

## Checked and found sound

Seller data isolation across all seller resources and controllers · courier webhook signature, timestamp and replay protection · MFS TrxID uniqueness (app + DB) · escrow hold/release/refund idempotency (unique indexes) · payout double-disbursement protection · journal immutability and balance (PostgreSQL triggers) · stock deduction under row lock in a fixed lock order · price, rate and cost snapshots on order lines · order status derived from parcels · mock gateway unreachable in production · handover-code brute-force limit · OTP hashing.
