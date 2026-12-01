# Admin Seller Details Page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** One admin page per approved seller showing orders, commission (received/owed), bills and plan, payouts, money history and notes, with filters, and a sticky decision panel to suspend, mark bills paid, pay out, extend grace, check payment proofs, send a reminder SMS and add notes.

**Architecture:** A Filament `ViewRecord` page on `SellerProfileResource` with a custom Blade layout (main column + sticky right panel). Tabs are Filament relation managers (real tables, filters, paging). Money figures come only from the journal through `SellerMoneyService` (extended with date-range methods). Every action reuses existing services through shared action builders that the old screens also use; services write system notes into a new `seller_admin_notes` table.

**Tech Stack:** Laravel 12-style app on PHP 8.5, Filament 5, Livewire, PHPUnit, Tailwind (Filament theme), BulkSMSBD via `SendSmsJob`.

**Spec:** `docs/superpowers/specs/2026-12-01-admin-seller-details-design.md`

## Global Constraints

- Access: roles `super_admin` and `admin` only; sellers and customers get 403.
- Money figures from the journal only (`accounting_journal_lines` with `seller_id`), posted + reversed entries, netted; never from `sub_orders.commission_amount` sums. Order count/value is the one non-ledger figure.
- "We owe them" and "they owe us" are never netted together.
- Every query paginated or aggregated in SQL (128 MB memory host). No loading all orders/lines into PHP.
- Times in `config('app.display_timezone')`; money via `App\Services\Formatting\Money::taka()`.
- No new composer/npm dependencies.
- `declare(strict_types=1)`, typed signatures, PHPDoc array shapes; run `vendor/bin/pint --dirty --format agent` before each commit.
- Copy is plain English, sentence case; buttons name the action ("Mark bill paid", "Send reminder SMS", "Suspend seller").
- Reminder SMS: template key `seller_payment_reminder`; at most one per seller per 24 hours; message editable before sending; link = seller panel `SubscriptionBilling` page URL.
- Notes are append-only (no edit/delete); seller never sees them.
- Default date range: this month.
- Pending/rejected applicants keep opening Edit; only `SellerProfile::isApproved()` sellers open View.

## Review Focus

1. A seller with **no journal lines, no orders, no plan** (just approved) — page renders, boxes show ৳0, status line says "All clear", no action errors. → test in Task 6.
2. A **refund reversing commission in the same date range** — Commission box and tab show the net, equal to the journal. → test in Task 3.
3. **Double click / two admins** on Mark bill paid or Pay out — second attempt shows the existing "already done" notification, no double posting, only one note written. → test in Task 4.
4. **Reminder SMS when the seller has no phone** or nothing is owed — button hidden; direct call returns a refusal, no job dispatched. → test in Task 5.
5. **Old bookmark `/admin/sellers/{id}/money`** — redirects to the new page's Money history tab, for approved sellers; 404 for non-sellers. → test in Task 9.

---

### Task 1: Admin notes storage

**Files:**
- Create: migration `create_seller_admin_notes_table` (via `php artisan make:migration --no-interaction`)
- Create: `app/Models/SellerAdminNote.php`, `database/factories/SellerAdminNoteFactory.php`
- Create: `app/Services/Sellers/SellerNoteRecorder.php`
- Modify: `app/Models/SellerProfile.php` (relation)
- Test: `tests/Feature/Sellers/SellerNoteRecorderTest.php`

**Interfaces:**
- Produces:
  - Table `seller_admin_notes`: `id`, `seller_id` (FK users, cascade), `author_id` (nullable FK users, nullOnDelete), `kind` string(32), `body` text, timestamps; index (`seller_id`, `created_at`).
  - `SellerAdminNote` constants `KIND_NOTE='note'`, `KIND_SMS_REMINDER='sms_reminder'`, `KIND_SUSPENDED='suspended'`, `KIND_RESTORED='restored'`, `KIND_BILL_PAID='bill_paid'`, `KIND_PAYMENT_REJECTED='payment_rejected'`, `KIND_PAYOUT_PAID='payout_paid'`, `KIND_PAYOUT_REJECTED='payout_rejected'`, `KIND_GRACE_EXTENDED='grace_extended'`; relations `seller(): BelongsTo`, `author(): BelongsTo`. No `updated`/`deleted` allowed: model `booted()` throws `LogicException` on `updating` and `deleting`.
  - `SellerNoteRecorder::record(int $sellerId, string $kind, string $body, ?User $author = null): SellerAdminNote`
  - `SellerProfile::adminNotes(): HasMany` (`seller_id` → `user_id`), latest first.

