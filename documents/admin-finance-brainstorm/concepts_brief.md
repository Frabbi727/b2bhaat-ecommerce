# Admin money overview and accounting audit

* **Author:** Rabbi
* **Date:** 2026-11-20
* **Method:** single-reviewer audit in the main session (the multi-reviewer Goldfish run was stopped and replaced by this, at the author's request). Every finding below names the file it comes from.

## Overview

The owner, who is not an accountant, wants to open the admin panel and see the whole money picture without confusion. They want to know:

- how much money the business holds
- what sellers owe the platform
- what the platform owes sellers
- what has been settled and what is still outstanding
- the platform's profit
- which sellers need follow-up

Every number should open up to show how it was calculated, and then the records behind it.

The main finding: **the accounting engine already exists and is mostly sound. What is missing is a view an owner can read, plus a few places where the numbers mix things the owner wants kept apart.** Most of the original brief (double-entry, profit and loss, balance sheet, cash flow, trial balance, reversals, settlements) is already built. Building it again would make two sources of truth, which is the problem the brief is trying to avoid.

## Analysis

### 1. What already exists and works (keep it)

| Area | Where | State |
|---|---|---|
| Double-entry journal: every entry balanced, one idempotency key per event so the same event can't be posted twice | `app/Services/Accounting/JournalPostingService.php` | Works |
| Accounting months, with close | `AccountingPeriodService`, admin "Accounting months" | Works |
| Reversal of a posted entry (never deleted) | `JournalPostingService::reverse()` (line 207); "Reverse" action on Journal entries | Works |
| Automatic entries for each money event: prepaid order, courier cash on delivery, self-collected cash on delivery, commission recognised at delivery, escrow release, refunds (full, partial, cancellation), payouts (requested, paid, rejected), seller bill payments | `app/Services/Accounting/EventPipeline/*` | Works |
| Courier cash settlement and gateway transfer settlement (with fees), with undo | `SettlementService.php` | Works |
| Income statement, balance sheet, cash flow, trial balance; date presets, print, CSV | `FinancialStatementService.php`, `app/Filament/Admin/Pages/*` | Works, but written for accountants |
| Reconciliation: seller wallets against the ledger, courier cash, gateway clearing, refunds owed; CSV export | `AccountingReconciliationService.php`, admin "Reconciliation" page | Works, but only when someone presses a button |
| Payouts: seller requests, admin pays with a transaction ID; a lock stops a double payment | `EscrowLedgerService::disbursePayout()` (around line 464), admin "Seller payouts" | Works |
| Seller's own books (P&L, balance sheet, ledger, product profit) | `app/Services/SellerAccounting/*`, seller panel "Accounts" | Works, seller-only |
| Money columns are `decimal(12,2)` / `decimal(14,2)`, not floats, in the database | migrations | OK |

### 2. Problems found

| # | Severity | Problem | Evidence | Effect for the owner |
|---|---|---|---|---|
| F1 | **High** | **What sellers owe us is netted against what we owe sellers.** A seller's wallet can go below zero, from commission on cash they collected themselves or refunds charged to them. The "Seller Negative Balance Receivable" account (1050) exists but nothing ever posts to it. The balance sheet sums each account across all sellers, so one seller's debt hides another seller's credit. | grep: no code uses `seller_receivable`; `FinancialStatementService::getBalanceSheet()` groups by account only (around line 170) | "We owe sellers ৳X" is too low by exactly what sellers owe us. This is the mix the brief says must never happen. |
| F2 | **High** | **The dashboard money figures are misleading.** "Platform Settled GMV" counts orders whose payment status is `refunded`, `partially_refunded` or `refund_pending`, so refunded money shows as sales. It leaves out cash-on-delivery orders until they're paid, covers all time with no date filter, and doesn't come from the books. "Active Escrow Reserve" reads the wallet table, not the ledger. There is no revenue, profit, payables or expenses figure. | `app/Filament/Admin/Widgets/AdminStatsOverview.php`; `PaymentStatus::MONEY_RECEIVED` (`app/Models/PaymentStatus.php:14`) | The first screen the owner sees overstates sales and says nothing about profit or who owes what. |
| F3 | **High** | **"How much money do we have" has no single answer.** Cash is counted as only "Cash in hand" plus "Bank". Money in bKash/Nagad sits in "Payment Gateway Clearing", and seller payouts sent by bKash/Nagad also come out of that same account. So its balance mixes "money in our bKash" with "money in transit". | `FinancialStatementService.php:281` (`CASH_ACCOUNT_SLUGS`); `PayoutJournalHandler.php:91` | The cash figure is too low whenever money is kept in bKash/Nagad. |
| F4 | High | **Unpaid seller bills are not in the books.** Subscription and listing-pack bills are booked only when paid. A bill that is issued but unpaid is invisible to the accounts. It is visible only on the "Seller billing" list. | `MonetizationJournalHandler::recordSellerPayment()`, the only entry point | "Sellers owe us" leaves out unpaid bills. (Cash-on-delivery commission bills are different: that debt is already a negative wallet, see F1, so it must not be counted twice.) |
| F5 | Medium | **The admin can't open one seller and see their money.** The per-seller statement services are used only in the seller panel. The admin seller page is a list and an edit form. | `SellerLedgerStatementService` and `SellerFinancialReportService` are used only under `app/Filament/Seller`; `SellerProfileResource` | Following up a seller means visiting four screens (payouts, billing, journal, orders). |
| F6 | Medium | **Reconciliation never runs by itself, and it gets heavier as sellers grow.** `verifyAllSellers()` checks every wallet one by one with ledger queries, on page load or button press. | `AccountingReconciliationService.php:207`; no entry in `routes/console.php` | Mistakes are found only if someone looks. The page could become one of the memory-heavy pages (roadmap 4.6). |
| F7 | Medium | **There is nowhere simple to record running costs.** The chart of accounts has only three cost accounts: discounts, gateway fees and courier. Hosting, SMS (BulkSMSBD), staff and marketing can only be entered as a manual journal against an account the admin creates. | `database/seeders/AccountingChartOfAccountsSeeder.php` | "Profit" really means profit before running costs. |
| F8 | Medium | **Subscription income is booked all at once when paid.** "Deferred Subscription Revenue" (2050) is never used. | grep: no code uses `deferred_subscription_revenue` | Fine for monthly plans. A yearly plan shows a year of income in one month. |
| F9 | Low | Money is added up in PHP as floats, rounded to 2 decimals. Storage is exact. Small rounding drift is possible when adding many lines; the code already cleans up "-0.00". | `(float)` and `round(…, 2)` in the handlers | Low risk. Don't rewrite; new adding-up code should round once at the end. |
| F10 | Low | Payouts are paid in full only, and there is no printable receipt. Duplicate protection exists. Seller bills must be paid in full (the owner decided this on 2026-11-08). | `WalletTransactionsTable.php` (disburse) | Partial payments in the brief conflict with an earlier owner decision. Keep the decision. |
| F11 | Low | Product cost (`order_items.unit_cost`) is often empty. | `2026_11_11_183241_add_unit_cost_to_order_items_table.php` | Product or seller profit can't be calculated honestly. Show how much cost data is missing instead of guessing. |
| F12 | Low | Unused create/edit pages for wallet transactions (not routed). | `app/Filament/Admin/Resources/WalletTransactions/Pages` | Clean-up only (roadmap 5.6). |

### 3. Parts of the brief that do not fit this business

- **Cost of goods and gross profit for the platform.** The platform never buys or holds stock. Its income is commission, subscription fees, listing packs and delivery fees. Its direct costs are courier charges, gateway fees and the discounts it pays for. "Gross profit on goods" belongs to the seller and already exists in the seller's own books. The platform view should show **platform income − platform costs**, and never order value as profit.
- **Product and category profitability for the platform** reduces to commission per product or category. That's useful, but it isn't profit.
- **PDF/Excel export of every report** needs a new library (owner approval required). Large exports are also risky with 128 MB of memory. CSV and print already exist and open in Excel.
- **Tax report:** VAT/BIN is deferred by the owner.
- **Rebuilding double-entry:** already done. Rebuilding it would create a second source of truth.

### 4. The core idea: one overview page, built only from the books

Add one admin page, **"Money"**, shown first under Finance. Every figure comes from the ledger, except unpaid bills (F4), which come from the bills table and are labelled as such. Each card has a **"How is this worked out?"** link that shows the formula in one sentence and opens the journal lines behind it.

| Card | Formula (accounts) | Plain-English label |
|---|---|---|
| Money we hold | Cash in hand + Bank + bKash/Nagad wallet (after F3) | "Money in our accounts today" |
| We owe sellers | Sum of **positive** seller balances in 2010 escrow + 2020 wallet + 2030 payouts requested | "Sellers' money we are holding" (split: on hold / ready / requested) |
| Sellers owe us | Sum of **negative** seller wallet balances + unpaid subscription and listing bills (cash-on-delivery commission bills excluded, so nothing counts twice) | "Money sellers must pay us" (split: from cash they collected / unpaid bills) |
| Refunds we owe buyers | 2040 Customer Refund Payable | "Refunds not sent yet" |
| Cash on the way from couriers | 1040 Courier COD Receivable | "Cash couriers still have to pay us" |
| Our income (period) | 4010 commission + 4020 subscription + 4030 listing + 4040 delivery | "What we earned" (one bar per source) |
| Our costs (period) | 5010 discounts + 5020 gateway + 5030 courier + running costs (F7) | "What it cost us" |
| Profit (period) | Income − costs | "Profit", with a note if running costs haven't been entered |

Below the cards, there is a **"Needs follow-up"** list:
- sellers with overdue bills
- sellers with a negative balance
- payouts waiting more than N days
- refunds not sent
- courier cash older than N days
- the last reconciliation result (green, or N differences)

Date presets: Today, Yesterday, This week, This month, Last month, Custom. Balance cards show "as of" the end date; income, cost and profit cards cover the period.

**Seller money page (admin):** opened from a seller. Four boxes, never mixed:
1. We owe them
2. They owe us
3. Paid to them (all time, last payout)
4. Waiting (on hold until a date; payout requested)

Below the boxes: a timeline that combines orders delivered, commission, refunds, bills, payments and payouts, each line with its running balance and a link to its journal entry. The page reuses `SellerLedgerStatementService` and `SellerFinancialReportService` instead of new calculations.

**Example postings** (already in the code; the overview only reads them):

| Event | Debit | Credit |
|---|---|---|
| Courier delivers a ৳1,000 cash-on-delivery parcel (commission ৳100, delivery ৳60, buyer paid ৳1,060) | Courier COD receivable 1,060 | Seller escrow 900 · Commission revenue 100 · Delivery revenue 60 |
| Courier pays us, minus its ৳50 charge | Bank 1,010 · Courier expense 50 | Courier COD receivable 1,060 |
| 48 h later the seller's money is released | Seller escrow 900 | Seller wallet 900 |
| Seller requests a payout of ৳900, admin pays by bKash | Seller wallet 900 → Payouts requested 900 → (paid) Payouts requested 900 | Payouts requested 900 → bKash/Nagad wallet 900 (today: gateway clearing, see F3) |
| A seller delivers ৳1,000 themselves and keeps the cash | Seller wallet 100 (the seller now owes us) | Commission revenue 100 |

## Goals vs. Non-Goals

* **In-scope goals:**
  - Fix F1 to F4, so the numbers say what they mean.
  - The "Money" overview page, with "how is this worked out" on every figure.
  - The admin seller money page.
  - A simple "Record a running cost" form that posts a balanced entry (F7).
  - Daily automatic reconciliation with an alert (F6, roadmap 4.2).
  - Replace the misleading dashboard cards (F2).
  - The roadmap items folded in below.
* **Out-of-scope non-goals:**
  - Rebuilding the journal or the statements.
  - Cost of goods and gross profit for the platform.
  - PDF/Excel libraries.
  - Tax/VAT report.
  - Courier API (3.10) and payment gateway (3.1).
  - Partial payment of seller bills (owner decision 2026-11-08).
  - Product search (4.3).

## Alternatives Weighed

- **Rebuild the accounting as the brief describes.** Rejected by the author's own rule ("do not duplicate existing features") and by the finding that the engine works. A rebuild would bring a migration risk on live data for no gain.
- **Calculate the overview straight from orders, wallets and bills (the way the current dashboard does).** Rejected: that is how F2 happened. Two ways of adding up drift apart, and the brief requires the dashboard to agree with the books.
- **Book every seller bill as a receivable when it's issued (full accrual).** Deferred: it is more correct, but it changes how existing bills and their payments are posted. Showing unpaid bills on the overview, clearly labelled, meets the goal first. Revisit if the owner wants the balance sheet itself to show them.
- **Post seller debts into account 1050 with new entries (instead of splitting at report time).** Rejected for now: it needs a new posting every time a wallet crosses zero, and a fix-up of past data. Splitting positive and negative per-seller balances when reading gives the same totals with no change to posted history.
- **Add PDF/Excel export now.** Rejected: it needs a new dependency and is risky on 128 MB. CSV and print already cover it.

## Key Decisions & Staging for Next Steps

**Proposed order**, merged with the roadmap:

1. **Phase A: correct numbers and a stable site**
   - F1: split seller balances into "owe them" and "owe us" in the balance sheet and the new services.
   - F2: dashboard cards from the books; refunds no longer counted as sales.
   - 4.2 / F6: daily reconciliation job with an admin alert, processed in batches.
   - 4.1: lighter escrow-release job.
   - 4.6: find the page that runs out of memory (the reconciliation page and the reports are suspects).
   - F3: once the owner answers question 1 below.
2. **Phase B: the owner can see everything**
   - The "Money" overview page, with explanations and drill-down.
   - The admin seller money page (F5).
   - Unpaid bills on the overview (F4).
   - "Needs follow-up" list.
3. **Phase C: complete the picture**
   - Running-cost form and cost accounts (F7).
   - 4.4 / 4.5: caching in checkout and when an order is split.
   - 3.4: return escalation, which pauses escrow release.
   - 5.7: refund owed vs paid on the buyer timeline.
   - 5.5: withdraw wholesale access.
   - 5.3: price-change message.
   - 5.1: "Confirmed" rename.
   - 5.6 / F12: dead pages.
   - 5.4: channel badge.
   - 5.2: one date format.
   - F8: once the owner answers question 3.

**Testing and reconciliation strategy:**
- Every new figure gets a feature test that posts known events and checks the figure against the trial balance.
- Phase A adds a test that the "owe them" and "owe us" totals always equal the net ledger balance.
- The daily reconciliation job becomes the live check that the overview agrees with the books.
- All tests also run on PostgreSQL in CI, as they do today.

**Owner decisions (2026-11-20), taken on the author's recommendation:**

1. Buyers "Send Money" to the platform's bKash/Nagad number, so that money is cash the platform holds: add a "bKash/Nagad wallet" cash account; moving it to the bank is a transfer, not income (F3).
2. Running costs: a simple "Record a cost" form with fixed categories (hosting & domain, SMS, staff, marketing, other); optional, and the profit card says so when none are entered (F7, Phase C).
3. All paid plans renew every 30 days (`seller_plans.billing_cycle_days`), so booking subscription income when paid is right; F8 is dropped.
4. Unpaid subscription and listing bills count in "Sellers owe us" as their own line; COD commission bills are excluded because that debt is already a negative wallet (F4).

Phase A started on branch `feature/finance-phase-a`.

**Questions that were put to the owner** (answered above):

1. When buyers pay by bKash/Nagad, where does the money stay: a bKash account you keep money in, or do you move it to the bank? (Decides F3.)
2. Which running costs do you pay (hosting, SMS, staff, ads), and do you want to enter them each month so profit is real? (Decides F7.)
3. Are seller plans paid monthly or yearly? (Decides F8.)
4. Should unpaid seller bills count in "Sellers owe us" on the overview? (Recommended: yes, shown as their own line.)
