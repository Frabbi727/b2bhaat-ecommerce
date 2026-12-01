# Admin seller details page — design

* **Date:** 2026-12-01
* **Owner:** Rabbi (admin / platform owner)
* **Status:** draft for approval

## Intent

When an admin opens a seller, they should see **everything about that seller on one page** and be able to **decide and act right there**, without hopping between Seller billing, Seller payouts, Orders and the journal.

The owner's words: see how much they sold, how much commission they gave, whether the commission was received, whether the subscription was paid, when and how much they paid — with filtering — so the admin can decide instantly and nothing slips.

The decisions the owner named: **suspend**, **mark a bill paid**, **pay out**. Agreed additions: extend grace, check a submitted payment proof, reject a payout, change commission rate (shortcut), **send a payment reminder SMS** (new), **admin notes** (new).

## Goals

- One admin page per seller, reached by clicking a seller in the Sellers list.
- A one-sentence status at the top saying what is going on with this seller right now (owes us / we owe them / overdue / grace ends / proof waiting).
- Tabs with real tables and filters (date presets + custom range, status, channel): **Overview, Orders, Commission, Bills & plan, Payouts, Money history, Notes**.
- A right-hand **decision panel** that stays visible while scrolling (layout B, chosen 2026-12-01): money owed both ways, grace end date, action buttons, latest notes, "Add note".
- Every action reuses the existing service that does it today, so locks, duplicate-payment guards, audit log, journal postings and SMS behave exactly as now.

## Non-goals

- No new accounting. All money figures come from the existing ledger services (`SellerLedgerStatementService`, `SellerMoneyService`), never recomputed from orders/wallets.
- No new commission or billing rules; no partial bill payment (owner decision 2026-11-08).
- No PDF/Excel export (CSV via existing Filament export only if already available on the table; otherwise skip).
- No bulk SMS campaigns; one reminder to one seller at a time.

## Anti-goals (would be a failure even if it works)

- A figure on this page that disagrees with the seller's own statement, the Money page, or the journal.
- "We owe them" and "they owe us" netted into one number.
- An action here that skips a check the original screen enforces (e.g. paying out twice, suspending without a reason).
- A second, diverging seller-money page left alive next to the new one.

## Constraints

- Filament 5 admin panel, Indigo primary, existing light/dark styling. PHP 8.5 strict types; Pint.
- Access: `super_admin` and `admin` only (same as `SellerMoneyPage::canAccess`).
- Shared host with 128 MB PHP memory: every tab is a paginated query; nothing loads all orders or all journal lines into PHP. Summary numbers use aggregate SQL.
- Times shown in `config('app.display_timezone')`; money via `App\Services\Formatting\Money::taka()`.
- BulkSMSBD via the existing `SendSmsJob` and `sms_templates`; masked logs as today.

## Approaches considered

1. **A Filament "View" page on `SellerProfileResource`, each tab a Filament table (relation managers / table widgets), custom Blade for the status line and the decision panel.** — **Chosen.** Filters, search, paging come free and look like the rest of the admin. Needs a few new relations on `SellerProfile`.
2. Grow the existing custom `SellerMoneyPage` with hand-built Blade filters and tables. Full design control, but more code, more bugs, and inconsistent with the other admin lists.
3. Links from the page to the existing list screens instead of tabs. Least work, but fails the goal of deciding from one place. Dropped.

## Design

### Entry and routing

- Clicking a seller row in **Sellers** opens the details page (`SellerProfileResource` `view` page). Edit stays available as a header action.
- The existing `SellerMoneyPage` (`/admin/sellers/{seller}/money`) is folded in: its summary and timeline become the decision panel and the **Money history** tab. The old route redirects to the new page's Money history tab; the row action "Money" on the Sellers list is replaced by "View".

### Header

Store name, joined date, plan name, commission rates (retail / wholesale; seller override if set), badges: KYC status, account status (active / grace period / payment due / suspended).

### Status line (top of main column)

One or two sentences built from facts, most urgent first, e.g.:
- "We are owed ৳4,280. Plan bill overdue 6 days; grace ends 3 Dec."
- "1 payment proof waiting for your check (bKash, ৳1,500)."
- "Withdrawal of ৳8,000 requested 2 days ago."
- Calm state: "All clear. Nothing owed either way."
Colour: amber when something needs action, red when suspended or books don't add up (`is_consistent` false), neutral otherwise.

### Summary boxes (follow the selected date range)

- **Orders** — count and value of this seller's sub-orders placed in range (from `sub_orders`; this is order activity, not money, so it is not a ledger figure).
- **Our commission** — net commission **from the journal**: commission revenue lines (account 4010) carrying this `seller_id`, entry date in range, posted and reversed entries netted, so refunds and reversals inside the window reduce it. Received vs owed per Commission rules.
- **Paid to them** — `PAYOUT_DISBURSED` journal entries for this seller in range; last payout amount and date.

The ledger services gain **date-range methods** for these (new aggregate queries on journal lines, filtered by `seller_id` and `entry_date`). The decision panel balances (owe us / we owe them) stay **as of now**, all-time, from the existing `summary()`.

### Decision panel (right, sticky)

