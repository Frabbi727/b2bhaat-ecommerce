# C. Database Relationship Diagram & Data-Integrity Review

## C.1 Core relationship diagram

Only the tables that carry orders, stock and money are shown. Column lists are abbreviated to the ones that matter. `FK→ (cascade|restrict|null)` is the delete rule in the migration.

```mermaid
erDiagram
    users ||--o| seller_profiles : "seller"
    users ||--o| seller_wallets : "seller (unique)"
    users ||--o{ products : "seller_id (cascade)"
    users ||--o{ orders : "customer_id (restrict)"
    users ||--o{ sub_orders : "seller_id (restrict)"

    products ||--o{ product_variations : "cascade"
    products ||--o{ product_prices : "tiers per channel (cascade)"
    product_variations ||--o{ product_prices : "optional (cascade)"
    products ||--o{ product_change_requests : "approval queue"

    orders ||--|{ sub_orders : "parent_order_id (cascade)"
    orders }o--|| payment_methods : "restrict"
    orders }o--|| order_statuses : "restrict"
    orders }o--|| payment_statuses : "restrict"
    orders }o--o| coupons : "coupon_id (null)"
    sub_orders }o--|| fulfillment_statuses : "restrict"
    sub_orders ||--|{ order_items : "cascade"
    sub_orders ||--o{ order_tracking_logs : "cascade"
    order_items }o--|| products : "restrict"
    order_items }o--o| product_variations : "null / restricted when ordered"
    order_items }o--o| flash_sale_products : "claim"

    coupons ||--o{ coupon_usages : "cascade"
    coupon_usages }o--o| orders : "null"

    sub_orders ||--o{ return_requests : "cascade"
    return_requests ||--o{ return_request_items : "restrict"
    return_request_items }o--|| order_items : "restrict"
    orders ||--o{ refunds : "restrict"
    sub_orders ||--o{ refunds : "restrict"
    return_requests ||--o| refunds : "unique"

    seller_wallets ||--o{ wallet_transactions : "restrict"
    wallet_transactions }o--o| sub_orders : "UNIQUE(sub_order_id,type)"
    wallet_transactions }o--o| return_requests : "UNIQUE(return_request_id,type)"

    accounting_periods ||--o{ accounting_journal_entries : "restrict"
    accounting_journal_entries ||--|{ accounting_journal_lines : "restrict + PG triggers"
    accounting_journal_lines }o--|| accounting_accounts : "restrict"
    accounting_journal_lines }o--o| sub_orders : "null"
    accounting_journal_lines }o--o| orders : "null"
    sub_orders }o--o| accounting_journal_entries : "courier_settlement_journal_id"

    users ||--o{ seller_subscriptions : "cascade"
    seller_plans ||--o{ seller_subscriptions : "restrict"
    users ||--o{ seller_invoices : "cascade"
    seller_invoices ||--o{ seller_payments : "restrict"

    users ||--o{ seller_journal_entries : "cascade"
    seller_journal_entries ||--|{ seller_journal_lines : "cascade"
    seller_journal_lines }o--|| seller_accounts : "restrict"

    orders {
        string order_number UK
        jsonb shipping_address "address snapshot + mfs sender"
        decimal total_amount "items+ship-discount"
        decimal shipping_amount
        decimal discount_amount
        decimal tax_amount "always 0 (VAT deferred)"
        string mfs_gateway "UK with mfs_transaction_id"
        string mfs_transaction_id
        string invoice_token UK
        string tracking_token
    }
    sub_orders {
        string sub_order_number UK
        decimal subtotal
        decimal commission_amount
        decimal shipping_amount
        string courier_name
        string tracking_number "NOT indexed"
        bool is_self_delivered
        string handover_code "hidden"
        timestamp courier_settled_at
    }
    order_items {
        decimal unit_price "snapshot"
        int quantity "no CHECK > 0"
        decimal total_price
        decimal commission_rate "snapshot"
        decimal unit_cost "snapshot"
        decimal original_unit_price
    }
    product_variations {
        string sku UK
        int stock_quantity "signed, no CHECK >= 0"
        decimal buy_price
        bool is_active
    }
    seller_wallets {
        decimal available_balance "may go negative (by design)"
        decimal escrow_held_balance
    }
    wallet_transactions {
        string transaction_type "15 types"
        decimal amount
        decimal running_balance
        string status "payouts only"
    }
    refunds {
        decimal amount
        string status "pending|paid"
        string method
        string reference "not unique"
    }
```

## C.2 How the money and stock tables relate (findings)

- **Order hierarchy:** `orders` 1 → N `sub_orders` (one per seller) 1 → N `order_items`. Shipping, commission and the seller's subtotal live on `sub_orders`. The coupon lives on `orders` and is allocated to parcels at read time (`SubOrder::allocatedDiscount`); it is **not stored per parcel**.
- **Payment data has no table of its own.** The method and status are FKs on `orders`. The MFS TrxID is in `orders.mfs_*` (unique per gateway). The sender number sits inside the `shipping_address` JSON (`CheckoutComponent.php:398-402`). There are no payment-attempt or gateway-callback records.
- **Shipment data has no table of its own.** Courier, tracking number, self-delivery flag and handover code are columns on `sub_orders`. History is in `order_tracking_logs`.
- **Seller money is recorded three times on purpose:**
  1. `seller_wallets` balances, mutable and updated under row lock;
  2. `wallet_transactions`, an append-style log, made idempotent by the unique indexes `(sub_order_id, transaction_type)` and `(return_request_id, transaction_type)` (`2026_11_10_080658_add_line_level_returns.php:47-64`);
  3. the platform **general ledger** (`accounting_journal_*`), double-entry. Each entry has a unique `idempotency_key`. On PostgreSQL, triggers stop posted entries being edited, deleted or unbalanced (`2026_11_09_080335_add_journal_integrity_guards.php`).
  
  The seller's own books (`seller_journal_*`) are a projection rebuilt from orders and wallet rows (`SellerBooksProjector`, `books:rebuild`). `AccountingReconciliationService` compares wallet vs ledger, pending payouts vs reserved payable, and pending refunds vs refund payable. It runs **only when an admin presses "Run audit"** (`FinancialReconciliationPage`).
