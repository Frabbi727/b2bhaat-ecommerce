# Self-Delivery Commission Safeguards — Design

Date: 2026-12-15 · Status: draft for owner approval

## Why

When a seller delivers a parcel themselves ("Deliver Myself") on a cash-on-delivery (COD) order, the seller keeps the
buyer's cash. The platform's commission is booked only when the seller types in the buyer's 6-digit handover code
(`SelfDeliveryService::verifyAndConfirmHandover` → `CourierStatusService::handleDeliveredSettlement` →
`EscrowLedgerService::settleSelfCollectedCod`). That charge can push the seller's wallet below zero. The existing
deficit billing (`CodDeficitBillingService`) then bills the seller and, if they don't pay, suspends the store.

Two gaps leak money today:

1. **The seller is never forced to enter the code.** Entering it only costs a COD seller money. A parcel left
   unconfirmed stays "out for delivery" forever: no commission is booked, nothing times out, the buyer can't confirm,
   and admins have no tool to close it (`CourierParcelResource` excludes self-delivered parcels).
2. **There's no limit on how much a seller can owe.** A seller with an unpaid commission bill or a large negative
   balance can keep choosing "Deliver Myself" on COD orders.

The owner wants both gaps closed simply, and wants admins to be able to fix any stuck case from the admin panel, so
no parcel or seller can end up in a state nobody can resolve.

## Goals

- Every self-delivered parcel ends up either delivered (commission charged) or returned, with no help needed from the
  seller.
- The buyer can confirm receipt, or report that the parcel never arrived.
- An unconfirmed parcel is **treated as delivered and charged** after a deadline (owner decision 2026-12-15).
- A seller who owes too much can't take more COD cash themselves. They can still ship by courier.
- Admins can resolve every stuck or disputed parcel, and unblock a seller, from the admin panel.

## Non-goals

- Security deposits, a per-seller self-delivery switch or approval, automatic penalties or seller scoring, and changes
  to who keeps the delivery fee.
- Changes to courier parcels, prepaid escrow, or the existing deficit billing and suspension rules.
- Live courier API integration (out of scope per owner, 2026-11-20).

## Anti-goals (a failure even if it "works")

- A parcel or seller left in a state that no admin action can resolve.
- The seller being able to stall the deadline (for example by pressing "I didn't get it" on the buyer's behalf).
- The platform refunding a buyer who never paid.
- Parcels that were already stuck at deploy being auto-closed without the buyer ever hearing about it.
- Accounting entries that skip the existing settlement path (wallet and journal must keep matching).

## Approaches considered

**Closing unconfirmed parcels**

- A. *Buyer confirms, plus an automatic close after a deadline* — **chosen.** The seller can't avoid the charge by
  staying quiet. If the buyer genuinely never got the parcel, the admin "never delivered" action fixes it.
- B. *Buyer confirms, but stale parcels only go to admin.* Safer for a genuine refusal, but it relies on an admin
  working the list, and stuck parcels pile up. Rejected by the owner.

**Limiting how much a seller can owe**

- A. *Block "Deliver Myself" on COD while the seller owes too much* — **chosen.** It's one check in one place and caps
  how much one seller can cost the platform.
- B. *Security deposit.* Adds friction when bringing sellers on. Deferred.
- C. *Admin approves each seller for self-delivery, or a per-seller on/off switch.* Rejected by the owner: suspension
  is used for abuse.

## Design

### Part 1 — Closing every self-delivered parcel

"Open" below means a self-delivered parcel (`sub_orders.is_self_delivered = true`) in `shipped`, `in_transit` or
`out_for_delivery`. It covers COD, prepaid and replacement parcels alike: the same close applies, and each one's money
follows the existing settlement path.

**1a. Buyer confirms on the tracking page.** On `/track/{token}` (Livewire `OrderTracking`), each open self-delivered
parcel shows two buttons:

- **"I received it"** closes the parcel as delivered, using the same code path as a correct handover code (status
  `delivered`, `handover_confirmed_at` set, settlement run, tracking log written by "Buyer"). It does nothing if the
  parcel is no longer open.
- **"I didn't get it"** opens a **request** for admin (type `buyer_not_received`, optional short note). See 1d.

The buttons show **only when `canSeeHandoverCode` is true**: the buyer opened their own token link, or is the signed-in
customer. The order-number-plus-phone lookup must *not* show them, because the seller knows both and could otherwise
pause their own deadline. Both actions are rate-limited.

**1a-2. Seller reports "Buyer refused".** On an open self-delivered parcel, the seller panel shows **"Buyer refused"**
(with a required short note). It does **not** change the parcel's status. It opens a request for admin (type
`seller_buyer_refused`, see 1d) and texts the buyer: "{store} says you refused your parcel #{n}. If you received it, tap
here: {tracking link}". The seller can't open a second request on the same parcel while one is waiting.

