# Parcel Recall & Needs Attention Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An admin can recall a dispatched parcel (settled only when it comes back) and see every stuck order or stalled background process on one "Needs Attention" page.

**Architecture:** A recall is a set of nullable columns on `sub_orders`, written by a new `ParcelRecallService` and closed inside `CourierStatusService::updateStatus`. Needs Attention is a Filament page backed by `NeedsAttentionService`. Every check reuses the query of the command or service that should have handled the case; the only button that changes state is "Fix status", which calls `OrderStatusReconciler`.

**Tech Stack:** Laravel 12 / PHP 8.5, Filament 5, PostgreSQL in production, PHPUnit feature tests with `RefreshDatabase`.

**Spec:** `docs/superpowers/specs/2026-12-15-parcel-recall-and-needs-attention-design.md`

## Global Constraints

- A recall changes no stock, flash-sale allocation, escrow, wallet, refund, journal or order status. Settlement happens only through the existing Returned/Delivered paths.
- Lock order: order, then parcel (`Order::whereKey()->lockForUpdate()` before `SubOrder::whereKey()->lockForUpdate()`).
- Migration is additive and nullable only. No backfill.
- Recallable statuses are exactly `shipped`, `in_transit`, `out_for_delivery`.
- Recall outcomes are exactly `returned`, `delivered`, `withdrawn`.
- Stale thresholds: recall open ≥ 5 days, refund pending ≥ 5 days, scheduler heartbeat > 10 minutes, oldest queued job > 10 minutes, escrow held > release window + 24 h.
- Buyer SMS and seller SMS are dispatched with `DB::afterCommit` and wrapped in try/catch + `Log::warning`, matching `ParcelCancellationService::tellBuyerAfterCommit`.
- `SubOrder` already uses the `Auditable` trait, so recall field changes are audited automatically. Don't add a separate `AuditService` call.
- Follow `.ai/rules` (read `.ai/rules/index.md` first). Run `vendor/bin/pint --dirty --format agent` before every commit.

## Review Focus

1. **Two admins recall the same parcel at once.** The second must get "already recalled", not a duplicate tracking log. Pinned in Task 2 (`test_second_request_on_open_recall_is_refused`, run after re-reading the locked row).
2. **A recalled parcel that is a free replacement (`isReplacement()`).** `updateStatus` returns early for replacements, so the recall must still close. Pinned in Task 3.
3. **A courier webhook delivers a recalled parcel.** The recall closes as `delivered` and escrow settles normally. Pinned in Task 3.
4. **A failed job whose payload can't be unserialized** (a class renamed since). The page must still render and offer Forget, not crash. Pinned in Task 6.
5. **An order with zero parcels.** The mismatch check must skip it, as `reconcile()` does. Pinned in Task 5.

---

### Task 1: Recall columns on `sub_orders`

**Files:**
- Create: `database/migrations/2026_12_15_000001_add_recall_columns_to_sub_orders_table.php`
- Modify: `app/Models/SubOrder.php`
- Test: `tests/Feature/ParcelRecallTest.php` (created here, extended in Tasks 2–3)

**Interfaces:**
- Produces:
  - `SubOrder::RECALLABLE_STATUSES = ['shipped', 'in_transit', 'out_for_delivery']`
  - `SubOrder::RECALL_RETURNED = 'returned'`, `RECALL_DELIVERED = 'delivered'`, `RECALL_WITHDRAWN = 'withdrawn'`
  - `SubOrder::hasOpenRecall(): bool`
  - local scope `SubOrder::scopeWithOpenRecall(Builder $query): Builder` (`recall_requested_at` not null and `recall_closed_at` null)
  - relation `recallRequestedBy(): BelongsTo` → `User` via `recall_requested_by_user_id`

- [ ] **Step 1:** Write `test_open_recall_is_detected_from_columns`. Set `recall_requested_at = now()` → `hasOpenRecall()` is true and `SubOrder::withOpenRecall()->count() === 1`. Then set `recall_closed_at = now()` → false and 0.
- [ ] **Step 2:** Run `php artisan test --compact --filter=ParcelRecallTest`. Expected: FAIL (unknown column).
- [ ] **Step 3:** Create the migration with `php artisan make:migration add_recall_columns_to_sub_orders_table --no-interaction`. Columns: `recall_requested_at` timestamp nullable, `recall_requested_by_user_id` foreignId nullable constrained to `users` with `nullOnDelete()`, `recall_reason` string(255) nullable, `recall_closed_at` timestamp nullable, `recall_outcome` string(20) nullable. `down()` drops them. Add the fillable entries, datetime casts, constants, scope, relation and method to `SubOrder`.
- [ ] **Step 4:** Run the test. Expected: PASS.
- [ ] **Step 5:** Run pint, then commit with `feat(orders): recall columns on sub_orders`.