- **Stock** is a single integer per variation, decremented at order time (`StockReservationService::reserveStock`). There is **no stock-movement ledger**. Manual adjustments are recorded in `audit_logs` only (`StockAdjustmentService.php:54-66`).

## C.3 Integrity review (findings)

| # | Finding | Evidence | Risk |
|---|---|---|---|
| DB-1 | `product_variations.stock_quantity` is a signed `integer` with no `CHECK (stock_quantity >= 0)`. The application check is skipped when backorders are on (`StockReservationService.php:42`). | `2026_10_28_000004…:45` | Negative stock is possible by design with backorders, and by bug otherwise. No database backstop. |
| DB-2 | `order_items.quantity` has no `CHECK (quantity > 0)` and `unit_price` none for `>= 0`. | `…000005…:56-57` | Lets WA-CHK-02 (negative lines) reach the database. |
| DB-3 | `sub_orders.tracking_number` has no index, and no uniqueness per courier. | `…000005…:43`; webhook lookup `CourierWebhookController.php:42-49` | Full table scan per webhook. A reused tracking number updates whichever parcel `first()` returns. |
| DB-4 | Deleting a **seller user** cascades to `seller_invoices`, `seller_subscriptions`, `seller_suspension_events`, `seller_journal_entries/lines` and `products`. The delete is blocked only by `sub_orders.seller_id` (restrict), and by `seller_payments.invoice_id` (restrict) once a bill has a payment. | `2026_11_07_000001…:39,60,78,95`; `2026_11_11_183242…:19,35,55` | A seller with unpaid bills or suspension history but no orders can be deleted, and that history goes with them. |
| DB-5 | `return_requests.customer_id` cascades on user delete. | `2026_10_28_163250…:17` | Low (users with orders can't be deleted), but inconsistent with the "financial records are kept" rule. |
| DB-6 | Status conventions are mixed: order, payment and fulfilment status are FK lookup tables; `return_requests.status`, `refunds.status`, `wallet_transactions.status`, `seller_invoices.status` are free strings with no `CHECK`. | migrations above | A typo in code creates a state no screen knows about. |
| DB-7 | `refunds.reference` (the refund TrxID) is not unique. Payout TrxIDs are checked, by journal metadata. | `2026_11_05_060250…:22`; `EscrowLedgerService.php:491-505` | One transfer can be recorded against two refunds. |
| DB-8 | The coupon share is not stored per parcel, so it is recomputed from all sibling parcels each time (`SubOrder.php:146-172`). | — | Correct today. If a parcel's `subtotal` ever changed, past shares would change too. |
| DB-9 | No `payments`, `payment_attempts` or `shipments` tables. | — | Fine for COD + manual MFS. Needed once a gateway or courier API is connected (Part G). |
| DB-10 | No stock-movement table. | — | Stock can't be audited or rebuilt. "Why is stock 7?" needs the audit log and order history combined. |
| DB-11 | `orders.tax_amount` is always 0; `vat_payable` exists in the chart but is unused. | `OrderSplitterService.php:162` | Owner-deferred. Not a defect. |
| DB-12 | **Good:** every FK and status column is indexed (`2026_11_09_044216…`); order and sub-order numbers, SKUs, invoice tokens, journal numbers and idempotency keys are unique; `order_items` snapshot price, rate and cost; ordered variations can't be deleted (`2026_11_09_141813…`); audit logs are append-only (`2026_11_09_045325…`). | | |

## C.4 Recommended relational structure (recommendation)

Keep the current core. Add, in this order (details in Part G/H):

```mermaid
erDiagram
    orders ||--o{ payments : "one per attempt"
    payments ||--o{ payment_events : "gateway callbacks (unique provider_event_id)"
    sub_orders ||--o{ shipments : "one per hand-over (future split shipping)"
    shipments ||--o{ order_tracking_logs : ""
    product_variations ||--o{ stock_movements : "order, cancel, return, adjust, import"
    sub_orders ||--o| sub_order_discounts : "stored coupon share"

    payments {
        string provider "cod|bkash_manual|sslcommerz"
        string provider_ref "UNIQUE(provider, provider_ref)"
        decimal amount
        string status "initiated|authorized|captured|failed|refunded"
    }
    stock_movements {
        int quantity_delta
        string reason
        string reference_type
        bigint reference_id
        int balance_after
    }
    shipments {
        string courier
        string tracking_number "UNIQUE(courier, tracking_number)"
        string status
    }
```

And database `CHECK` constraints: `order_items.quantity > 0`, `order_items.unit_price >= 0`, `product_variations.stock_quantity >= 0` (only while backorders are off, or drop backorders), and status `CHECK`s on the string status columns.