**1b. Reminder, then automatic close.** A new daily scheduled command, registered in `routes/console.php` like the
other monetization jobs (`withoutOverlapping()->onOneServer()`, display timezone), does two things:

1. **Remind.** For each open parcel with no waiting request dispatched at least *reminder days* ago (default **3**) that has no
   `self_delivery_reminded_at`, it texts the buyer: "Did you receive your parcel from {store}? Confirm or report a
   problem: {tracking link}". It then sets `self_delivery_reminded_at`, even if the SMS fails, so the job never retries
   forever. The text is an admin-editable SMS template, sent through the existing SMS service and logs.
2. **Auto-close.** For each open parcel with **no waiting request** that was dispatched at least *auto-close days* ago (default
   **7**) **and** reminded at least (auto-close − reminder) days ago, it closes the parcel as delivered through the same
   path as 1a. The tracking log says "Confirmed automatically — no response within N days". The seller is notified.

Requiring the reminder before the close means parcels already stuck at deploy get the full warning period first,
instead of being closed on the first night.

**1c. Admin list: "Self-deliveries to check".** Add a new admin screen, or a "Seller delivering" tab on the existing
`CourierParcels` screen (builder's choice, whichever is simpler). It lists open self-delivered parcels and recently
auto-closed ones, with columns for store, buyer phone, dispatched date, days open, reminded, waiting request (type,
who raised it, note, age), and a payment type badge (COD or prepaid). Default sort: waiting requests first (oldest
first), then oldest open parcels. Requests waiting more than 2 days are highlighted, and the admin menu item shows a
count badge of waiting requests.

Each row has these actions. Each one asks for a reason, is written to the audit log and the parcel's tracking log, and
is safe to run twice:

| Action | When | Effect |
|---|---|---|
| **Approve request** | waiting request | Parcel → `returned` (no-refund path below for COD; prepaid buyer refunded). Stock back, no commission. |
| **Reject request** | waiting request | Parcel → `delivered` through the same close as 1a. Commission is charged. |
| **Mark delivered** | open, no request | Same close as 1a. Commission is charged. |
| **Mark returned** | open, no request | Same as Approve. |
| **Extend deadline** | open | Pushes this parcel's auto-close back by N days (stores an override date). |
| **Reverse refusal — it was delivered** | returned via an approved request or Mark returned (no time limit) | Parcel → `delivered`, commission charged. Used when a refusal later turns out false. |
| **Undo — never delivered** | delivered **by auto-close or by admin** (no time limit; admin override) | Moves the parcel to `returned`, puts the stock back, and reverses the self-collected commission charge. **COD: no buyer refund.** Prepaid: the buyer is refunded through the normal refund path, because they did pay. Used when the buyer proves the parcel never came. |

**1d. Requests — admin has the last call.** A request (buyer "I didn't get it" or seller "Buyer refused") pauses the
reminder and the automatic close. Nothing is decided automatically against either side: it waits for admin to approve
or reject it, with a required note. Both seller and buyer are told the result by SMS. The one exception is clear
evidence: if the buyer taps **"I received it"** while a request is waiting, the parcel closes as delivered and the
request is marked "closed by buyer confirmation". Every outcome can still be reversed by admin with the actions above.

**No-refund path (builder note, from review).** The existing return path cannot be reused as-is for COD: delivery marks
the parent order `paid`, after which `RefundRecorder::recordIfPaid` creates a buyer refund and
`reverseReturnedSubOrder` takes `TYPE_COD_RETURN_REFUND` from the seller. For a self-delivered **COD** parcel, both
"Mark returned" (open parcel) and "Undo — never delivered" must take a separate path. That path reverses the
`cod_self_collected` charge (`cod_self_collected_reversal` plus the matching journal reversal), restores stock, writes
**no** buyer refund and **no** `cod_return_refund`, and recomputes the parent order's payment status. The order is
paid only if every non-returned COD sub-order was delivered. The paid flag is per order, so a delivered sibling must
not cause a refund here.

The last action is why "treat as delivered" is safe: a wrong auto-close can always be undone without paying out money
that was never received. Delivered parcels confirmed by the real handover code or by the buyer's "I received it" button
don't get this action; they use the normal return/refund flow.

### Part 2 — Limit on what a seller can owe

When a seller tries "Deliver Myself" on a **COD** parcel, it is refused (button hidden **and** refused in
`SelfDeliveryService::dispatchSelfDelivery`) if either of these is true:

- the seller has an **unpaid COD commission bill** (`SellerInvoice::TYPE_COD_COMMISSION_DEFICIT`, status unpaid), or
- the seller's wallet `available_balance` is below **−limit** (default **৳5,000**; setting **0 = no balance limit**,
  though the unpaid-bill rule still applies).

