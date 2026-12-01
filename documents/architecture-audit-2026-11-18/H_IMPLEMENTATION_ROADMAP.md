# H. Implementation Roadmap

Each item lists affected files, tables, dependencies, migration risk and benefit. "Probe" means the matching test in `tests/Feature/WholesaleAudit/` must be inverted when the fix lands. The owner's rule "do not deploy until every audit issue is fixed" applies: Phase 1 is the deploy gate.

## Phase 1: Critical bugs and financial integrity (deploy gate)

| # | Item | Affected files | Tables | Depends on | Migration risk | Benefit |
|---|---|---|---|---|---|---|
| 1.1 | Refuse quantity < 1 in `putItem` and `updateQuantity`; clamp `quickViewQuantity`; splitter refuses quantity < 1 and price < 0. Before deploying, query existing `order_items` for `quantity <= 0`. | `CartSessionService.php`, `ProductCatalog.php`, `OrderSplitterService.php` | — | — | None (code only) | Closes WA-CHK-02 (Critical) |
| 1.2 | Separate quoted cart lines (`…_quote_{rfqId}`, `rfq_id` on the line); never inherit `is_quoted`; per-option quoted lines; add to cart before marking accepted, in one transaction; store `order_id` on the RFQ | `CartSessionService.php`, `QuotationController.php`, `RfqRequest.php`, `CheckoutComponent.php` | `rfq_requests` (+`order_id`, + option quantities JSON) | — | Low: additive nullable columns. Existing session carts with quoted lines keep their old key until checkout; acceptable, or clear carts on deploy | Closes WA-PRC-01 (Critical), WA-PRC-03, WA-PRC-04 |
| 1.3 | Coupon only from the session; lock → validate → compute → redeem the same row; `$appliedCoupon` display-only; throttle wrong codes (10 per 10 min per user/IP) | `CheckoutComponent.php`, `CartComponent.php`, `CouponService.php`, `AppServiceProvider.php` | — | — | None | Closes WA-CHK-01, WA-SEC-01 |
| 1.4 | Splitter re-prices from the catalog and checks wholesale eligibility (quoted lines only for the RFQ's buyer); computes shipping itself; asserts `order.shipping_amount = Σ parcel shipping` | `OrderSplitterService.php`, `CartSessionService.php` (expose pricing), `CheckoutComponent.php` | — | 1.2, 1.3 | None | Closes WA-PRC-02, WA-MNY-03; the cart can no longer set money |
| 1.5 | Payment gate inside `updateStatus` for moves out of `unfulfilled`/`processing`; `delivered → returned` only inside the return window (webhook) or by admin with a reason | `CourierStatusService.php`, `CourierWebhookController.php` | — | — | None | Closes AR-02, AR-03 |
| 1.6 | DB constraints: `CHECK (quantity > 0)`, `CHECK (unit_price >= 0)` on `order_items`; `CHECK` on string statuses | new migration | `order_items`, `refunds`, `return_requests`, `wallet_transactions`, `seller_invoices` | 1.1 data clean-up | **Medium:** fails if bad rows exist. Run the 1.1 query first; add with `NOT VALID` then `VALIDATE` on PostgreSQL | Last line of defence (AR-09) |
| 1.7 | Run the test suite (or a `pgsql` group) on PostgreSQL in CI; add 2-connection race tests for the last unit of stock, the last coupon use and double payout | `phpunit.xml` (a pgsql config), `.github/workflows/*`, new tests | — | — | None | Concurrency guarantees actually tested (AR-01) |
| 1.8 | Idempotent Place order: `Cache::lock("checkout:{user}")` plus a one-time checkout token in the session | `CheckoutComponent.php` | — | — | None | Closes WA-CHK-03 |

## Phase 2: Order and inventory architecture

| # | Item | Affected files | Tables | Depends on | Migration risk | Benefit |
|---|---|---|---|---|---|---|
| 2.1 | Extract `ParcelCancellationService` (stock + flash release, status, log, refund, escrow, reconcile) used by all five paths; add `cancelled_by`, `cancel_reason` | `OrderDisputeService.php`, `PaymentVerificationService.php`, `CourierStatusService.php`, `ReleaseExpiredStockReservationsCommand.php`, new service | `sub_orders` (+2 nullable columns) | — | Low | One place to fix cancellation rules (AR-12) |
| 2.2 | Seller **Decline** and **Mark packed**; admin **Cancel parcel** (any undelivered state); alert for COD parcels unshipped after N days | `SubOrdersTable.php`, admin `OrderInfolist`/`OrdersTable`, `OrderNotificationService`, new command | `sub_orders` | 2.1 | Low | Closes WA-ORD-01, AR-16 |
| 2.3 | `stock_movements` ledger written by every stock change | `StockReservationService.php`, `StockAdjustmentService.php`, `StockBulkUpdateService.php`, `ProductBulkImportService.php` | new `stock_movements` | — | Low (new table); backfill one "opening balance" row per variation | Stock is auditable and rebuildable (AR-08) |
| 2.4 | `CHECK (stock_quantity >= 0)`, or decide to retire backorders | migration, `StoreSettings.php` | `product_variations` | owner decision on backorders | Medium if negative rows exist | AR-09 |
| 2.5 | Index `sub_orders.tracking_number`; unique `(courier_name, tracking_number)` where not null | migration (concurrent index) | `sub_orders` | check for duplicates first | Low–Medium (unique fails on duplicates) | AR-07 |
| 2.6 | Remove or repurpose the dead `inventory:release-expired-reservations` job (keep it if 4.x gateway reservations are planned) | `routes/console.php`, command | — | 3.1 decision | None | Less noise (AR-14) |
| 2.7 | Restrict seller-user deletion while billing or books exist (`restrictOnDelete` instead of `cascade`) | migration | `seller_invoices`, `seller_subscriptions`, `seller_suspension_events`, `seller_journal_*`, `return_requests.customer_id` | — | Low | Financial history kept (AR-11, DB-4/5) |

## Phase 3: Payment, shipping, refund and settlement

| # | Item | Affected files | Tables | Depends on | Migration risk | Benefit |
|---|---|---|---|---|---|---|
| 3.1 | `payments` + `payment_events`, payment state machine, derived `orders.payment_status`; move MFS TrxID there. **Build when the gateway is chosen.** | new `Payments/*` services, `CheckoutComponent`, `PaymentVerificationService`, `OrderPaymentJournalHandler` | new tables; `orders` | owner picks the gateway | Medium: backfill one payment row per existing paid/awaiting order | Gateway-ready, callback-idempotent (G.5) |
| 3.2 | `refunded` only when refunds are paid; add `partially_refunded` | `OrderStatusReconciler.php`, `RefundService` (new), `SystemLookupSeeder.php` | `payment_statuses` (+1 row) | 3.3 | Low (data migration for the label) | Closes AR-05 |
| 3.3 | `RefundService` (out of the Filament action); unique refund reference per method; optional maker-checker above a threshold | `RefundResource.php`, new service | `refunds` (unique index) | WA-ADM-01 decision | Low–Medium (unique index fails on duplicates) | AR-15, WA-ADM-01 |
| 3.4 | Return escalation (`rejected → escalated → decided`), pausing escrow release | `OrderDisputeService.php`, `ReleaseDeliveredEscrowCommand.php`, admin `ReturnRequestResource`, `OrderTracking` | `return_requests` (status values, `escalated_at`, `admin_note`) | owner dispute rules (Q7) | Low | Closes WA-ORD-02 |
| 3.5 | Replacement as a follow-up parcel that deducts stock and holds the original release | `OrderDisputeService.php`, `OrderSplitterService` (or a new `ReplacementService`) | `sub_orders` (+`replaces_sub_order_id`) | 2.1 | Low | Closes WA-ORD-03 |
| 3.6 | Partial-return commission at the line's own `commission_rate` | `PartialReturnService.php` | — | owner confirmation (wholesale Q5) | None | Closes WA-MNY-02 |
| 3.7 | Weight-based shipping (variation `weight_grams`, zone × weight bands, seller override incl. `sub_dhaka`, free-shipping weight cap) | `ShippingCalculatorService.php`, `StoreSettings.php`, seller profile form, product form | `product_variations` (+weight), `seller_profiles` (+sub_dhaka rate), settings | **owner decision** | Low (nullable columns; flat fee when weight is missing) | Stops courier-cost losses on heavy lots (AR-17) |
| 3.8 | Defer prepaid shipping revenue to delivery | `OrderPaymentJournalHandler.php`, `CommissionRecognitionJournalHandler.php`, chart of accounts | accounting accounts (+`deferred_shipping_revenue`) | accountant agreement | Low (forward-only; history unchanged) | Consistent revenue timing (AR-13) |
| 3.9 | Coupon usage policy on cancellation (give back on full cancel / payment failure, or keep) | `CouponService.php`, 2.1 service | `coupon_usages` (+`reversed_at`) | owner decision | Low | AR-04 |
| 3.10 | Courier API booking + webhook per courier (per-courier secret; webhook resolves parcel by `(courier, tracking_number)` only) | `CourierBookingService.php`, `VerifyCourierSignature.php`, `CourierWebhookController.php` | `shipments` (optional) | owner's courier account | Low | Removes manual "Record update" dependency |

## Phase 4: Performance and scalability

| # | Item | Affected files | Tables | Depends on | Migration risk | Benefit |
|---|---|---|---|---|---|---|
| 4.1 | Bound `escrow:release-delivered`: only parcels with a hold and no release, eager-load the delivered log, `chunkById` | `ReleaseDeliveredEscrowCommand.php` | — | — | None | Constant-time hourly job (AR-06) |
| 4.2 | Daily scheduled reconciliation with an admin notification on any discrepancy | new command, `routes/console.php`, `AccountingReconciliationService.php` | — | — | None | Drift found within a day (AR-10) |
| 4.3 | Full-text / trigram search | `HeaderSearch.php`, `ProductCatalog.php`, migration | `products` (+`tsvector` or `pg_trgm` GIN) | catalog size trigger | Low (concurrent index) | Fast search at catalog scale (AR-19) |
| 4.4 | Per-request memoization of settings and shipping quotes in checkout; `file` cache store for settings on shared hosting | `StoreSetting.php`, `CheckoutComponent.php`, `.env` | — | — | None | Fewer queries per checkout render (AR-18) |
| 4.5 | Cache the commission rate per seller during a split (one subscription lookup per seller, not per line) | `OrderSplitterService.php` | — | — | None | Fewer queries on large wholesale orders |
| 4.6 | Investigate the memory-heavy page behind the 128 MB 500s (Nov 2026) with a query and memory profile of the admin dashboard and reports | admin widgets, `FinancialStatementService.php`, `SellerInsightsService.php` | — | production log | None | Stability on shared hosting |

## Phase 5: UX and operational improvements

| # | Item | Affected files | Depends on | Benefit |
|---|---|---|---|---|
| 5.1 | Rename "Confirmed & Paid" to "Confirmed" (seeder + data migration) | `SystemLookupSeeder.php`, migration | — | WA-ADM-02 |
| 5.2 | One `DisplayDate` helper for every timestamp in views, emails and invoices; Dhaka-day bounds for date filters | ~20 views listed in WA-ADM-03, `DisplayDate.php` | — | WA-ADM-03 |
| 5.3 | Checkout price-change message names old → new price with a neutral reason | `CheckoutComponent.php:288-291` | 1.4 | WA-PRC-06 |
| 5.4 | Admin orders: channel badge and filter (retail / wholesale / mixed) | `OrdersTable.php` | — | WA-ADM-04 |
| 5.5 | "Withdraw wholesale access" action with reason and SMS | `ApplicationReviewActions.php`, `ApplicationReviewService.php`, `UserForm.php` | 1.4 | WA-ADM-05 |
| 5.6 | Delete dead admin wallet edit/create pages and the order `CreateAction` | `WalletTransactions/Pages/*`, `ListOrders.php` | — | WA-ADM-06, AR-21 |
| 5.7 | Buyer timeline shows "refund owed" vs "refund paid", and the cancel window remaining | `order-tracking.blade.php`, `OrderTracking.php` | 3.2 | Clear expectations |
| 5.8 | Seller order list "Needs action" view (unfulfilled > 24 h, returns pending, handover codes waiting) | `SubOrderResource.php`, seller widgets | 2.2 | Fewer stuck parcels |

## Sequencing summary

```mermaid
gantt
    dateFormat  YYYY-MM-DD
    title Roadmap order (durations are relative, not estimates)
    section Phase 1 (deploy gate)
    Input guards 1.1, 1.6           :p11, 2026-11-19, 2d
    RFQ lines 1.2                    :p12, after p11, 3d
    Coupon 1.3 + splitter 1.4        :p13, after p12, 3d
    Status gates 1.5, idempotency 1.8 :p15, after p11, 2d
    PostgreSQL CI 1.7                :p17, 2026-11-19, 3d
    section Phase 2
    Cancellation service 2.1 + actions 2.2 :p21, after p13, 4d
    Stock ledger 2.3, constraints 2.4/2.5/2.7 :p23, after p21, 3d
    section Phase 3
    Refunds/returns 3.2–3.6, 3.9     :p32, after p23, 6d
    Shipping 3.7, revenue 3.8        :p37, after p32, 4d
    Gateway 3.1, courier API 3.10    :crit, p31, after p37, 8d
    section Phase 4
    Jobs, reconciliation, search, caching :p4, after p23, 4d
    section Phase 5
    UX polish                        :p5, after p21, 4d
```

Items marked "owner decision" (backorders, coupon give-back, dispute rules, weight-based shipping, line-rate commission refunds, gateway, courier) should be asked together before Phase 3 starts.