### Task 2: `ParcelRecallService` (request and withdraw)

**Files:**
- Create: `app/Services/Orders/ParcelRecallService.php`
- Modify: `app/Services/Sms/OrderNotificationService.php` (add a seller SMS)
- Test: `tests/Feature/ParcelRecallTest.php`

**Interfaces:**
- Consumes: Task 1's constants, scope and `hasOpenRecall()`.
- Produces:
  - `ParcelRecallService::request(SubOrder $subOrder, User $admin, string $reason): void`. Throws `DomainException`.
  - `ParcelRecallService::withdraw(SubOrder $subOrder, User $admin, string $reason): void`. Throws `DomainException`.
  - `ParcelRecallService::closeIfOpen(SubOrder $lockedSubOrder, string $outcome): void`. The caller already holds the lock and is inside a transaction. It sets `recall_closed_at` and `recall_outcome`. It does nothing if no recall is open.
  - `OrderNotificationService::sendParcelRecallToSeller(SubOrder $subOrder): bool`. Template key `seller_parcel_recalled`. Fallback text: `'Order #{order_number} on {store_name} was cancelled by B2Bhaat while with the courier. It is coming back to you: please receive it and tell us when it arrives.'`. Purpose `seller_parcel_recalled`. Follow `sendUnshippedParcelReminder`.

Test setup: copy `ParcelCancellationTest::setUp` (`MixedOrderFixture::create('cod', 'unpaid')`, `Queue::fake()`), then set the parcel to `in_transit` with a tracking number.

- [ ] **Step 1:** Write these tests:
  - `test_admin_recalls_in_transit_parcel`:
    - fields set (requested_by = admin id, reason saved);
    - one `OrderTrackingLog` whose title is `'Recall requested by B2Bhaat'` and whose description contains the reason;
    - `Queue::assertPushed(SendSmsJob::class)` twice: purposes `order_status_update` and `seller_parcel_recalled`.
  - `test_recall_moves_no_stock_money_or_status`:
    - variation `stock_quantity` unchanged;
    - `Refund::count()`, `WalletTransaction::count()` and `AccountingJournalEntry::count()` unchanged;
    - parcel fulfilment slug is still `in_transit`;
    - order status id unchanged.
  - `test_recall_refused_for_parcel_not_dispatched`: data provider `unfulfilled`, `processing`, `delivered`, `returned`, `cancelled`. Each throws `DomainException`.
  - `test_second_request_on_open_recall_is_refused`: throws `DomainException`, and only one recall tracking log exists.
  - `test_withdraw_closes_recall_without_sms`:
    - outcome `withdrawn`, `recall_closed_at` set;
    - a tracking log `'Recall withdrawn by B2Bhaat'` exists;
    - no new `SendSmsJob` after the request's two.
  - `test_withdraw_without_open_recall_is_refused`.
- [ ] **Step 2:** Run `php artisan test --compact --filter=ParcelRecallTest`. Expected: FAIL (class not found).
- [ ] **Step 3:** Implement the service. Lock order then parcel inside `DB::transaction`, and re-check status and open recall on the locked row. The buyer SMS goes through `OrderNotificationService::sendOrderStatusUpdate($order, "your parcel from {$store} was cancelled by B2Bhaat ({$reason}) and is being returned to the seller")`. Tracking log: `hub_location` `'B2Bhaat Support'`, `fulfillment_status_id` = the parcel's current status.
- [ ] **Step 4:** Run the tests. Expected: PASS.
- [ ] **Step 5:** Run pint, then commit with `feat(orders): parcel recall request and withdraw`.

### Task 3: Close recalls on Returned/Delivered; pause auto-close

**Files:**
- Modify: `app/Services/Logistics/CourierStatusService.php` (`updateStatus`)
- Modify: `app/Services/Logistics/SelfDeliveryResolutionService.php` (`silentOpenParcels`)
- Test: `tests/Feature/ParcelRecallTest.php`

**Interfaces:**
- Consumes: `ParcelRecallService::closeIfOpen()`, `SubOrder::scopeWithOpenRecall`.