- [ ] **Step 1: Write failing tests**
  - `test_it_records_a_note_with_author` — record(kind note, body "Phone e kotha holo") → row exists, `author_id` = admin.
  - `test_a_system_note_has_no_author` — author null allowed.
  - `test_notes_cannot_be_edited_or_deleted` — `update()` and `delete()` throw `LogicException`; row unchanged.
- [ ] **Step 2: Run** `php artisan test --compact tests/Feature/Sellers/SellerNoteRecorderTest.php` — FAIL (class missing).
- [ ] **Step 3: Implement** migration, model, factory, recorder, relation.
- [ ] **Step 4: Run** same command — PASS. `php artisan migrate` locally.
- [ ] **Step 5: Pint and commit** `feat(sellers): admin notes on sellers`

---

### Task 2: Services write system notes; extend grace moves into a service

**Files:**
- Modify: `app/Services/Monetization/MonetizationSuspensionService.php` (`suspendSeller`, `restoreAfterPayment`, `restoreSeller`; add `extendGrace`)
- Modify: `app/Services/Monetization/SellerInvoiceSettlementService.php` (`recordOfflinePayment`, `approveSubmittedPayment`, `rejectSubmittedPayment`)
- Modify: `app/Services/Escrow/EscrowLedgerService.php` (`disbursePayout`, `rejectPayout`)
- Modify: `app/Filament/Admin/Resources/SellerMonetization/SellerMonetizationResource.php` (extendGrace closure calls the new service method)
- Test: `tests/Feature/Sellers/SellerSystemNotesTest.php`

**Interfaces:**
- Consumes: `SellerNoteRecorder::record()` (Task 1), injected via constructor.
- Produces: `MonetizationSuspensionService::extendGrace(User $seller, int $days, ?User $actor = null): CarbonInterface` — same logic as today's inline closure (adds days to `grace_period_ends_at ?? now()`, sets subscription status grace_period and profile `monetization_status` grace_period); throws `DomainException` when the seller has no active subscription or `$days` not in 1..30; returns new end date.

Notes are written **after** the change commits (inside the same transaction is fine), only when the change actually happened (an already-paid bill or already-disbursed payout writes nothing). Bodies, exact:
- suspend: `"Suspended: {reason}"` (author = actor; automatic → null)
- restore: `"Restored. {n} products reactivated."`
- bill paid: `"Bill {invoice_number} marked paid: ৳{amount} by {method}"`
- payment rejected: `"Payment proof rejected for bill {invoice_number}: {reason}"`
- payout paid: `"Paid out ৳{amount} by {channel}, TrxID {trx}"`
- payout rejected: `"Payout of ৳{amount} rejected: {reason}"`
- grace: `"Grace extended by {days} days, now ends {d M Y}"`

- [ ] **Step 1: Write failing tests**, one per event above, each asserting exactly one `seller_admin_notes` row with the kind and body; plus `test_automatic_suspension_writes_a_note_without_author`, `test_paying_an_already_disbursed_payout_writes_no_second_note`, `test_extend_grace_rejects_zero_days`.
- [ ] **Step 2: Run** `php artisan test --compact tests/Feature/Sellers/SellerSystemNotesTest.php` — FAIL.
- [ ] **Step 3: Implement** recorder calls and `extendGrace`; point the old extendGrace closure at it.
- [ ] **Step 4: Run** the new test file plus `php artisan test --compact --filter='Monetization|Payout|Escrow|Suspension'` — all PASS.
- [ ] **Step 5: Pint and commit** `feat(sellers): record seller events as admin notes`

---

### Task 3: Date-range seller figures from the journal

**Files:**
- Modify: `app/Services/Accounting/SellerMoneyService.php`
- Test: `tests/Feature/Accounting/SellerMoneyPeriodTest.php` (copy setup/`postEntry` helper style from `tests/Feature/Accounting/MoneyOverviewPageTest.php`)

