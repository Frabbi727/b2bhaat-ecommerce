# Self-Delivery Mistake Undo: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let an admin undo three status mistakes: Delivered, Returned, and Cancelled-before-dispatch. No money ever moves on an undo.

**Architecture:** Three admin-only correction methods on `SelfDeliveryResolutionService`. Each one locks the order first, then the parcel, re-checks a public static `can…()` guard, writes a tracking log, and re-syncs the order status. The methods sit outside `CourierStatusService::ALLOWED_TRANSITIONS`, so sellers and the webhook can't make these moves. The Filament actions call them through the existing error-handling wrappers.

**Tech Stack:** Laravel 12, Filament 5, PHP 8.5, PHPUnit, PostgreSQL.

**Spec:** `docs/superpowers/specs/2026-12-16-self-delivery-mistake-undo-design.md`

## Global Constraints
- **No undo creates, changes or deletes a `wallet_transactions` row, journal entry or `refunds` row.** This matters because of the unique ledger index `wallet_transactions_sub_order_type_unique`.
- Lock order is always the order (`Order::whereKey(...)->lockForUpdate()`), then the parcel. Every check runs on the locked row.
- Each undo is admin only and requires a reason, up to 255 characters, saved in the tracking-log description.
- Undos send no SMS.
- Tracking-log `hub_location` is `'Admin review'`. The titles are exactly:
  - `'Corrected by admin: not delivered yet'`
  - `'Corrected by admin: never came back'`
  - `'Corrected by admin: cancellation undone'`
- A reopened parcel restarts its clock:
  - `auto_confirm_after = now()->addDays(StoreConfigurationService::getSelfDeliveryAutoConfirmDays())`
  - `self_delivery_reminded_at = null`
  - `delivery_confirmed_by = null`
- `SubOrder` uses `Auditable`, so field changes are audited automatically.
- No new migration.
- Run `vendor/bin/pint --dirty --format agent` before each commit. Never stage `README.md`.

## Review Focus
1. Undo Delivered, then the buyer confirms: the parcel settles once, with no unique-index error. This is pinned in Task 1.
2. Undo Delivered, then the parcel is returned: the existing return reverses the original charge. This is pinned in Task 1.
3. Undo Returned when the items were sold meanwhile: the admin gets a clear refusal and stock is unchanged. This is pinned in Task 2.
4. Two admins undo the same parcel at once: the second one is refused on the locked row. This is pinned in Task 1 with a stale-model test.
5. Undo Cancelled on a flash-sale item that has since sold out: refused, and nothing changes. This is pinned in Task 3.

## Rulings
- The cancelled-undo action goes on the **order view** (next to "Cancel parcel"), not on Self-Deliveries. A cancelled parcel was never dispatched, so it isn't on the self-delivery list. It works for any cancelled parcel that meets the guard, courier or self.
- Each "no money" guard means `WalletTransaction::where('sub_order_id', $id)->doesntExist()` for Returned and Cancelled. For Delivered, the guard is "no `escrow_release` row and no `return_requests`". The existing charge or hold is kept, by design.

---

### Task 1: Delivered → out for delivery

**Files:** Modify `app/Services/Logistics/SelfDeliveryResolutionService.php`. Test: `tests/Feature/SelfDeliveryMistakeUndoTest.php` (new).

**Interfaces produced:**
- `public static function canReopenDelivered(SubOrder $subOrder): bool`
- `public function reopenDelivered(SubOrder $subOrder, User $admin, string $reason): void` (throws `DomainException`)
- private helper `restartSelfDeliveryClock(SubOrder $locked): void`, reused by Task 2

