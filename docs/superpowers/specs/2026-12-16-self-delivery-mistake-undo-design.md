# Undo Admin Mistakes on Self-Delivered Parcels: Design

Date: 2026-12-16. Status: awaiting owner approval.

## Why
When an admin marks a self-delivered parcel's status by mistake, some of those changes can't be undone today. Fixing them needs a developer to edit the database. The owner wants the admin to fix these from the panel. (Earlier this was called "deadlock situations". Real database deadlocks roll back on their own and need code fixes, not buttons.)

## Scope (owner decisions, 2026-12-15/16)
- **Self-delivered parcels only.** The platform has no courier company yet. Courier parcels come later.
- **No payment gateway in use.** Orders are COD, so bKash/Nagad rejection undo and refund-reference correction are out. *(Designer's call: the owner said no gateway is used. COD self-delivery returns create no refund, so a refund correction has nothing to correct.)*
- **Undo only while money hasn't moved on.** The system never claws money back from a seller.

## The constraint that shapes this
The seller wallet ledger allows each entry type only **once per parcel** (unique `sub_order_id + transaction_type`, `wallet_transactions_sub_order_type_unique`). A COD self-delivery is charged on delivery (`cod_self_collected`). A return reverses that charge (`cod_self_collected_reversal`). After that pair exists, the parcel can never be charged again. So:
- An undo must **move no money** where it can, so the existing idempotent settlement still works later.
- Where an undo would need a second charge, it is **refused**, with the reason shown.

## What gets built: three "Correct a mistake" actions on Self-Deliveries
Each one:
- is admin only;
- needs a reason;
- runs under the usual order-then-parcel lock and re-checks its condition on the locked row;
- writes a tracking-log line ("Corrected by admin: …");
- notifies nobody by SMS *(designer's call: it fixes an internal mistake, and the buyer already saw the real state)*.

1. **Delivered → back to out for delivery** ("it hasn't actually been delivered yet").
   - Status goes back to `out_for_delivery`. `delivery_confirmed_by` and the delivered timestamps are cleared, so the auto-close and reminder clock restarts.
   - **No money moves.** Any `cod_self_collected` charge or escrow hold stays. When the parcel really is delivered, settlement finds the existing entry (it is idempotent). If it comes back instead, the existing Returned path reverses it.
   - Allowed when:
     - the parcel is `delivered`;
     - it was closed by auto-close or an admin (`delivery_confirmed_by` in auto/admin), not by buyer confirmation or handover code;
     - it has no return requests;
     - no escrow release has happened.
   - Needs one new allowed move, `delivered → out_for_delivery`. It is admin-only and lives in its own method, like the existing `redeliverReturnedSelfDelivery`. It is **not** added to `ALLOWED_TRANSITIONS`, so couriers, sellers and the webhook can't use it.
2. **Returned → back to out for delivery** ("it never actually came back").
   - Stock is taken out again (`reserveStock`). If it was sold meanwhile, the action fails and asks the admin to adjust stock first, as `redeliverReturnedSelfDelivery` does today.
   - Status goes back to `out_for_delivery`, and the clock restarts as in action 1.
   - Allowed only when the parcel has **no wallet entries at all** (never charged, nothing held or reversed). Otherwise it is refused with: "This parcel's money was already settled and reversed, so it can't be reopened. Record a return or a seller adjustment instead."
   - The existing "Returned → actually delivered" action stays as it is.
3. **Cancelled → back to processing** ("cancelled by mistake").
   - Stock is reserved again, any flash-sale allocation is re-taken, and status returns to `processing`. The cancel fields are cleared, and the order status is re-synced with `OrderStatusReconciler`.
   - The coupon is not re-applied. *(Designer's call: the order keeps its original discount amounts. Only the coupon-use counter may be off by one.)*
   - Allowed only for self-delivery orders where the parcel has no wallet entries and the order isn't fully closed in a way the reconciler can't reopen.

When an action isn't allowed, the button stays visible and shows the exact reason.

## Not included
- Courier parcels.
- Anything after money has moved on (released escrow, a paid-out seller).
- Payment rejection undo.
- Refund correction.
- Bulk undo.

## Approaches considered
- **Chosen: admin-only correction methods that move no money and refuse when a second charge would be needed.** This is safe with the once-per-parcel ledger rule.
- **Rejected: reverse the money and post it again.** It collides with the unique ledger index, so it would need new entry types and more money logic.
- **Rejected: add the moves to `ALLOWED_TRANSITIONS`.** That would let sellers and couriers make them too.

## For the builder
- Put the three methods in `SelfDeliveryResolutionService`, next to `undoDelivered`. Put the actions in `SelfDeliveryResource`, next to the existing ones, using the same `self::run(...)` error handling.
- Tests:
  - each action's happy path;
  - each refusal (buyer-confirmed, handover code, return request, wallet entries exist, stock sold meanwhile, escrow released);
  - "no wallet row created or changed" for actions 1 and 3;
  - action 1 followed by a real delivery settles once, with no duplicate-key error;
  - action 1 followed by a return reverses correctly.
