# E. Architecture Gap Analysis

**Status key:** ✅ Implemented (traced end to end) · 🟡 Partial (works, with a gap) · ❌ Missing · ⏸ Owner-deferred · 🧪 Exists only for local/testing.

## E.1 Multi-vendor order architecture (questions from the brief)

| # | Question | Answer from code |
|---|---|---|
| 1 | One parent order with multiple seller orders? | ✅ Yes. `orders` 1 → N `sub_orders`, one per `product.seller_id` (`OrderSplitterService.php:168-244`). |
| 2 | Does each seller receive an independent order? | ✅ Yes. Own number (`…-A`, `…-B`), own subtotal, commission, delivery fee and status; seller panel scoped by `seller_id`. Sellers see only their own lines on the invoice (`InvoiceController.php:40-47`). |
| 3 | Can sellers independently accept, reject, process, ship? | 🟡 **Ship: yes** (each parcel its own state machine). **Accept / reject / processing: no** (no actions exist; `processing` is reachable only through the local-only pickup booking). |
| 4 | Can one seller's order be cancelled without affecting another? | 🟡 Yes for the **buyer** (`cancelSubOrder` per parcel). **No seller or admin cancel at all** (WA-ORD-01). |
| 5 | Shipping for multiple sellers? | ✅ One fee per seller parcel, with that seller's own threshold and rates (`ShippingCalculatorService`). |
| 6 | Different delivery statuses per seller? | ✅ Yes. The order status is derived (`OrderStatusReconciler`). |
| 7 | Commission per seller? | ✅ Per line at the seller's rate for the channel, summed per parcel, rate snapshot per line. |
| 8 | How is the customer's payment distributed? | ✅ Per parcel: `P_k = S_k + F_k − D_k`. Seller gets `S_k − C_k` (+`F_k` if self-delivered), held 48 h after delivery. Platform keeps `C_k` + courier `F_k` − coupon. |
| 9 | Refunds per seller? | ✅ Per parcel (cancel, RTO, whole return) and per item (partial return), each reversing only that seller's escrow or wallet. |
| 10 | Final payable per seller? | ✅ Wallet `available_balance` = Σ releases − payouts − reversals − self-collected COD charges ± bill payments; may go negative, which triggers COD-deficit billing. |

**Verdict:** the database structure **does** support multi-vendor orders properly. What's missing is **workflow** (seller decline, admin cancel), not structure.

## E.2 Area-by-area comparison