- [ ] **Step 1: Write the failing tests.** Set fixtures up the way `tests/Feature/SelfDeliverySafeguardsTest.php` does.
  - `test_reopen_delivered_moves_parcel_back_without_touching_money`. An auto-closed COD self-delivery (closed by `run()` past its deadline) is reopened. Assert:
    - the status is `out_for_delivery`;
    - `delivery_confirmed_by` is null;
    - `auto_confirm_after` is about now + auto-confirm days;
    - the wallet-transactions count and rows are unchanged;
    - the journal-entries count is unchanged;
    - a tracking log titled `'Corrected by admin: not delivered yet'` exists.
  - `test_reopened_then_buyer_confirms_settles_once`: reopen, then call `confirmByBuyer`. The status is `delivered`, and there is exactly 1 `cod_self_collected` row.
  - `test_reopened_then_returned_reverses_original_charge`: reopen, then call `markReturnedByAdmin`. There is exactly 1 `cod_self_collected_reversal` row.
  - `test_reopen_refused_when_buyer_confirmed_or_handover_code`: data provider with `CONFIRMED_BY_BUYER` and the handover-code constant. Expect `DomainException`; the status stays `delivered`.
  - `test_reopen_refused_with_return_request_or_released_escrow`.
  - `test_reopen_refused_on_stale_model_already_reopened`: reopen once, then call it again with the original stale model. Expect `DomainException`.
- [ ] **Step 2:** Run `php artisan test --compact --filter=SelfDeliveryMistakeUndoTest`. Expected: FAIL, because the methods are undefined.
- [ ] **Step 3: Implement.**
  - The guard is true when all of these hold:
    - `is_self_delivered`;
    - the status is `delivered`;
    - `delivery_confirmed_by` is in `[CONFIRMED_BY_AUTO, CONFIRMED_BY_ADMIN]`;
    - there are no `returnRequests`;
    - there is no `escrow_release` wallet row.
  - `reopenDelivered` runs in one transaction:
    - lock the order, then the parcel;
    - re-check the guard;
    - set `fulfillment_status_id` to `out_for_delivery` and clear `handover_confirmed_at`;
    - call `restartSelfDeliveryClock`;
    - write the tracking log;
    - call `OrderStatusReconciler::reconcile($order)`.
  - Change the status with a direct `update`, not `updateStatus`, because this move isn't in `ALLOWED_TRANSITIONS`. Check that the `SubOrder::updated` hook (it sends an SMS on status change) does **not** text the buyer. If it would, suppress the SMS the way existing admin-only paths do, and note how in the report.
- [ ] **Step 4:** Re-run the filter (PASS). Then run `--filter='SelfDelivery'` (PASS).
- [ ] **Step 5:** Commit: `feat(logistics): admin can reopen a self-delivery wrongly closed as delivered`.

### Task 2: Returned → out for delivery

**Files:** Modify `SelfDeliveryResolutionService.php`. Extend `tests/Feature/SelfDeliveryMistakeUndoTest.php`.

**Interfaces produced:**
- `public static function canReopenReturned(SubOrder $subOrder): bool`
- `public function reopenReturned(SubOrder $subOrder, User $admin, string $reason): void`

- [ ] **Step 1: Write the failing tests.**
  - `test_reopen_returned_takes_stock_out_again`: a self-delivered parcel that was marked returned before any charge, so it has no wallet rows. Assert:
    - the status is `out_for_delivery`;
    - variation stock drops by the item quantity;
    - no wallet or journal rows were created;
    - the log title is `'Corrected by admin: never came back'`.
  - `test_reopen_returned_refused_when_money_recorded`: the parcel was delivered, so it was charged, then returned. Expect `DomainException` with the message `"This parcel's money was already settled and reversed, so it can't be reopened. Record a return or a seller adjustment instead."`
  - `test_reopen_returned_refused_when_stock_sold_meanwhile`: set the variation stock below the item quantity. Expect `InsufficientStockException`. The status stays `returned` and the stock is unchanged.
- [ ] **Step 2:** Run it. Expected: FAIL.
- [ ] **Step 3: Implement.**
  - The guard is true when all of these hold:
    - `is_self_delivered`;
    - the status is `returned`;
    - there are no wallet rows for the parcel;
    - there are no `returnRequests`.
  - `reopenReturned` runs inside the lock and re-checks the guard.
  - Reserve the stock with `StockMovementContext::run(StockMovement::REASON_ADJUSTMENT, $subOrder, fn () => $this->stockReservationService->reserveStock($items), 'Return undone by admin: '.$reason)`. Copy the exact pattern from `CourierStatusService::redeliverReturnedSelfDelivery`, and inject `StockReservationService` if it isn't injected already.
  - Then set the status, call `restartSelfDeliveryClock`, write the log, and call `reconcile`.