- [ ] **Step 1:** Write these tests:
  - `test_courier_returned_closes_recall_and_settles_as_today`: call `CourierStatusService::updateStatus($parcel, 'returned')`.
    - outcome `returned`;
    - stock restored (same assertion as the existing returned tests in `CourierDeliveryLifecycleTest`);
    - COD order means `Refund::count() === 0`.
  - `test_prepaid_recalled_courier_parcel_records_refund_on_return`: `MixedOrderFixture::create('bkash', 'paid')`. After Returned, one `Refund` with `status = pending` and `amount = paidAmount()`.
  - `test_webhook_delivered_closes_recall_as_delivered`:
    - post to the courier webhook (reuse the signing helper in `CourierWebhookSecurityTest`);
    - outcome `delivered`;
    - an escrow hold exists as on a normal delivery.
  - `test_replacement_parcel_recall_closes_on_return`: mark the parcel as a replacement the way `ReplacementParcelService` tests do, recall it, return it. Outcome `returned`.
  - `test_silent_self_delivery_close_skips_recalled_parcel`:
    - a self-delivered parcel past its auto-confirm deadline (copy setup from `SelfDeliverySafeguardsTest`), recalled;
    - `artisan('orders:close-silent-self-deliveries')`;
    - parcel still `in_transit`, recall still open.
  - `test_recalled_cod_self_delivery_returned_by_admin_has_no_refund_or_seller_debit`:
    - recalled COD self-delivered parcel;
    - `SelfDeliveryResolutionService::markReturnedByAdmin`;
    - outcome `returned`, no `Refund`, and no new seller-debit `WalletTransaction` (the existing `buyerPaidForParcel: false` path).
  - `test_buyer_confirm_closes_recall_as_delivered`: `SelfDeliveryResolutionService::confirmByBuyer`. Outcome `delivered`.
- [ ] **Step 2:** Run the tests. Expected: FAIL on the recall assertions.
- [ ] **Step 3:** In `updateStatus`, right after the `OrderTrackingLog::create` and **before** the replacement early-return, call `app(ParcelRecallService::class)->closeIfOpen($subOrder, $statusSlug)` when `$statusSlug` is `delivered` or `returned`. In `silentOpenParcels()`, exclude open recalls with `->where(fn ($q) => $q->whereNull('recall_requested_at')->orWhereNotNull('recall_closed_at'))`. No other path needs changes, because all six `updateStatus` callers go through it.
- [ ] **Step 4:** Run `php artisan test --compact --filter='ParcelRecallTest|SelfDelivery|Courier'`. Expected: PASS.
- [ ] **Step 5:** Run pint, then commit with `feat(orders): close recalls on return or delivery, pause silent auto-close`.

### Task 4: Admin UI for recalls