- **They owe us** (total, split: balance below zero / unpaid bills, with overdue marker) — from `SellerMoneyService::summary()`.
- **We owe them** (on hold / ready / requested).
- **Grace ends** date when in grace period.
- Buttons (shown only when they apply):
  - Check payment proof (count) → approve/reject, existing `SellerInvoiceSettlementService::approveSubmittedPayment / rejectSubmittedPayment`.
  - Mark bill paid → existing `recordOfflinePayment` (pick the bill, method, reference).
  - Extend grace → existing extendGrace action logic.
  - Pay out / Reject payout → existing disburse / reject logic from `WalletTransactionsTable`, for a pending request.
  - Send reminder SMS (new, below).
  - Suspend seller (reason required) / Restore → `MonetizationSuspensionService`.
  - Change commission rate → opens the rate field from the seller profile form.
- **Notes**: latest 3 notes, "Add note", link to the Notes tab.

The existing action closures in `SellerMonetizationResource` and `WalletTransactionsTable` are extracted into reusable action classes so both the old screens and this page call the same code.

### Tabs (main column)

All tabs share one date filter at the top of the page (Today, 7 days, This month, Last month, Custom), default **This month**. Each tab adds its own filters.

| Tab | Rows | Filters | Row link |
|---|---|---|---|
| Overview | Small trend: orders and commission per day/week in range; top 5 products by value | — | — |
| Orders | Seller's sub-orders: number, date, status, channel, payment method, amount, commission | status, channel (retail/wholesale), payment (prepaid / courier COD / self-collected COD), search by number | admin order view |
| Commission | Delivered sub-orders with commission, how we get it ("cut from their payout" / "charged to their balance, they kept the cash"), received or owed | how collected, received/owed | journal entry |
| Bills & plan | Current plan, status and next due date; all seller invoices: number, type (plan fee, listing pack, COD commission, other), amount, issued, due, status, paid date, method | type, status (unpaid / waiting check / paid / void / refunded) | bill row actions: mark paid, check proof |
| Payouts | Withdrawal requests and payouts: amount, requested, status, paid date, method, reference | status | disburse / reject on pending rows |
| Money history | Existing `SellerMoneyService::timeline()` | date range, event type | journal entry |
| Notes | All notes and system-logged events (SMS sent, suspended, restored, bill marked paid), newest first | author, kind | — |

### Commission rules (how "received" is decided)

- Prepaid and courier-COD orders: commission is taken out before the seller's money is released, so it counts as **received** once delivered.
- Self-collected COD: commission is charged to the seller's balance. It counts as **owed** while the seller's balance is below zero / the COD commission bill is unpaid, **received** once that is cleared.
- Per-row status for self-collected COD uses the same rule at the seller level (builder's call on exact presentation; it must never show more "owed" than the ledger's "balance below zero").
- The date that puts a commission row "in range" is the **commission journal entry date** (delivery). A refund that reverses it shows as its own negative row on its own date, so the tab's total always equals the journal.

### Channel filter

Channel lives on order items, not sub-orders. The Orders filter means "**contains at least one line** of that channel". Amounts are not split by channel on this page.

### Which sellers open the View page

Approved sellers open View on row click. **Pending and rejected applicants still open Edit**, where applications are reviewed today; the View page 404s/redirects to Edit for them.

### Reminder SMS (new)

- New template key `seller_payment_reminder` in `SmsTemplateSeeder`, editable under SMS templates. Variables: store name, amount owed, oldest due date, link to the **existing** seller-panel billing page (`App\Filament\Seller\Pages\SubscriptionBilling`); no new public page.
- The button shows only when "they owe us" is above zero or the seller has an unpaid bill (due or not yet due).
- Button opens a modal with the filled-in message preview (editable before sending), sent to the seller's phone through `SendSmsJob`.
- Limit: one reminder per seller per 24 hours (button disabled with "sent today at 3:10 pm").
- Every send writes a system note ("Reminder SMS sent: ৳4,280") on the seller.

### Admin notes (new)

- New table `seller_admin_notes`: `seller_id` (user), `author_id` (nullable for system), `kind` (note / sms_reminder / suspended / restored / bill_paid / payout / grace_extended), `body`, timestamps. Model + factory.
- Admins can add notes; notes are not editable or deletable (it is a record of what happened). Seller never sees them.
- System notes are written **inside the services**, not the page buttons, so every path records them: `MonetizationSuspensionService` (manual and automatic suspend/restore, including `restoreAfterPayment`), offline payment / approved proof, payout disbursed/rejected, grace extended, reminder SMS. The old screens therefore write notes too.
- No backfill. The Notes tab also reads the existing `seller_suspension_events` so past suspensions show from day one.

## Testing

Feature tests (PHPUnit, factories) for: access (seller/customer get 403), each tab's filters returning the right rows, summary/commission totals matching the ledger services, each action calling through and writing a note, SMS rate limit, old money URL redirecting.

## Calls made by Claude (please check)

- Default date range "This month".
- Notes are append-only.
- Reminder SMS limited to once per 24 h per seller, and the message is editable before sending.
- The old "Money" page is merged into this page and its URL redirects.
- Row click on the Sellers list now opens View, not Edit (approved sellers only; applicants still open Edit).
- Commission and "paid to them" boxes follow the date range and come from new date-range journal queries; the owe-both-ways panel is always "as of now".
- Commission is dated by delivery (journal entry date); refunds show as negative rows on their own date.
- Channel filter = sub-order contains a line of that channel.
- System notes are written in the services, so old screens and automatic suspensions also record them; past suspensions are shown from the existing table.
- Reminder SMS links to the existing seller billing page and is available whenever anything is owed or unpaid.

## Left to the builder

Exact chart type on Overview, column widths, empty-state copy, icon choices, how relation managers vs. table widgets are wired for tabs that are not plain Eloquent relations (Money history).