- [ ] **Step 4:** Run the tests. Expected: PASS.
- [ ] **Step 5:** Commit: `feat(logistics): admin can reopen a self-delivery wrongly marked returned`.

### Task 3: Cancelled → processing

**Files:** Modify `app/Services/Orders/ParcelCancellationService.php`. Test: `tests/Feature/ParcelUncancelTest.php` (new). Set fixtures up the way `tests/Feature/ParcelCancellationTest.php` does.

**Interfaces produced:**
- `public static function canUndoCancel(SubOrder $subOrder): bool`
- `public function undoCancelByAdmin(SubOrder $subOrder, User $admin, string $reason): void`

- [ ] **Step 1: Write the failing tests.**
  - `test_undo_cancel_restores_parcel_and_stock`: admin-cancel a processing parcel, then undo. Assert:
    - the status is `processing`;
    - `cancelled_at`, `cancel_reason`, `cancelled_by` and `cancelled_by_user_id` are all null;
    - stock is reserved again (back to its value before the cancel);
    - the order status is re-synced, so the order isn't cancelled;
    - no wallet, journal or refund rows changed;
    - the log title is `'Corrected by admin: cancellation undone'`.
  - `test_undo_cancel_refused_when_money_recorded`: the parcel has a wallet row. Expect `DomainException`.
  - `test_undo_cancel_refused_when_stock_gone`: expect `InsufficientStockException`, and nothing changes.
  - `test_undo_cancel_refused_when_flash_sale_sold_out`: the item came from a flash sale whose allocation is now full. The call is refused and nothing changes.
  - `test_undo_cancel_does_not_reapply_coupon`: the coupon-usage count is unchanged by the undo.
- [ ] **Step 2:** Run it. Expected: FAIL.
- [ ] **Step 3: Implement.**
  - The guard is true when the status is `cancelled` and there are no wallet rows.
  - `undoCancelByAdmin` runs inside the lock and re-checks the guard.
  - First re-claim the flash-sale allocation with `FlashSaleAllocationService::claim($order->customer, …)`. Build the items the same way checkout passes them; read `claim()` to see the shape it expects. Offers come before stock, the same order checkout uses.
  - Then reserve the stock with `REASON_ADJUSTMENT`.
  - Set `processing` and null the cancel fields.
  - Write the log and call `reconcile`.
- [ ] **Step 4:** Run the tests. Expected: PASS.
- [ ] **Step 5:** Commit: `feat(orders): admin can undo a parcel cancelled by mistake`.

### Task 4: Admin buttons

**Files:**
- Modify `app/Filament/Admin/Resources/SelfDeliveries/SelfDeliveryResource.php`: add the actions `reopenDelivered` and `reopenReturned` next to `undoDelivered`.
- Modify `app/Filament/Admin/Resources/Orders/Tables/OrdersTable.php`: add `undoCancelParcelAction()` and register it wherever `cancelParcel` is registered.
- Test: `tests/Feature/SelfDeliveryMistakeUndoAdminUiTest.php`.

**Labels and visibility:**
- `'Not delivered yet'` (visible when `canReopenDelivered`).
- `'Never came back'` (visible when `canReopenReturned`).
- `'Undo cancellation'` (visible when the order has a parcel where `canUndoCancel` is true; the select lists only those parcels).

Each action requires the reason field. Reuse `noteField()` on Self-Deliveries. Run each action through the existing `self::run(...)` or danger-notification pattern, so a `DomainException` or `InsufficientStockException` shows a danger notification and never a 500.

- [ ] **Step 1:** Write Livewire tests:
  - each action is visible and works on an eligible record;
  - each action is hidden on an ineligible one;
  - a refused undo shows a danger notification. Use the stock-sold-meanwhile case.
- [ ] **Step 2:** Run them. Expected: FAIL.
- [ ] **Step 3:** Add the actions.
- [ ] **Step 4:** Run them, then run the full suite with `php artisan test --compact`. Expected: PASS.
- [ ] **Step 5:** Commit: `feat(admin): buttons to undo self-delivery and cancellation mistakes`.
