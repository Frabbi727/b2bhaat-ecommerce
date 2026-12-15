# Parcel Recall & "Needs Attention" Page — Design

Date: 2026-12-15
Status: draft, awaiting owner approval

## Why

In production, admins keep running into two problems that end with a developer editing the database:

1. **Orders that can't be cancelled.** Most of these are parcels the courier (or a self-delivering seller) already has. `ParcelCancellationService::cancelByAdmin` only cancels `unfulfilled`/`processing` parcels, and the admin "Cancel parcel" action hides the rest. The only way out is to record **Returned** on Courier Updates or Self-Deliveries, and that is meant for after the goods are back. So between "we decided to cancel" and "it's back", nothing in the system records the decision. The order just looks stuck.
2. **Stuck orders.** These are orders whose status no longer matches their parcels, or whose time-based steps (payment expiry, reservation release, escrow release, self-delivery auto-close) silently stopped because cron isn't running on the shared host.

The goal: an admin can resolve these from `/admin`, with a reason and an audit trail, and never needs the database.

This narrows a much larger brief (a full "System Health & Recovery Center"). The owner agreed to start from the problems that actually happened.

## Goals

- An admin can **recall** a dispatched parcel (shipped / in_transit / out_for_delivery), whether courier or self-delivered, with a reason.
- A recall **changes no money and no stock.** Refund, stock, escrow and commission settle only when the parcel is recorded **Returned**, through the existing path. *(Owner decision 2026-12-15: wait for the parcel to come back before refunding.)*
- The order page explains why a parcel can't be cancelled the normal way, instead of hiding the option without saying why.
- One **Needs Attention** admin page lists stuck orders and system problems, each with a plain-words reason, how long it has been stuck, and one action.
- Safe one-click fixes only where the fix can't produce a wrong state. Everything else links to the screen where a person already decides.

## Non-goals

- Admin permission tiers (support/ops/finance/owner), two-person approval. There is a single admin role today (`super_admin`/`admin`).
- Force-delete or dependency-aware delete for products, sellers, and other records.
- Database lock/deadlock tools. Production is shared hosting, so these can't be acted on from the app.
- New ways to change wallets, journals or refunds. Financial fixes keep going through the existing services and reconciliation page.
- A new fulfilment status. A recall is a flag on the parcel, not a state in `CourierStatusService::ALLOWED_TRANSITIONS`.

## Anti-goals (would make this a failure even if it works)

- Stock going back on sale, or a refund being recorded, while the goods are still out with the courier.
- A recall that leaves a parcel in a state the admin can't get out of. Every recall can be completed (Returned), overtaken (Delivered), or withdrawn.
- Any "fix" button that writes wallet, escrow, journal or refund rows directly.

## Approaches considered

| | Approach | Trade-off | Decision |
|---|---|---|---|
| A | **Recall flag, settle on return.** The parcel is flagged "recall requested". The buyer and seller are told. Money and stock wait until **Returned** is recorded. | Two steps, and a prepaid buyer waits for the refund. No stock or money moves for goods not in hand. | **Chosen by owner** |
| B | Settle immediately (record Returned at once). | One click, but a lost or delivered-anyway parcel leaves a refund paid and stock sold that doesn't exist. | Rejected |
| C | Allow `dispatched → cancelled` in the status machine. | Breaks the "after dispatch it comes back as a return" rule that `ParcelCancellationService` and the escrow/return logic rely on. | Rejected |

## Design

### 1. Parcel recall

**Data.** A new migration adds nullable columns to `sub_orders`:
- `recall_requested_at` (timestamp)
- `recall_requested_by_user_id` (FK users, `nullOnDelete`)
- `recall_reason` (string 255)
- `recall_closed_at` (timestamp)
- `recall_outcome` (string: `returned` | `delivered` | `withdrawn`)

A recall is **open** when `recall_requested_at` is set and `recall_closed_at` is null.

**Service.** A new `App\Services\Orders\ParcelRecallService` sits next to `ParcelCancellationService`:
- `request(SubOrder, User $admin, string $reason)`:
  - Inside a transaction, lock order then parcel. This matches the lock order already used by `ParcelCancellationService` and `CourierStatusService`.
  - Refuse unless the parcel's status is `shipped`, `in_transit` or `out_for_delivery` (a new public constant; the existing private `CourierStatusService::DISPATCHED_STATUSES` also contains `delivered`, so it can't be reused) and no recall is already open.
  - Set the fields and add an `OrderTrackingLog` entry ("Recall requested by B2Bhaat: {reason}").
  - After commit, SMS the buyer (cancelled, on its way back) and notify the seller to expect the parcel.
  - **No stock, flash-sale, escrow, refund or order-status change.**
- `withdraw(SubOrder, User $admin, string $reason)`: closes an open recall with outcome `withdrawn` and adds a tracking log entry. No SMS, because the buyer was told it's cancelled. The admin contacts the buyer directly, and the modal says so.
- **Closing automatically.** When the parcel reaches `returned` or `delivered`, any open recall is closed with that outcome. This happens inside `CourierStatusService::updateStatus` (same transaction) and covers every path: Courier Updates "Record update", the courier webhook, and the Self-Deliveries mark-returned/mark-delivered paths if they route through `updateStatus`. The builder checks that the self-delivery and webhook paths do. Any path that doesn't must also close the recall.