| Area | Current implementation | Status | Recommended practice | Gap |
|---|---|---|---|---|
| **Catalog & approval** | Every new product and price change goes through admin approval (`ProductApprovalService`); SKU unique | ✅ | Same | — |
| **Cart** | Session cart, server-side pricing, cumulative tiers, lot MOQ | 🟡 | Server-side cart with input guards at one choke point | Quantity ≥ 1 not enforced (WA-CHK-02); quoted-line merge (WA-PRC-01) |
| **Pricing** | Retail tiers + flash price; wholesale lot tiers; RFQ quotes | 🟡 | Price recomputed server-side from catalog at order time | Splitter trusts cart `unit_price`; wholesale eligibility not re-checked (WA-PRC-02) |
| **Coupons** | One platform-funded coupon per order, locked redeem | 🟡 | Coupon taken from server state only; usage restored on cancellation (if policy says so); throttled | Browser-supplied id (WA-CHK-01); usage never restored (AR-04); no throttle (WA-SEC-01) |
| **Campaign / seller discounts** | Flash sale only (lowers unit price; seller-funded) | 🟡 | Explicit funding split (seller vs platform) per discount | No seller coupons, no platform-funded campaign price |
| **Checkout** | Validated, transactional, guest OTP | 🟡 | Idempotent submit (token or lock) | Double submit (WA-CHK-03) |
| **Stock** | Deducted at order under row lock in fixed lock order; restored on cancel, RTO and returns | 🟡 | Same, plus a movement ledger and DB `CHECK >= 0` | No movement ledger (AR-08); no DB constraint (AR-09); RFQ on a variant product reserves nothing (WA-PRC-03); replacement takes no stock (WA-ORD-03) |
| **Reservation vs deduction** | One step: stock is decremented at order creation, before payment | ✅ (by design) | Reserve-then-commit only matters with gateway payment windows | The 15-min "expired reservation" job never matches an order (AR-14) |
| **Payments** | COD; manual bKash/Nagad verified by admin; 72 h expiry | ⏸ | Gateway with server-side verification, webhook signature, `payments` table | No gateway (owner decision D8) |
| **Payment state machine** | unpaid → awaiting_verification → paid / failed / expired; paid → refunded (derived) | 🟡 | Explicit transitions table, as for fulfilment | `refunded` is set when a refund is only owed (AR-05); no partially_refunded |
| **Duplicate payment protection** | Row lock + status check + journal idempotency key + unique TrxID | ✅ | Same | — |
| **Order can become paid without verification?** | Only through (a) mock gateway (local/testing only), (b) COD delivery (by design), (c) admin verification | ✅ | — | See AR-03: an unpaid parcel can still be moved to delivered by the courier webhook, which holds escrow |
| **Fulfilment** | State machine with allowed transitions, row locks, payment gate on hand-over | 🟡 | Same gate on every path | Webhook path skips the payment gate (AR-03); `delivered → returned` at any time (AR-02) |
| **Shipping zones** | 3 zones, district list, per-seller override (2 zones), per-seller free threshold | 🟡 | Rates by weight band × zone; remote surcharge | No weight or quantity pricing; heavy wholesale lots ship "free" at the platform's courier cost (AR-17) |
| **Courier integration** | Manual tracking number; signed webhook; admin "Record update" | ⏸ | Courier API booking + webhook | Deferred by owner |
| **Self-delivery** | Handover code, rate-limited, seller keeps fee | ✅ | Same | — |
| **Delivery failure / RTO** | `returned` restores stock, reverses escrow, records refund if paid | ✅ | Same, plus a failed-attempt state | No "delivery failed / reattempt" state |
| **Cancellation** | Buyer only, ≤ 24 h, before dispatch | 🟡 | Buyer, seller (decline with reason), admin (any undelivered state), reason codes, `cancelled_by` | Seller/admin missing (WA-ORD-01) |
| **Returns** | Whole and partial, seller decides, 48 h window = escrow window | 🟡 | Seller decides, buyer can escalate, admin arbitrates | No appeal (WA-ORD-02); replacement not modelled (WA-ORD-03); commission back pro-rata not per line (WA-MNY-02) |
| **Refunds** | Refund rows; admin pays manually and records method + reference; journaled | 🟡 | Refund to original method (gateway API when available); unique reference | Reference not unique (DB-7); one admin approves alone (WA-ADM-01) |
| **Escrow** | Per-parcel hold, 48 h release, blocked by pending return; idempotent | ✅ | Same | Release job scans every delivered parcel forever (AR-06) |
| **Seller payouts** | Request ≥ ৳500, overdue bill blocks, admin disburses with unique TrxID | ✅ | Plus maker-checker above a threshold | WA-ADM-01 |
| **Commission** | Per-seller custom → plan terms snapshot → profile → default; per channel | ✅ | Same; per-category optional | Per-category removed by owner (MON-16) |
| **Monetization** | Subscription fee, listing limit + add-on packs, commission %, manual fee, COD-deficit bill, grace + suspension | ✅ | — | No per-listing fee, no fixed per-order fee (no field). Adding them needs a new invoice type or a sub-order fee column, not a redesign |
| **Platform books** | Double-entry GL, immutable on PostgreSQL, period locks, statements, trial balance | ✅ | Same | Shipping revenue timing differs prepaid vs COD (AR-13); reconciliation not scheduled (AR-10) |
| **Seller books** | Projected seller ledger + manual entries | ✅ | — | — |
| **Tax / VAT** | None | ⏸ | — | Owner-deferred |
| **Security: seller isolation** | Every seller resource and controller scoped by `seller_id` (checked: SubOrders, Products, Returns, RFQs, Wallets, Wallet tx, Journals, Accounts, Activities, labels, invoices) | ✅ | — | — |
| **Security: input trust** | Most inputs validated; some Livewire public props trusted | 🟡 | `#[Locked]` or server state for every money-bearing value | WA-CHK-01, WA-CHK-02 |
| **Security: admin** | One `super_admin` role holds every power | 🟡 | Roles split (finance / catalog / support), maker-checker | WA-ADM-01 |
| **Webhooks** | HMAC + timestamp + replay cache | ✅ | Plus per-courier secret and courier ↔ parcel match | Webhook can address any parcel by `sub_order_number` |
| **Audit trail** | `Auditable` trait, append-only `audit_logs`, request context | ✅ | — | — |
| **Notifications** | SMS direct (after commit), email queued | ✅ | — | — |
| **Testing** | 169 test files; probes for open defects | 🟡 | Business tests + concurrency + PostgreSQL CI | Suite runs on SQLite: locks and triggers untested (AR-01) |
| **Performance** | Indexed FKs and statuses, eager loading, lazy-loading test | 🟡 | Indexed hot lookups, bounded jobs, full-text search, Redis if the host allows | AR-06, AR-07, AR-18, AR-19 |
| **UX: status display** | Status badges; "Confirmed & Paid" label on unpaid COD orders | 🟡 | Labels match payment state | WA-ADM-02; time zone (WA-ADM-03) |

## E.3 Can the platform support the stated monetization models without major database changes?

| Model | Supported today? | Change needed |
|---|---|---|
| Monthly subscription fee | ✅ `seller_plans.subscription_price`, `billing_cycle_days`, renewals cron, invoices | none |
| Product listing fees | 🟡 listing **limits** and paid add-on **packs** exist; a per-product fee does not | new `seller_invoices.invoice_type = listing_fee`, raised by `ProductApprovalService` on approval |
| Percentage commission | ✅ per channel, per seller, per plan | none |
| Fixed fee per order | ❌ | add `sub_orders.fixed_fee_amount` (+ journal line). Seller payable becomes `S − C − fixed_fee` |
| Hybrid | ✅ plan combines subscription + limits + commission | none beyond the two rows above |

**Conclusion:** no major database redesign is required for any of the five models.
