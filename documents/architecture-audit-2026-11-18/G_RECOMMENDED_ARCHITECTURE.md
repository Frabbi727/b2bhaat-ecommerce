# G. Recommended Architecture

Everything here is a **recommendation**. The guiding rule is to keep the modular monolith and the working business behaviour, and to fix trust boundaries and missing workflows inside the existing services. No microservices, no event bus, no new infrastructure is justified by what the code or the traffic shows today.

## G.1 Retain (works and is industry-correct)

| Keep | Why |
|---|---|
| Parent `orders` → seller `sub_orders` → `order_items` | Correct multi-vendor model; each parcel has its own lifecycle and money. |
| One transaction per business action, row locks, fixed lock order (order → parcel → request; variations by id) | Correct and deadlock-safe. |
| Snapshots on order lines (`unit_price`, `commission_rate`, `unit_cost`, address JSON) | History never changes when catalog or plan data changes. |
| `CourierStatusService::ALLOWED_TRANSITIONS` as the only way to move a parcel | A real state machine. Extend it rather than replace it. |
| Derived order status (`OrderStatusReconciler`) | Removes a whole class of "order says X, parcels say Y" bugs. |
| Escrow per parcel, 48 h release, idempotent by unique index | Matches the owner's rules; safe against double release. |
| Double-entry ledger with idempotency keys and PostgreSQL immutability triggers | Better than most marketplaces at this stage. |
| Owner rules for COD, self-delivery, partial returns, COD deficit | Implemented faithfully; keep them as the specification. |
| Probe-test approach for open defects | Keep; flip each probe when its fix lands. |

## G.2 Refactor (same design, tighter code)

1. **One input choke point for cart lines.** `CartSessionService::putItem` and `updateQuantity` refuse `quantity < 1`, and the splitter refuses `quantity < 1` and `unit_price < 0` as a last line. Every Livewire quantity property is clamped or `#[Locked]` (fixes WA-CHK-02).
2. **Quoted lines get their own identity.** Key them as `{product}_{variation}_wholesale_quote_{rfqId}` and store `rfq_id` on the line; never inherit `is_quoted`; one line per option for quoted products with options (WA-PRC-01/03/04).
3. **Server-side coupon only.** Checkout reads the coupon from the session (`CartSessionService::getCoupon`), locks the row once, validates it, computes the discount and redeems that same row. `$appliedCoupon` becomes display-only (WA-CHK-01).
4. **Re-price and re-authorize inside the splitter.** The splitter recomputes each line's price from the catalog (tier, flash, or a verified quote for this buyer) and checks `canSeeWholesalePrices()` for wholesale lines. The cart becomes a *request*, not a source of truth (WA-PRC-02, WA-MNY-03).
5. **Extract a `ParcelCancellation` (or `ConsignmentUnwinder`) service** for the five copies of "release flash units → release stock → set status → tracking log → refund if paid → escrow reversal → reconcile". Add `cancelled_by` and `cancel_reason` (AR-12, WA-ORD-01).
6. **Move refund marking into a `RefundService`** (out of the Filament action), with reference uniqueness (AR-15).
7. **Put the payment-clearance gate inside `updateStatus`** for any move that leaves `unfulfilled` or `processing`, and restrict `delivered → returned` to within the return window (or admin-only with a reason) (AR-02, AR-03).
8. **Bound the escrow release job** to delivered parcels that have a hold and no release: `whereHas(hold)` + `whereDoesntHave(release)` + eager-load the delivered log + `chunkById` (AR-06).
9. **Align revenue timing**: book prepaid shipping into a deferred account at payment and recognise it at delivery, as commission already is (AR-13). Needs the accountant's agreement; historical entries stay as they are.

## G.3 Redesign (small, targeted)

| What | Current | Proposed | Why now |
|---|---|---|---|
| **Seller and admin order actions** | none | `Decline` (seller: unfulfilled/processing, reason, buyer SMS), `Mark packed` → `processing` (seller), `Cancel parcel` (admin: any undelivered state, reason), auto-alert for COD parcels unshipped after N days | Real operations can't run without them (WA-ORD-01, AR-16) |
| **Return disputes** | seller decision is final | `rejected → escalated → admin_decided`; escalation pauses the escrow release | Buyer recourse for wholesale lots (WA-ORD-02) |
| **Replacement** | tracking note only | zero-price follow-up parcel (or replacement record) that deducts stock, gets its own tracking, and holds the original release until delivered | Stock and escrow accuracy (WA-ORD-03) |
| **Shipping pricing** | flat fee per parcel | zone × weight band (product `weight_grams` on variations; parcel weight = Σ), seller override per zone including `sub_dhaka`, optional cap on free shipping by weight | Platform pays courier costs (AR-17). **Owner decision first.** |