**Recalled parcels while the recall is open** *(designer's calls, following the owner's "wait until it's back" rule)*:
- `orders:close-silent-self-deliveries` **skips** parcels with an open recall. The auto-close is a guess that the buyer got the goods, and the admin has said they're coming back.
- The buyer confirming receipt and the seller entering the handover code still work. Both are proof of delivery, so the recall closes as `delivered`.
- **Who paid, when a recalled parcel comes back.** It never reached the buyer, so the return is recorded as a parcel the buyer didn't take. For COD, no cash was collected, so there's no refund and no seller debit. Self-delivered parcels pass `buyerPaidForParcel: false`. Courier COD is already safe, because `RefundRecorder::recordIfPaid` only refunds when the order shows money received. For prepaid, the refund is recorded as today. The Returned action for a parcel with an open recall sets this automatically. The admin doesn't choose it.
- **Buyer-facing pages.** The tracking page shows the "Recall requested" tracking-log entry, which is already rendered on the timeline. No other storefront change. *(Designer's call: the SMS plus the timeline entry are enough for now.)*

**Delivered despite recall.** The admin records Delivered as usual. Settlement runs normally and the recall closes as `delivered`. The buyer now has the goods. If they don't want them, the existing return flow applies.

**UI.**
- Order view / Orders table: a **Recall parcel** action, visible when the order has a dispatched parcel without an open recall. It asks for parcel + reason (required) and explains in the modal: "Nothing is refunded and no stock goes back until you record the parcel as Returned."
- Where the "Cancel parcel" action is hidden because parcels are dispatched, the order view shows a line per dispatched parcel: "#X is with {courier}: it can't be cancelled, recall it instead."
- Courier Updates and Self-Deliveries lists show a **Recall requested** badge, with the reason and age, on recalled parcels, plus a filter for them. Recalled parcels also offer a **Withdraw recall** action.
- Audit: request and withdraw go through the existing `AuditService`, using the same pattern as other admin actions.

### 2. Needs Attention page

A new Filament page in the admin panel (`App\Filament\Admin\Pages\NeedsAttention`), with a nav badge showing the count. It has two sections.

**Stuck orders**: one table. Each row has an order/parcel reference, a reason, an age, and an action.

| Check | Query (sketch) | Action |
|---|---|---|
| Open recall older than N days | `recall_requested_at <= now - N days`, recall open | Open in Courier Updates / Self-Deliveries |
| Order status mismatches parcels | Order is `cancelled`/`completed` with an open parcel, or every parcel is finished but the order isn't closed | **Fix status** → `OrderStatusReconciler::reconcile()` |
| Escrow still held long after delivery | The `ReleaseDeliveredEscrowCommand` eligibility query (delivered, held, not released, no open/escalatable return) with a delivery time older than the release window + 24 h | Open order |
| Refund owed for more than N days | `refunds.status = pending`, created more than N days ago | Open Refunds |
| Payment awaiting verification past the expiry timeout | Same condition as `payments:expire-unverified` | Open order (verify / reject actions) |
| Parcel unshipped longer than the existing alert threshold | Same rule as `orders:alert-unshipped-parcels` | Open order |

Rule: each check **reuses the query of the command or service that should have handled it**. Pull that query out into a method on the owning command or service. Don't copy it. "Should have been handled by now" then means the same thing in both places.

**System**: status cards.
- **Scheduler heartbeat.** A tiny scheduled closure writes `now()` to the cache every minute. The card warns if the value is older than 10 minutes: "Scheduler hasn't run for X: check the cron job on the host."
- **Failed background jobs.** Shows the count from `failed_jobs`, a list (job class, failed at, first line of the exception), and actions **Retry** / **Forget**. Retry is not offered for `SendSmsJob` with an `otp_*` purpose, because the code would be stale. Retry uses Laravel's `queue:retry {uuid}`, and forget uses `queue:forget`.

- **Queue being processed.** The repo can't show whether a `queue:work` runs in production. If none runs, SMS never send and `failed_jobs` stays empty. So this card shows the age of the oldest row in `jobs`, and warns if it's older than 10 minutes: "Background jobs aren't being processed: check the queue worker cron on the host." *(Designer's call: covers both cases without needing to know the server setup.)*

N for recalls and refunds defaults to 5 days. This is a builder's call. Use a constant or an existing store-setting pattern only if one fits.

**Fix status** is the only state-changing button on the page. It is safe because the reconciler derives the order status purely from parcel states, under a lock.

## Constraints

- Lock order: order, then parcel, matching existing services.
- PostgreSQL in production. The migration must be additive and nullable, so the old code keeps working mid-deploy.
- Deploys are manual from the `production` branch. Nothing here needs a backfill.
- Tests: feature tests for recall request, withdraw, auto-close on Returned and on Delivered, the refusal cases (not dispatched, already open), "no stock/escrow/refund change on request", each Needs Attention check, OTP jobs being excluded from retry, auto-close skipping recalled parcels, and a recalled COD self-delivery returning without a refund or seller debit.
- Follow `.ai/rules` and run pint, as `CLAUDE.md` requires.

## Left to the builder

- Exact placement and wording of actions, within existing Filament conventions in `OrdersTable` / `OrderInfolist`.
- Whether the seller notification is an SMS, an in-app notification, or both, following how sellers are told about cancellations today.
- How the extracted "due" queries are named.