The seller sees a plain explanation: "You owe B2Bhaat ৳X. Pay it on Subscription & Billing, or ship this order by
courier." Prepaid parcels are never blocked, because the platform already holds the money.

**No dead end.** The seller can always ship by courier. Paying the bill lifts the block automatically, including an
admin recording an offline payment through the existing flow. Admins can raise the limit or set it to 0. Parcels
already dispatched are not affected.

### Part 3 — Admin visibility

- **Seller's self-delivery record** on the existing admin seller details page: parcels self-delivered, "Buyer refused"
  requests (raised / approved / rejected), buyer "I didn't get it" requests, auto-closed parcels, and the current
  amount owed (negative balance plus unpaid commission bills). Shown for the last 30 days and for all time. It's for
  admin judgement only: no automatic penalties.
- **"Owed by sellers" on the Money Overview page:** total commission sellers currently owe from self-collected cash
  (sum of negative wallet balances), plus the number of self-delivered parcels still open and requests waiting.

There is **no per-seller self-delivery switch** (owner decision 2026-12-15). For abuse, the owner suspends the seller
using the existing suspension. Open parcels of a suspended seller still close and get charged.

### Settings (admin → Store Settings, monetization section)

| Key | Default | Meaning |
|---|---|---|
| `self_delivery_reminder_days` | 3 | Days after dispatch before the buyer gets the reminder SMS |
| `self_delivery_auto_confirm_days` | 7 | Days after dispatch before a parcel with no waiting request is treated as delivered |
| `self_delivery_cod_owed_limit` | 5000 | Largest negative balance (৳) at which a seller may still self-deliver COD; 0 = no balance limit |

**Open** means status `shipped`, `in_transit` or `out_for_delivery`. Every close path checks this under a row lock,
including the existing handover-code path, which today also accepts a `returned` parcel. The seller's "Confirm Handover
Code" button is hidden outside these statuses.

**`delivery_confirmed_by`** is set by every close path, including `verifyAndConfirmHandover` (`code`). Parcels delivered
before deploy keep `null` and are treated like `code`: no Undo.

**Pending payment proof.** A COD bill with a payment awaiting admin verification still blocks self-delivery until the
admin approves it (my call: a fake proof must not unblock the seller; courier stays available meanwhile).

Validation: reminder days ≥ 1, auto-close days > reminder days. Read through `StoreConfigurationService` like the
other settings.

### Data changes (`sub_orders`, all nullable)