**Interfaces:**
- Produces:
  - `SellerMoneyService::periodFigures(int $sellerId, string $from, string $to): array{orders_count: int, orders_value: float, commission_net: float, commission_owed: float, commission_received: float, paid_to_them: float}`
    - `$from`/`$to` are `Y-m-d` in display timezone, inclusive.
    - `orders_count`/`orders_value`: `sub_orders` of seller created in range (sum `subtotal`).
    - `commission_net`: on `commission_revenue` lines with this `seller_id`, entries posted/reversed, `entry_date` in range: credit − debit.
    - `commission_owed`: `min(commission charged on self-delivered COD in range, max(-net_balance_now, 0))` where self-delivered COD commission is from entries with `financial_event = cod_self_delivered`; never above "balance below zero" from `summary()`.
    - `commission_received`: `commission_net − commission_owed`.
    - `paid_to_them`: `reserved_payout_payable` debits on `payout_disbursed` entries in range.
  - `SellerMoneyService::commissionLinesQuery(int $sellerId): \Illuminate\Database\Query\Builder` — one row per journal entry touching `commission_revenue` for the seller: `entry_id`, `entry_date`, `journal_number`, `financial_event`, `sub_order_id`, `sub_order_number`, `amount` (credit − debit). Used by the Commission tab (Task 7).
  - `SellerMoneyService::timeline()` gains optional `?string $from = null, ?string $to = null, ?string $event = null` filters (existing callers unchanged).

- [ ] **Step 1: Write failing tests**
  - `test_commission_in_range_is_net_of_a_refund_in_the_same_range` — post commission 100 on 2026-11-10, refund reversal debit 100 on 2026-11-12 → `commission_net` 0.0 for Nov; 100.0 for 1–11 Nov.
  - `test_self_collected_commission_is_owed_while_balance_is_below_zero` — `cod_self_delivered` wallet debit 100 / commission credit 100 → owed 100.0, received 0.0; after `cod_deficit_paid` 100 → owed 0.0.
  - `test_owed_never_exceeds_balance_below_zero`.
  - `test_paid_to_them_counts_only_disbursed_payouts_in_range`.
  - `test_orders_count_and_value_follow_the_range`.
  - `test_timeline_filters_by_date_and_event`.
- [ ] **Step 2: Run** `php artisan test --compact tests/Feature/Accounting/SellerMoneyPeriodTest.php` — FAIL.
- [ ] **Step 3: Implement** with aggregate SQL (one query per figure; poisha integer maths like `summary()`).
- [ ] **Step 4: Run** test file + `tests/Feature/Accounting/MoneyOverviewPageTest.php` — PASS.
- [ ] **Step 5: Pint and commit** `feat(accounting): seller figures for a date range`

---

### Task 4: Shared seller decision actions

**Files:**
- Create: `app/Filament/Admin/Support/SellerDecisionActions.php`
- Modify: `app/Filament/Admin/Resources/SellerMonetization/SellerMonetizationResource.php`, `app/Filament/Admin/Resources/WalletTransactions/Tables/WalletTransactionsTable.php` (use the builders; behaviour identical)
- Test: `tests/Feature/Sellers/SellerDecisionActionsTest.php`