## G.4 Introduce (only when the trigger happens)

| Introduce | Trigger | Shape |
|---|---|---|
| `payments` + `payment_events` tables, payment state machine | First real gateway (SSLCommerz / bKash API) | `payments(order_id, provider, provider_ref UNIQUE(provider, provider_ref), amount, status)`; `payment_events(provider_event_id UNIQUE)` for webhook idempotency; transitions `initiated → authorized → captured → (partially_)refunded / failed / expired`; the order's `payment_status` derived from its payments, like order status from parcels. Server-to-server verification before `captured`. Move the MFS TrxID columns here. |
| Reserve-then-commit stock | Gateway with a pay-later window | `stock_reserved` column or `stock_reservations` with TTL; the existing 15-min expiry job then becomes meaningful (today AR-14). |
| `shipments` table | Courier API, or partial shipments (WA-ORD-04) | One parcel → many shipments; `UNIQUE(courier, tracking_number)`; webhook resolves shipment, not parcel. |
| `stock_movements` ledger | Now (cheap) | Written by `StockReservationService`, `StockAdjustmentService`, bulk import. `balance_after` lets stock be rebuilt (AR-08). |
| DB `CHECK` constraints | Now | quantity > 0, unit_price ≥ 0, stock ≥ 0 when backorders are off, status enums (AR-09, DB-6). |
| Scheduled reconciliation | Now | Daily `accounting:reconcile` → admin notification on any discrepancy (AR-10). |
| PostgreSQL in CI | Now | Run the suite (or a `pgsql` group: checkout, stock, coupons, payouts, journals) against PostgreSQL; add a 2-connection concurrency test for the last unit of stock and the last coupon use (AR-01). |
| Roles: finance / catalog / support + maker-checker | Before a second staff member gets admin access | Filament panel access by permission; payouts and refunds above an owner-set amount need a second approver (WA-ADM-01). |
| Full-text search | Catalog > ~20k products, or search > 300 ms | PostgreSQL `tsvector` + GIN on title/SKU/brand/category (or `pg_trgm` for partial words). No external search engine needed yet (AR-19). |
| Redis (cache/queue/session) | Only if the host offers it | Not available on the current cPanel host; until then use the `file` cache store for settings and memoize settings per request (AR-18). |

## G.5 Target payment state machine (for when a gateway is added)

```mermaid
stateDiagram-v2
    [*] --> unpaid: order placed (COD)
    [*] --> initiated: online payment started
    [*] --> awaiting_verification: manual MFS TrxID
    initiated --> captured: server-verified gateway callback (idempotent by provider_ref)
    initiated --> failed: gateway failure / user cancel
    initiated --> expired: TTL passed → release stock
    awaiting_verification --> captured: admin verifies
    awaiting_verification --> failed: admin rejects
    awaiting_verification --> expired: 72 h
    unpaid --> captured: COD delivered (courier holds cash)
    captured --> partially_refunded: refund paid < captured
    partially_refunded --> refunded: Σ refunds paid = captured
    captured --> refunded: full refund paid
    note right of captured
      "refunded" only when the refund is PAID,
      not when it is owed (fixes AR-05)
    end note
```

Invariants: a payment reaches `captured` only from a verified source (gateway server check, admin TrxID check, or COD delivery). Every callback is stored once (`payment_events.provider_event_id` unique) before it is processed. Escrow is held only on `captured` or COD delivery, and never from a fulfilment event on an uncaptured prepaid order (AR-03).

## G.6 Target fulfilment additions

```mermaid
stateDiagram-v2
    unfulfilled --> processing: seller marks packed
    unfulfilled --> declined: seller declines (reason) → stock back, refund if paid
    processing --> declined
    unfulfilled --> cancelled: buyer ≤ window / admin
    processing --> cancelled: admin
    processing --> shipped
    shipped --> in_transit
    in_transit --> out_for_delivery
    out_for_delivery --> delivery_failed: courier attempt failed
    delivery_failed --> out_for_delivery: reattempt
    delivery_failed --> returned: RTO
    out_for_delivery --> delivered
    delivered --> returned: only inside return window, or admin with reason
```