- `self_delivery_reminded_at` (timestamp)
- `delivery_request_type` (`buyer_not_received` / `seller_buyer_refused`), `delivery_request_at` (timestamp),
  `delivery_request_note` (string, short), and the decision fields `delivery_request_decision` (`approved` /
  `rejected` / `closed_by_buyer`), `delivery_request_decided_at`, `delivery_request_decided_by`, and
  `delivery_request_decision_note`. One request per parcel at a time; a reversal may open the parcel's history again.
  The builder may use a small separate table instead if a parcel needs to keep several past requests.
- `auto_confirm_after` (timestamp): an admin deadline override; null means use the setting
- `delivery_confirmed_by` (string: `code` / `buyer` / `auto` / `admin`): decides whether "Undo — never delivered" is
  allowed, and shows in reports

Dispatch time comes from the parcel's first dispatch tracking log, the way `deliveredAt()` reads the delivered log. The
builder may add a column instead if that's simpler. Older parcels with no log fall back to `updated_at`.

## Corner cases (and what happens)

1. **Seller enters the code after the buyer already confirmed, or the other way round.** Only the first close counts.
   Settlement is already idempotent (`findTransaction` guards); the close path must also check the parcel is still
   open, under a row lock.
2. **Job runs twice or overlaps a manual action.** Lock the parcel row, re-check that it is open with no waiting request, then
   close. Same idempotency key as the code path.
3. **The seller presses "I didn't get it" to stall.** Prevented by showing the buttons only on token or owner access.
   A seller's own "Buyer refused" request also only pauses the clock until admin decides; their record on the seller
   page shows how often they do it.
4. **The buyer's SMS fails or the buyer has no phone.** The reminder is marked as tried, and the auto-close still
   happens after the deadline. The admin list shows "reminded" so staff can call if needed.
5. **The buyer refused the parcel at the door.** The seller presses "Buyer refused"; admin approves. If the seller
   forgot and it auto-closed, admin uses "Undo — never delivered". The commission is reversed, there's no buyer refund,
   and stock goes back.
13. **Buyer and seller both raise requests, or the buyer never answers the refusal text.** Only one request waits per
    parcel. Silence changes nothing: the request waits for admin, who can call the buyer before deciding.
14. **Admin approves a refusal, then the buyer says they did receive it.** Admin uses "Reverse refusal — it was
    delivered"; commission is charged.
6. **The buyer reports a problem after the auto-close (for example, damaged goods).** The normal return flow and
   return window apply, counted from the auto-close date (`deliveredAt()`).
7. **Fees switched off** (`monetization_enabled = false`). Parcels still close; commission is simply 0. The owed limit
   still applies to any existing negative balance.
8. **Prepaid self-delivered parcel.** Auto-close releases the seller's money after the usual 48 hours. This helps the
   seller and needs no special case.
9. **Free replacement parcel.** Closes normally; no money moves (existing `handleReplacementEnd`).
10. **Seller suspended while parcels are open.** Parcels still close and get charged; suspension doesn't block
    settlement.
11. **Parcels already stuck at deploy.** They get the reminder on the first run and close (auto-close − reminder) days
    later, never immediately.
12. **Admin changes the settings while parcels are open.** New values apply on the next run. Per-parcel overrides
    (`auto_confirm_after`) win.

## Left to the builder

- New admin screen or a tab on `CourierParcels`.
- Exact command name, schedule time, SMS template slug, and how the seller is notified (in-app or SMS), following
  existing patterns.
- Dispatch time from logs or a column; how "Undo — never delivered" reuses the existing return/reversal code without
  triggering a buyer refund.
- Tests: feature tests for each row of the corner-case list and each admin action; existing tests must still pass.

## Build notes (2026-12-15)

- **Undo is final.** The database allows one commission charge and one reversal per parcel
  (`wallet_transactions` unique on `sub_order_id, transaction_type`), a safeguard against double charges. So
  "Reverse — it was delivered" works for a parcel that was returned *before* it was ever charged (approved request or
  Mark returned), but not after "Undo — never delivered". The Undo confirmation tells the admin to call the buyer first.
  Loosening the constraint was tried and rejected: it weakens protection on every order for a rare case.
- New SMS texts fall back to built-in wording if the templates haven't been seeded; run `SmsTemplateSeeder` to make
  them editable under SMS Templates.