**Interfaces:**
- Produces (static, each returns `Filament\Actions\Action`, record type `SellerProfile` unless stated; copy existing labels/schemas/notifications verbatim from the current closures):
  - `checkSubmittedPayment(): Action`
  - `markBillPaid(): Action` (today's `recordOfflinePayment`; name `markBillPaid`, label "Mark bill paid")
  - `extendGrace(): Action` (calls `MonetizationSuspensionService::extendGrace`)
  - `suspend(): Action`, `restore(): Action`
  - `payOut(): Action` and `rejectPayout(): Action` — on a `SellerProfile` page these pick the seller's oldest pending payout (`WalletTransaction::isPendingPayout()`); `payOutTransaction(): Action` / `rejectPayoutTransaction(): Action` are the `WalletTransaction` record versions used by the payouts table. Both call `EscrowLedgerService::disbursePayout/rejectPayout`.
  - helper `submittedPayments(SellerProfile): Collection` and `unpaidBillOptions(SellerProfile): array` move here from the resource.

- [ ] **Step 1: Write failing tests** (Livewire against the Seller billing list and, later, the View page)
  - `test_mark_bill_paid_from_billing_list_still_works` — bill status paid, one `bill_paid` note.
  - `test_marking_the_same_bill_twice_records_once` — second call shows "No unpaid bill", one payment row, one note.
  - `test_pay_out_twice_disburses_once`.
  - `test_suspend_requires_a_reason`.
- [ ] **Step 2: Run** `php artisan test --compact tests/Feature/Sellers/SellerDecisionActionsTest.php` — FAIL.
- [ ] **Step 3: Implement** builders; replace inline closures in both old screens.
- [ ] **Step 4: Run** test file + `php artisan test --compact --filter='SellerMonetization|WalletTransaction|Payout'` — PASS.
- [ ] **Step 5: Pint and commit** `refactor(admin): shared seller decision actions`

---

### Task 5: Payment reminder SMS

**Files:**
- Modify: `database/seeders/SmsTemplateSeeder.php`
- Create: `app/Services/Sellers/SellerPaymentReminder.php`
- Modify: `app/Filament/Admin/Support/SellerDecisionActions.php` (add `sendReminder(): Action`)
- Test: `tests/Feature/Sellers/SellerPaymentReminderTest.php`

**Interfaces:**
- Consumes: `SellerMoneyService::summary()`, `SellerNoteRecorder::record()`, `SendSmsJob`.
- Produces:
  - Template: key `seller_payment_reminder`, name "Seller payment reminder", placeholders `store_name`, `amount_owed`, `due_date`, `billing_url`; `content_en`: `Dear {store_name}, you owe B2Bhaat BDT {amount_owed} (due {due_date}). Please pay here: {billing_url}`; `content_bn`: `প্রিয় {store_name}, B2Bhaat-এ আপনার {amount_owed} টাকা বাকি (শেষ তারিখ {due_date})। পরিশোধ করুন: {billing_url}`.
  - `SellerPaymentReminder::canSend(User $seller): bool` — true when `they_owe_us.total > 0` or any unpaid bill, seller has a phone, and no `sms_reminder` note in the last 24 h.
  - `SellerPaymentReminder::lastSentAt(User $seller): ?CarbonInterface`
  - `SellerPaymentReminder::preview(User $seller): string` — filled template (falls back to `content_en` text above if template inactive); `due_date` = oldest unpaid bill due date or "now".
  - `SellerPaymentReminder::send(User $seller, string $message, User $admin): void` — throws `DomainException` when `! canSend()`; dispatches `SendSmsJob($phone, $message, 'seller_payment_reminder')`; records note kind `sms_reminder`, body `"Reminder SMS sent: ৳{amount}"`.
  - Action `sendReminder`: modal with editable `Textarea message` (default `preview()`, max 480), hidden when `! canSend()`; when blocked by the 24 h limit, a disabled button with tooltip "Sent today at {g:i a}".

- [ ] **Step 1: Write failing tests** (`Queue::fake()`)
  - `test_it_sends_the_edited_message_and_writes_a_note`.
  - `test_it_refuses_a_second_reminder_within_24_hours`.
  - `test_it_refuses_when_nothing_is_owed` and `test_it_refuses_when_the_seller_has_no_phone` — no job pushed.
  - `test_preview_fills_amount_and_billing_link`.
- [ ] **Step 2: Run** `php artisan test --compact tests/Feature/Sellers/SellerPaymentReminderTest.php` — FAIL.
- [ ] **Step 3: Implement**; run `php artisan db:seed --class=SmsTemplateSeeder` locally.
- [ ] **Step 4: Run** test file — PASS.
- [ ] **Step 5: Pint and commit** `feat(sellers): payment reminder SMS from admin`

---

### Task 6: View page shell, status line and decision panel

**Files:**
- Create: `app/Filament/Admin/Resources/SellerProfiles/Pages/ViewSellerProfile.php`
- Create: `resources/views/filament/admin/resources/seller-profiles/view-seller-profile.blade.php` (+ partials `_status-line`, `_decision-panel`, `_summary-boxes`)
- Create: `app/Services/Sellers/SellerStatusLine.php`
- Modify: `SellerProfileResource.php` (`'view' => ViewSellerProfile::route('/{record}')`), `Tables/SellerProfilesTable.php` (`recordUrl`: View for approved, Edit otherwise; replace "Money" row action with "View")
- Test: `tests/Feature/Sellers/SellerDetailsPageTest.php`

**Interfaces:**
- Consumes: `SellerMoneyService::summary()` and `periodFigures()` (Task 3), `SellerDecisionActions::*` (Tasks 4–5), `SellerProfile::adminNotes()` (Task 1).
- Produces:
  - `SellerStatusLine::for(SellerProfile $profile, array $summary): array{tone: 'calm'|'attention'|'danger', sentences: list<string>}` — order: suspended / books inconsistent (danger); amount owed + oldest overdue bill + grace end; payment proofs waiting; payout requested; else `"All clear. Nothing owed either way."`. Sentences e.g. `"We are owed ৳4,280. Plan bill overdue 6 days; grace ends 3 Dec."`, `"1 payment proof waiting for your check (bKash, ৳1,500)."`, `"Withdrawal of ৳8,000 requested 2 days ago."`.
  - `ViewSellerProfile` public props `string $rangePreset = 'this_month'`, `?string $from`, `?string $to` (presets: today, 7_days, this_month, last_month, custom); `mount()` redirects to Edit when `! $record->isApproved()`; `getHeaderActions()`: Edit, Change commission rate (modal with the two rate fields from `SellerProfileForm`); decision panel actions: checkSubmittedPayment, markBillPaid, extendGrace, payOut, rejectPayout, sendReminder, suspend/restore, plus `addNote` (Textarea body required, max 1000 → `SellerNoteRecorder::record(kind note)`).
  - Layout B: `grid lg:grid-cols-[1fr_18rem]`, right panel `lg:sticky lg:top-20`; stacks on mobile with the panel **above** tabs. Header: store name, joined date, plan, commission rates, badges (KYC, monetization status).

- [ ] **Step 1: Write failing tests**
  - `test_admin_sees_the_page_for_an_approved_seller` (assertOk, sees store name, "They owe us").
  - `test_a_brand_new_seller_shows_all_clear_and_zeroes` (Review Focus 1).
  - `test_status_line_mentions_overdue_bill_and_grace_end`.
  - `test_pending_applicant_redirects_to_edit`.
  - `test_seller_and_customer_get_403`.
  - `test_add_note_appears_in_the_panel`.
  - `test_changing_the_range_changes_the_summary_boxes` (set `rangePreset` to last_month).
- [ ] **Step 2: Run** `php artisan test --compact tests/Feature/Sellers/SellerDetailsPageTest.php` — FAIL.
- [ ] **Step 3: Implement**; reuse the markup/classes of `resources/views/filament/admin/pages/seller-money-page.blade.php` for the boxes.
- [ ] **Step 4: Run** test file — PASS. Run `npm run build` if new Tailwind classes don't show.
- [ ] **Step 5: Pint and commit** `feat(admin): seller details page with decision panel`

---

### Task 7: Orders and Commission tabs

**Files:**
- Modify: `app/Models/SellerProfile.php` — `subOrders(): HasMany` (`SubOrder`, `seller_id`, `user_id`)
- Create: `app/Filament/Admin/Resources/SellerProfiles/RelationManagers/OrdersRelationManager.php`, `CommissionRelationManager.php`
- Create: `app/Filament/Admin/Support/DateRangeFilter.php` — `make(string $column, string $default = 'this_month'): Filter` with the five presets
- Modify: `SellerProfileResource::getRelations()`
- Test: `tests/Feature/Sellers/SellerDetailsTabsTest.php`

**Interfaces:**
- Consumes: `SellerMoneyService::commissionLinesQuery()` (Task 3).
- Produces: tab order Overview, Orders, Commission, Bills & plan, Payouts, Money history, Notes (set via `getRelations()` order and each manager's `$title`).
  - Orders: columns number, date, status (fulfillment badge), channel (Retail / Wholesale / Both, from item `sales_channel_id`s), payment (Prepaid / Courier COD / Self-collected COD from `orders.payment_method_id` + `is_self_delivered`), amount (`subtotal`), commission (`commission_amount`, labelled "Commission (expected)"); filters: DateRangeFilter(`created_at`), status, channel (`whereHas('items', sales_channel_id = ?)`), payment; search by `sub_order_number`; row URL = admin `ViewOrder` of the parent order.
  - Commission: table over `commissionLinesQuery()` (use `->query()` with a `SubOrder`-keyed Eloquent wrapper or Filament custom-data table — builder's call); columns date, sub-order, event label (`SellerMoneyService::eventLabel`), how collected ("Cut from their payout" / "Charged to their balance (they kept the cash)"), amount (negative for reversals), received/owed badge per spec rule; filters DateRangeFilter(`entry_date`), how collected, received/owed; footer sum = `periodFigures()['commission_net']` for the same range; row link to journal entry view.

- [ ] **Step 1: Write failing tests**
  - `test_orders_tab_filters_by_status_channel_and_range`.
  - `test_mixed_channel_sub_order_appears_under_both_channel_filters`.
  - `test_commission_tab_total_equals_the_journal_for_the_range` (with a reversal row shown negative).
  - `test_other_sellers_rows_never_appear`.
- [ ] **Step 2: Run** `php artisan test --compact tests/Feature/Sellers/SellerDetailsTabsTest.php` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Pint and commit** `feat(admin): orders and commission tabs on seller details`

---

### Task 8: Overview, Bills & plan, Payouts, Money history and Notes tabs

**Files:**
- Modify: `app/Models/SellerProfile.php` — `invoices(): HasMany` (`SellerInvoice`, `seller_id`, `user_id`), `walletTransactions(): HasManyThrough` (via `SellerWallet`)
- Create: `RelationManagers/BillsRelationManager.php`, `PayoutsRelationManager.php`, `MoneyHistoryRelationManager.php` (custom Blade content reusing the timeline table from `seller-money-page.blade.php`, with date + event filters bound to `SellerMoneyService::timeline()`), `NotesRelationManager.php`, `OverviewRelationManager.php` (custom content: orders and commission per day/week chart via a Filament `ChartWidget`, top 5 products by value in range)
- Test: extend `tests/Feature/Sellers/SellerDetailsTabsTest.php`

**Interfaces:**
- Consumes: `SellerDecisionActions::markBillPaid/checkSubmittedPayment/payOutTransaction/rejectPayoutTransaction` (Task 4), `SellerMoneyService::timeline()` filters (Task 3), `SellerAdminNote` (Task 1).
- Produces:
  - Bills & plan: header block with current plan, subscription status, next due date; table of invoices: number, type label (Plan fee / Listing pack / Commission on cash they collected / Other fee), amount, issued, due, status, paid date, method; filters type, status, DateRangeFilter(`created_at`); row actions Mark bill paid / Check payment proof (unpaid / pending rows only).
  - Payouts: `walletTransactions` where type payout: amount, requested, status, paid date, channel, TrxID; filter status, DateRangeFilter; row actions pay / reject on pending.
  - Notes: `adminNotes` union read of `seller_suspension_events` (shown as kind suspended/restored, author from `action_by_user_id`); filters author, kind; no edit/delete actions; header action Add note.

- [ ] **Step 1: Write failing tests**
  - `test_bills_tab_marks_a_bill_paid_from_the_row`.
  - `test_payouts_tab_pays_a_pending_request_once`.
  - `test_money_history_filters_by_event`.
  - `test_notes_tab_shows_past_suspensions_and_has_no_delete`.
- [ ] **Step 2: Run** test file — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Pint and commit** `feat(admin): bills, payouts, history and notes tabs on seller details`

---

### Task 9: Retire the old Money page, full regression

**Files:**
- Modify: `app/Filament/Admin/Pages/SellerMoneyPage.php` — `mount()` redirects to `SellerProfileResource::getUrl('view', ['record' => $profile, 'activeRelationManager' => <money history index>])`; keep the 404 for non-sellers
- Delete: `resources/views/filament/admin/pages/seller-money-page.blade.php` once no longer referenced
- Modify: links pointing at `SellerMoneyPage::getUrl` (Money overview follow-up list, etc.) → seller details page
- Modify: `tests/Feature/Accounting/MoneyOverviewPageTest.php` (page assertions now follow the redirect)
- Test: `tests/Feature/Sellers/SellerDetailsPageTest.php`

- [ ] **Step 1: Write failing tests** `test_old_money_url_redirects_to_money_history_tab`, `test_old_money_url_404s_for_a_non_seller`.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement**; `grep -rn "SellerMoneyPage" app resources` must show only the page class itself.
- [ ] **Step 4: Run** `php artisan test --compact` — full suite PASS (report the count).
- [ ] **Step 5: Pint and commit** `refactor(admin): fold seller money page into seller details`
