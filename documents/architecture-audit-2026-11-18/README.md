# E-commerce Architecture, Business Logic & Order Lifecycle Audit (2026-11-18)

Read-only audit of the whole platform, from the order's point of view: how an order is created, paid, split, shipped, delivered, settled, cancelled and refunded, and every money movement on the way. Branch `feature/improvement` at `90187cf`. **No application code was changed.**

## How this audit was done

- Every claim was traced in code from the route or panel action → Livewire component / controller → service → model → table. File references are `path:line` at `90187cf`.
- Earlier audits (`documents/audit-2026-11/`, `documents/audit-2026-11-wholesale/`) were used as leads only. Their open findings were re-checked in code. The 20 probe tests in `tests/Feature/WholesaleAudit/` were run today: **20 passed**. Each probe asserts the current (defective) behaviour, so those defects are still present.
- Owner decisions in `documents/audit-2026-11-wholesale/README.md` (COD flow, escrow 48 h, webhook-only courier delivery, partial-return rules, VAT deferred, etc.) are treated as the business rules. Code that follows them is not a defect.
- **Fact vs recommendation:** sections titled *Findings* describe what the code does today. Sections titled *Recommendation* are proposals.

## Reports

| Part | File | What it answers |
|---|---|---|
| A | `A_CURRENT_ARCHITECTURE.md` | How the application is built, where the business logic lives, module map, Mermaid diagram |
| B | `B_ORDER_LIFECYCLE.md` | The 22 steps from browsing to settlement, each with handler, tables, status changes, events, money and failure behaviour |
| C | `C_DATABASE_RELATIONSHIPS.md` | ER diagram of orders, sellers, products, payments, stock, commission, refunds, shipments, wallets and books; integrity review |
| D | `D_FINANCIAL_CALCULATIONS.md` | Every formula, with worked ৳ examples (multi-vendor, COD, self-delivery, coupon, partial return, cancellation) |
| E | `E_GAP_ANALYSIS.md` | Current vs recommended practice, area by area (implemented / partial / missing) |
| F | `F_RISK_ASSESSMENT.md` | All findings classified Critical / High / Medium / Low |
| G | `G_RECOMMENDED_ARCHITECTURE.md` | What to keep, refactor, redesign, introduce |
| H | `H_IMPLEMENTATION_ROADMAP.md` | Five phases, each item with files, tables, dependencies, migration risk, benefit |

## Headline verdict

The platform is **architecturally sound for its stage**: a modular monolith (Laravel 13, Livewire storefront, two Filament 5 panels) with business logic kept in services, a true parent-order / seller-sub-order split, per-parcel escrow, an idempotent wallet ledger, and a double-entry general ledger that PostgreSQL makes immutable. The money formulas reconcile to the poisha in every scenario checked (Part D).

What stops it being production-safe today is **a short list of input-trust and missing-workflow defects, not the architecture**:

1. **Critical:** a negative quantity can be put in the cart from the catalog quick view, lowering the order total (WA-CHK-02, still reproducible).
2. **Critical:** a quoted RFQ price leaks onto normal wholesale adds of the same product (WA-PRC-01).
3. **High:** coupon limits can be bypassed because checkout trusts a browser-held coupon id (WA-CHK-01).
4. **High:** sellers and admins cannot cancel or decline an order (WA-ORD-01). Courier parcels cannot be completed in production without the admin's manual courier-update screen, because there is no courier API.
5. **High (testing):** the test suite runs on SQLite, so the row locks and journal triggers that protect stock and money in production (PostgreSQL) are never exercised by tests.

None of these needs a redesign. Phase 1 of the roadmap (Part H) fixes them in the existing services.
