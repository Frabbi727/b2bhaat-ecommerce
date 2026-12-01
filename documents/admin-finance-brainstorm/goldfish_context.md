# Goldfish context: admin money overview and accounting audit

Project root: `/Users/fazlerabbi/Desktop/projects/TONMY SOFT/b2bhaat-ecommerce` (Laravel, Filament 5, PHP 8.5, PostgreSQL in production and CI, SQLite in local tests).

## Anchored hypothesis (confirmed by the author)

The admin (the owner, who is not an accountant) should open B2B Haat and see the whole money picture in plain words: what the business holds, what sellers owe the platform, what the platform owes sellers, what is settled, what is outstanding, platform profit, and which sellers need follow-up. Every number can be clicked to show how it is calculated, and again to show the exact records behind it. The work starts with an audit of the existing accounting (double-entry journal, financial statements, settlements, seller books) to check the numbers are right, match each other and include every money flow. It builds on that existing accounting, not a duplicate, and is planned together with roadmap items 4.1–5.7 and 3.4 in `documents/architecture-audit-2026-11-18/H_IMPLEMENTATION_ROADMAP.md`.

The author's own words when asked for detail: "I really do not know, I just want to make it easy and user friendly and in details so that as an admin I can see the whole picture, so no confusion."

## The author's original request (summary of a long brief they pasted)

A senior architect / accountant style audit and redesign of:
1. Admin dashboard: total sales, orders, active sellers, pending seller payments, seller payables, amounts collected from sellers, outstanding dues, platform revenue, expenses, profit/loss, pending withdrawals, overdue seller payments, sellers with balances, top and risky sellers; each figure explained; date filters (today, yesterday, this week, this month, previous month, custom).
2. Seller financial management: per-seller sales, orders, returns, cancellations, discounts, commission, subscription and listing charges, payable, collected, paid, outstanding, overdue, next due date, status; keep "seller owes platform", "platform owes seller", "settled" and "pending" strictly separate; per-seller ledger.
3. Professional accounting: double-entry with balanced, traceable entries; check revenue, COGS, gross/net profit, commission, subscription and listing income, discounts, refunds, returns, cancellations, shipping, gateway charges, expenses, seller payable, customer receivable, cash/bank, liabilities, adjustments, settlements; no double counting, no refunds as revenue, partial payments, immutable history.
4. P&L analysis: revenue, direct costs, gross and net profit, margin; per seller, product, category; monthly trends; refund impact; expense breakdown; never treat order value as platform profit; flag missing cost data instead of inventing profit.
5. Settlement workflow: pending settlements, review statement, full/partial payment with method and reference, receipts, history, overdue, reversals; no duplicate payments.
6. Reports: P&L, balance sheet, cash flow, trial balance, general ledger, journal, seller payable/receivable, seller statement, commission, subscription, listing fee, refund/return, expense, sales/tax; filters; PDF/Excel export.
7. Database audit: FKs, decimal precision, duplicate risks, indexes, soft deletes, races, rollbacks, constraints; one source of truth for balances; no float math.
8. Admin UI/UX: summary cards, clear tables, status indicators, search, filters, seller detail pages, timelines, clear positive/negative balances, BDT formatting, responsive, explain every figure.
9. Business rules: duplicate payments/commissions, wrong refunds, partial settlements, cancellations, returns, suspension, subscription expiry, unpaid listing charges, manual adjustments, status changes after payment, history edits, negative balances; full audit trail; never delete posted entries.
10. Process: understand → map workflows → findings rated Critical/High/Medium/Low → proposed architecture → phased plan. Do not blindly rewrite, do not duplicate features, never assume financial values, keep seller and platform accounts separate, dashboard figures must reconcile with accounting records.

## Facts already established

- Existing accounting code: `app/Services/Accounting/` (JournalPostingService, ChartOfAccountsService, FinancialStatementService, GeneralLedgerService, SettlementService, AccountingReconciliationService, AccountingPeriodService, SellerLedgerStatementService, EventPipeline/), `app/Services/SellerAccounting/` (per-seller books: SellerBooksProjector, SellerFinancialReportService, SellerManualEntryService…), `app/Services/Escrow/EscrowLedgerService.php`, `app/Services/Monetization/` (seller bills, subscriptions, COD deficit).
- Existing admin screens: `app/Filament/Admin/Pages/` (BalanceSheetPage, IncomeStatementPage, CashFlowStatementPage, TrialBalancePage, FinancialReconciliationPage), `app/Filament/Admin/Resources/` (AccountingAccounts, AccountingJournalEntries, AccountingPeriods, WalletTransactions, Refunds, SellerMonetization, SellerPlans, SellerProfiles), `app/Filament/Admin/Widgets/` (AdminStatsOverview and charts).
- Business rules confirmed by the owner, prior audits and roadmap: `documents/architecture-audit-2026-11-18/` (A–H), `documents/audit-2026-11/`, `docs/BUSINESS_AND_SYSTEM_ARCHITECTURE.md`, `PRODUCT.md`.
- The platform does not own stock; sellers do. Platform income is commission, subscription fees, listing packs and delivery fees; the platform's direct costs are courier charges, gateway charges (no gateway chosen yet) and refunds it funds. Order lines have an often-empty `unit_cost` (seller's cost).
- Cash on delivery is common; buyer money is held in escrow 48 h after delivery, then moves to the seller's wallet; sellers request payouts; COD commission the seller owes becomes a deficit, then a bill, then suspension if unpaid.
- Production is cPanel shared hosting with a 128 MB PHP memory limit (500 errors already seen). The owner deploys manually.
- No new Composer/npm dependency without the owner's approval (PDF/Excel export would need one).
- Courier API integration is out of scope (no third-party courier account).
- Users: phone-first sellers; the admin is the non-accountant owner.

## Ask of the reviewers

Stress-test the hypothesis and its scope in BRAINSTORM mode. Read the code to ground claims. Separate what already exists (and works or is broken) from what is missing; name the weakest assumptions, the risk of duplicating existing features, ordering and dependency problems with the roadmap items, and the smallest version that delivers "the admin sees the whole money picture without confusion".