**Files:**
- Modify: `app/Filament/Admin/Resources/Orders/Tables/OrdersTable.php` (new `recallParcelAction()` next to `cancelParcelAction`, and register it wherever `cancelParcel` is registered, including the `ViewOrder` header if it's there)
- Modify: the Orders infolist schema in `app/Filament/Admin/Resources/Orders/Schemas/` (dispatched-parcel explanation line)
- Modify: `app/Filament/Admin/Resources/CourierParcels/CourierParcelResource.php` and `app/Filament/Admin/Resources/SelfDeliveries/SelfDeliveryResource.php` (badge column, filter, Withdraw action)
- Test: `tests/Feature/ParcelRecallAdminUiTest.php`

**Interfaces:**
- Consumes: `ParcelRecallService::request/withdraw`, `SubOrder::RECALLABLE_STATUSES`, `withOpenRecall` scope.

Copy:
- Action label: `'Recall parcel'`.
- Modal heading: `'Recall a parcel from delivery?'`
- Modal description: `'The buyer is told the parcel is cancelled and on its way back. Nothing is refunded and no stock goes back until you record the parcel as Returned.'`
- Reason field: `'Reason (sent to the buyer)'`, required, max 120.
- Explanation line per dispatched parcel without an open recall: `"#{sub_order_number} is with {courier_name or 'the seller (self-delivery)'}: it can't be cancelled, recall it instead."`
- Badge: `'Recall requested'` (warning colour), with tooltip `"{reason} · {age}"`.
- Filter label: `'Recall requested'`.
- Withdraw modal description: `'The buyer was told this parcel is cancelled. Contact them before withdrawing.'`, with a required reason.
- A `DomainException` shows a danger notification, using the same pattern as `cancelParcel`.

- [ ] **Step 1:** Write these tests (use `Livewire::test` + `TestAction`, following `ParcelCancellationTest`'s `ViewOrder` tests):
  - `test_recall_action_visible_only_for_dispatched_parcels`;
  - `test_recall_action_records_recall`;
  - `test_courier_updates_filter_shows_recalled_parcels`;
  - `test_withdraw_action_closes_recall`.
- [ ] **Step 2:** Run the tests. Expected: FAIL.
- [ ] **Step 3:** Implement the actions, column, filter and infolist line.
- [ ] **Step 4:** Run the tests. Expected: PASS.
- [ ] **Step 5:** Run pint, then commit with `feat(admin): recall parcel actions and badges`.

### Task 5: Extract the "due" queries and build the stuck-order checks

**Files:**
- Modify:
  - `app/Services/Orders/OrderStatusReconciler.php`
  - `app/Console/Commands/ReleaseDeliveredEscrowCommand.php`
  - `app/Console/Commands/ExpireUnverifiedPaymentsCommand.php`
  - `app/Console/Commands/AlertUnshippedParcelsCommand.php`
- Create: `app/Services/Support/NeedsAttentionService.php`
- Test: `tests/Feature/NeedsAttentionStuckOrdersTest.php`

**Interfaces:**
- Produces (extracted and reused by the commands, with no behaviour change):
  - `OrderStatusReconciler::expectedStatusSlug(Collection $parcelStates, ?string $currentSlug): ?string`. A pure function. It returns the slug `reconcile()` would set, or `null` when it would leave the order alone. `reconcile()` is rewritten to use it.
  - `ReleaseDeliveredEscrowCommand::releasableParcels(int $deliveredStatusId): Builder`. This is the query as it stands today, including `withExists` and `with`.
  - `ReleaseDeliveredEscrowCommand::isDueForRelease(SubOrder $subOrder, Carbon $threshold): bool`. This is the per-parcel time check currently inside the chunk loop.
  - `ExpireUnverifiedPaymentsCommand::overdueOrders(int $timeoutHours): Builder`
  - `AlertUnshippedParcelsCommand::unshippedParcels(int $days): Builder`. This is the query **without** `whereNull('unshipped_alerted_at')`; `handle()` adds that itself.
- Produces (new):
  - `NeedsAttentionService::stuckItems(): Collection` of `array{key: string, reference: string, reason: string, since: Carbon, order_id: int, action: 'fix_status'|'open_order'|'open_courier'|'open_self_delivery'|'open_refunds'}`
  - `NeedsAttentionService::count(): int`
  - constant `NeedsAttentionService::STALE_DAYS = 5`

Each reason text, used exactly:
- `"Recall requested {age} ago, not back yet"`
- `"Order says {current}, parcels say {expected}"`
- `"Delivered {age} ago, escrow still held"`
- `"Refund owed for {age}, not paid"`
- `"Payment waiting for verification for {age}"`
- `"Not shipped {age} after the order"`

`{age}` is `diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE)`.

The mismatch check looks at orders updated within the last 180 days that have at least one parcel, loads `subOrders.fulfillmentStatus` in chunks of 200, and lists those where `expectedStatusSlug(...) !== null`.

- [ ] **Step 1:** Write tests. Each builds exactly one stuck case, asserts `stuckItems()` has one row with the given `action` and reason prefix, then moves the clock back inside the threshold and asserts 0 rows:
  - `test_lists_stale_recall`
  - `test_lists_order_status_mismatch_with_fix_status_action`
  - `test_skips_order_without_parcels`
  - `test_lists_escrow_held_past_window`
  - `test_lists_old_pending_refund`
  - `test_lists_overdue_payment_verification`
  - `test_lists_unshipped_parcel_even_after_alert_sent`
- [ ] **Step 2:** Run `php artisan test --compact --filter=NeedsAttentionStuckOrdersTest`. Expected: FAIL.
- [ ] **Step 3:** Extract the methods. Implement the service, using `StoreConfigurationService` for the existing thresholds (payment timeout hours, unshipped alert days, escrow release hours).
- [ ] **Step 4:** Run the new tests plus `--filter='Escrow|ExpireUnverified|Unshipped|OrderStatus|ParcelCancellation'`. Expected: all PASS. This proves the commands didn't change.
- [ ] **Step 5:** Run pint, then commit with `feat(admin): stuck-order checks reusing command queries`.

### Task 6: System checks (scheduler, queue, failed jobs)

**Files:**
- Modify: `routes/console.php` (heartbeat)
- Modify: `app/Services/Support/NeedsAttentionService.php`
- Test: `tests/Feature/NeedsAttentionSystemTest.php`

**Interfaces:**
- Produces:
  - `NeedsAttentionService::HEARTBEAT_KEY = 'scheduler:last-run'`
  - `NeedsAttentionService::schedulerSilentFor(): ?CarbonInterval`. Returns null when healthy. Missing key → interval since the 10-minute threshold can't be known, so it returns a "never seen" state as `CarbonInterval::days(999)`.
  - `NeedsAttentionService::oldestQueuedJobAge(): ?CarbonInterval`. Reads `min(created_at)` from `jobs` (unix int). Returns null when it is ≤ 10 minutes old or the table is empty.
  - `NeedsAttentionService::failedJobs(): Collection` of `array{uuid: string, job: string, failed_at: Carbon, error: string, retryable: bool}`. `job` comes from `payload.displayName`. `error` is the first line of `exception`. `retryable` is false when `displayName` is `App\Jobs\SendSmsJob` and the unserialized `data.command` has a `purpose` starting with `otp_`. It is also false when unserialize fails.
  - `NeedsAttentionService::retryFailedJob(string $uuid): void` runs `Artisan::call('queue:retry', ['id' => [$uuid]])` and refuses non-retryable jobs with `DomainException`.
  - `NeedsAttentionService::forgetFailedJob(string $uuid): void` runs `Artisan::call('queue:forget', ['id' => $uuid])`.
- Heartbeat: `Schedule::call(fn () => Cache::put(NeedsAttentionService::HEARTBEAT_KEY, now()->toIso8601String()))->everyMinute()->name('scheduler-heartbeat')->onOneServer();`

- [ ] **Step 1:** Write these tests:
  - `test_scheduler_silent_when_heartbeat_old`: put 11 minutes ago → not null; put 2 minutes ago → null.
  - `test_queue_stalled_when_oldest_job_old`: insert a `jobs` row with `created_at` 11 minutes ago.
  - `test_failed_otp_sms_is_not_retryable`: insert `failed_jobs` rows built with `json_encode` of a real `SendSmsJob` payload (`app(Queue::class)` payload, or serialize the command), one with purpose `otp_login` and one with `order_status_update`.
  - `test_retry_refuses_otp_job`
  - `test_retry_pushes_normal_job_back`: the row is removed from `failed_jobs`, and the `jobs` count goes up.
  - `test_corrupt_failed_job_payload_is_listed_not_retryable`
- [ ] **Step 2:** Run `php artisan test --compact --filter=NeedsAttentionSystemTest`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the tests. Expected: PASS.
- [ ] **Step 5:** Run pint, then commit with `feat(admin): scheduler, queue and failed-job health checks`.

### Task 7: Needs Attention page

**Files:**
- Create: `app/Filament/Admin/Pages/NeedsAttention.php` and its Blade view (follow `FinancialReconciliationPage` for structure and view location)
- Test: `tests/Feature/NeedsAttentionPageTest.php`

**Interfaces:**
- Consumes: everything `NeedsAttentionService` exposes from Tasks 5–6, and `OrderStatusReconciler::reconcile()`.

Page settings:
- slug `needs-attention`; title `'Needs Attention'`; navigation sort 0, ungrouped; icon `Heroicon::OutlinedExclamationTriangle`.
- `getNavigationBadge()` returns `count()` plus the number of failing system checks, or null when 0. Badge colour `danger`.

Layout:
- **Stuck orders** table: Reference · Problem · Since · action button. `fix_status` shows a **Fix status** button, which calls `reconcile()` and then a success notification `'Order status re-synced'`. The other actions are links to the order view, `CourierParcelResource` (with the recall filter), `SelfDeliveryResource`, or `RefundResource`.
- **System** section:
  - scheduler card: `"Scheduler hasn't run for {age}: check the cron job on the host."`
  - queue card: `"Background jobs aren't being processed: check the queue worker cron on the host."`
  - failed-jobs list with **Retry** (hidden when not retryable) and **Forget** (requires confirmation).
- Empty state: `'Nothing needs attention.'`

- [ ] **Step 1:** Write these tests:
  - `test_admin_sees_stuck_order_and_fixes_status`: the order status changes and the row disappears.
  - `test_non_admin_cannot_open_page`: a seller gets 403 at `/admin/needs-attention`.
  - `test_nav_badge_counts_problems`
  - `test_retry_button_hidden_for_otp_job`
  - `test_empty_state`
- [ ] **Step 2:** Run the tests. Expected: FAIL.
- [ ] **Step 3:** Implement the page.
- [ ] **Step 4:** Run `php artisan test --compact`. Expected: the full suite passes.
- [ ] **Step 5:** Run pint, then commit with `feat(admin): Needs Attention page`.

## Deploy note (for the owner, not a task)

Production must have the cron `* * * * * php artisan schedule:run` and a queue worker cron, for example `php artisan queue:work --stop-when-empty` every minute. The new page shows when either is missing.
