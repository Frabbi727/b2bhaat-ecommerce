# A. Current Architecture Report

## A.1 Stack and inventory (facts)

| Layer | Technology | Size |
|---|---|---|
| Framework | Laravel 13.17, PHP 8.5 (`composer.json`) | 460 PHP files in `app/` |
| Customer site | Livewire full-page components, Blade, Tailwind (`app/Livewire/Storefront/*`, 18 components) | `routes/web.php` |
| Admin panel `/admin` | Filament 5 (`app/Filament/Admin/*`, 30 resources, 9 pages) | super_admin only (`User.php:226-228`) |
| Seller panel `/seller` | Filament 5 (`app/Filament/Seller/*`, 11 resources, 9 pages) | sellers only |
| Public API | `routes/api.php`: register/login (Sanctum), catalog read, tracking, courier webhook | 4 controllers |
| Database | PostgreSQL in production (`.env.example:32`); 73 migrations | ~60 tables |
| Queue / cache / session | `database` driver for all three (`.env.example:39,50,52`) | No Redis |
| Scheduler | 10 jobs in `routes/console.php` | cron on cPanel |
| SMS | BulkSMSBD / Mock / Log drivers (`app/Services/Sms/Drivers/*`), queued `SendSmsJob` | |
| Email | Queued listeners (`app/Listeners/*`, all `ShouldQueue`) | |
| Payments | **No gateway integration.** COD, manual bKash/Nagad (TrxID checked by admin), mock gateway in local/testing only (`PaymentMethod.php:48-63`) | |
| Courier | **No courier API.** Seller types a tracking number; delivery is set by the signed webhook (`VerifyCourierSignature`) or the admin's "Record update" screen (`CourierParcelResource.php:82-119`) | |
| Tests | 162 feature + 7 unit test files; run on **SQLite in-memory** (`phpunit.xml:27-28`) | |

### Modules and where their logic lives

| Module | Entry points (UI) | Business logic (services) | Tables |
|---|---|---|---|
| Catalog & approval | `ProductCatalog`, `ProductDetail`, `SellerStore`, seller `ProductResource`, admin `ProductApprovals` | `Catalog/PriceSet`, `Catalog/ProductApprovalService`, `Inventory/*` | products, product_variations, product_prices, product_change_requests, categories, brands, attributes |
| Cart & pricing | `ProductDetail`, `ProductCatalog` quick view, `CartComponent` | `Cart/CartSessionService` (tiers, MOQ, flash price), `Promotions/FlashSalePricing` | **session only** (`b2bhaat_cart_items`) |
| Coupons | `CartComponent`, `CheckoutComponent` | `Cart/CouponService`, `Models/Coupon` | coupons, coupon_usages |
| Checkout & order split | `CheckoutComponent::placeOrder` | `Orders/OrderSplitterService`, `Inventory/StockReservationService`, `Logistics/ShippingCalculatorService`, `Monetization/MonetizationEngineService`, `Promotions/FlashSaleAllocationService` | orders, sub_orders, order_items |
| Payment | checkout; admin `OrdersTable` verify/reject | `Payments/PaymentVerificationService`, `ExpireUnverifiedPaymentsCommand` | orders (status + `mfs_*` columns) |
| Fulfilment & delivery | seller `SubOrdersTable` actions, courier webhook, admin `CourierParcelResource` | `Logistics/CourierStatusService`, `Logistics/SelfDeliveryService`, `Logistics/CourierBookingService` | sub_orders, order_tracking_logs |
| Cancellation / returns / refunds | buyer `OrderTracking`, seller & admin `ReturnRequests`, admin `Refunds` | `Orders/OrderDisputeService`, `Orders/PartialReturnService`, `Orders/RefundRecorder`, `Orders/OrderStatusReconciler` | return_requests, return_request_items, refunds |
| Escrow & seller wallet | seller wallet pages, admin `WalletTransactions` | `Escrow/EscrowLedgerService`, `ReleaseDeliveredEscrowCommand` | seller_wallets, wallet_transactions |
| Platform books | admin accounting pages | `Accounting/JournalPostingService` + 8 `EventPipeline/*JournalHandler`, `SettlementService`, `AccountingReconciliationService`, `FinancialStatementService` | accounting_accounts, accounting_journal_entries, accounting_journal_lines, accounting_periods |
| Seller books | seller "Accounts" pages | `SellerAccounting/SellerBooksProjector`, `SellerJournalPostingService` | seller_accounts, seller_journal_entries, seller_journal_lines |
| Monetization | admin `SellerPlans`, `SellerMonetization`; seller billing | `Monetization/*` (7 services), 4 scheduled commands | seller_plans, seller_subscriptions, seller_invoices, seller_payments, seller_suspension_events |
| Promotions | admin & seller `FlashSales`, admin `Coupons`, `Banners` | `Promotions/*` | flash_sales, flash_sale_products, coupons, banners |
| RFQ (wholesale quotes) | `CustomerRfqs`, `QuotationController`, seller `RfqRequests` | `Rfq/RfqNotificationService`, `CartSessionService` (override price) | rfq_requests |
| KYC | `WholesaleUpgrade`, `BecomeSeller`, admin approvals | `Kyc/ApplicationReviewService` | users, seller_profiles |
| Notifications | — | `Sms/*`, `Email/*`, listeners | sms_logs, sms_templates, otps, email_logs |
| Audit | everywhere (trait `Auditable`, middleware) | `Audit/*`, `LogAuditJob` | audit_logs (append-only) |

## A.2 How the modules talk to each other (findings)

- **Synchronous service calls inside one database transaction** are the main integration style. Checkout opens a transaction (`CheckoutComponent.php:425`), the splitter opens a nested one (`OrderSplitterService.php:82`), and stock, flash-sale claims, escrow holds, journal posting and coupon redemption all join it. When any step throws, the whole order rolls back. This is the right choice for a monolith of this size.
- **Domain events are used only for side effects after commit**: `OrderPlacedEvent`, `ConsignmentStatusUpdatedEvent`, `PayoutStatusUpdatedEvent`, `RefundSettledEvent`, seller KYC events. Their listeners are queued and send email only (`AppServiceProvider.php:105-106`). SMS is sent directly from services through `OrderNotificationService`, wrapped in try/catch so a failing SMS never breaks an order (`CheckoutComponent.php:488-496`).
- **Model hook:** `SubOrder::booted()` sends a status SMS and fires the email event after commit on every fulfilment change (`SubOrder.php:41-61`).
- **Accounting is called directly, not by events.** Each money-moving service calls its journal handler in the same transaction, e.g. `EscrowLedgerService::releaseFromEscrow` → `EscrowReleaseJournalHandler::recordEscrowRelease` (`EscrowLedgerService.php:252`). The wallet and the general ledger therefore can't drift apart through a lost event.
- **Status ownership:** the order's status is derived from its parcels by `OrderStatusReconciler` (`OrderStatusReconciler.php:27-70`). It is never edited by hand (`OrderForm.php:10-13`, `OrderPolicy::create/delete = false`).

## A.3 How data moves (findings)

```
Browser ──Livewire (wire:click / wire:model)──▶ Livewire component (public props, validation)
   │                                                     │
   │                                                     ▼
   │                                       Services (pricing, split, stock, escrow, journals)
   │                                                     │  DB::transaction + lockForUpdate
   │                                                     ▼
   │                                               PostgreSQL (orders, wallets, journals; triggers guard journals)
   │                                                     │
   └──◀── HTML diff ◀── render() ◀───────────────────────┘
Cart state: server-side session (database session driver), never in the DB.
Side effects: DB::afterCommit → SMS (direct), events → queued email listeners → jobs table → queue:work.
Courier: POST /api/v1/webhooks/courier (HMAC, timestamp, replay cache) → CourierStatusService::updateStatus.
```

Implications that matter later:

- **The cart lives only in the session.** Prices, quantities and the applied coupon are held server-side, so the browser can't edit them directly. But Livewire **public properties** are browser-controlled. Three of them reach money code without a server-side check: `ProductCatalog::$quickViewQuantity` (WA-CHK-02), `CheckoutComponent::$appliedCoupon` (WA-CHK-01), and the `is_quoted` flag inherited from an existing cart line (WA-PRC-01). See Part F.
- **Order lines are copied from the cart**, and `refreshPrices()` re-prices them right before the order is placed (`CheckoutComponent.php:288`). The splitter then trusts `unit_price` from the cart (`OrderSplitterService.php:202, 235`). It does not re-price on its own.

## A.4 Separation of responsibilities: assessment

| Question | Finding |
|---|---|
| Is business logic out of controllers? | **Mostly yes.** Controllers are thin. Two exceptions: refund "Mark paid" logic lives in the Filament action (`RefundResource.php:91-121`), and the checkout component holds part of the payment-method branching and the coupon re-validation (`CheckoutComponent.php:350-485`). |
| Is there one place per rule? | **Mostly.** Tier pricing is only in `CartSessionService`; commission rate is only in `MonetizationEngineService::resolveCommissionRate`; status moves are only in `CourierStatusService::ALLOWED_TRANSITIONS`; coupon share is only in `SubOrder::allocatedDiscount`. |
| Duplicated logic | (1) **Stock release + flash release + tracking log + status change** is written out five times: `OrderDisputeService::cancelSubOrder` (:72-104), `resolveReturnRequest` (:287-312), `PaymentVerificationService::cancelUnpaidConsignments` (:123-156), `CourierStatusService::handleReturnedConsignment` (:183-198), `ReleaseExpiredStockReservationsCommand` (:91-125). (2) **Shipping is computed twice**: once by checkout (passed in as `shipping_amount`) and again by the splitter for each parcel (`OrderSplitterService.php:133-141, 216`), with no check that they agree (WA-MNY-03). (3) **Coupon validated twice from different sources**: by code from the browser array, then redeemed by id (`CheckoutComponent.php:357-371, 460-467`). |
| Conflicting logic | (1) The **"pending + unpaid" expiry job never matches a real order.** Checkout moves every order to `confirmed` in the same transaction that creates it (`CheckoutComponent.php:433-456`), so `inventory:release-expired-reservations` (`ReleaseExpiredStockReservationsCommand.php:62-66`) does nothing in practice. MFS expiry is done by `payments:expire-unverified` instead. (2) **Revenue timing differs by payment method.** For prepaid orders the platform books shipping as revenue at payment but defers commission until delivery (`OrderPaymentJournalHandler.php:67-104`). For COD both are booked at delivery (`CodDeliveryJournalHandler.php:64-87`). |

## A.5 Will it support growth?

- **Yes, for the realistic horizon (hundreds of sellers, tens of thousands of customers).** Transactions are short. Locks are taken per row and in a fixed order (`StockReservationService::mergedInLockOrder`). Foreign keys and status columns are indexed (`2026_11_09_044216_add_performance_indexes.php`).
- Known bottlenecks are concrete and cheap to fix (Part F, Medium): the hourly escrow job scans every delivered parcel ever, the webhook looks up an unindexed `tracking_number`, search runs `ILIKE '%term%'` across eight columns and relations, and cache, session and queue all sit in the same database.
- **No microservices are needed.** The one structural addition worth making is a `payments` table once a real gateway is chosen (Part G).

## A.6 Architecture diagram

```mermaid
flowchart LR
    subgraph Clients
        B[Buyer browser<br/>retail / wholesale]
        S[Seller]
        AD[Super admin]
        CR[Courier system]
    end

    subgraph Web["Laravel 13 monolith"]
        direction TB
        SF["Storefront (Livewire)<br/>Catalog · ProductDetail · Cart · Checkout<br/>OrderTracking · RFQs · WholesaleUpgrade"]
        SP["Seller panel (Filament)<br/>Products · SubOrders · Returns · Wallet · Books · RFQs"]
        AP["Admin panel (Filament)<br/>Orders · Payments · Refunds · Courier parcels<br/>Approvals · Plans · Accounting · Settings"]
        API["API v1<br/>auth · catalog · tracking · courier webhook (HMAC)"]

        subgraph Services
            CART[CartSessionService<br/>tiers · MOQ · flash price]
            CPN[CouponService]
            SPLIT[OrderSplitterService]
            STOCK[StockReservationService]
            SHIP[ShippingCalculatorService]
            MON[MonetizationEngineService<br/>commission rate · listing limits]
            PAY[PaymentVerificationService]
            CST[CourierStatusService<br/>state machine]
            SELF[SelfDeliveryService]
            DISP[OrderDisputeService<br/>cancel · returns]
            PRS[PartialReturnService]
            ESC[EscrowLedgerService<br/>hold · release · reverse · payout]
            JNL[Journal handlers →<br/>JournalPostingService]
            SBK[SellerBooksProjector]
            NOTIF[OrderNotificationService<br/>SMS] 
        end
    end

    subgraph Data["PostgreSQL"]
        ORD[(orders · sub_orders · order_items<br/>tracking_logs)]
        INV[(products · variations · prices)]
        WAL[(seller_wallets · wallet_transactions)]
        GL[(journal entries/lines<br/>immutable triggers)]
        RET[(return_requests · refunds)]
        Q[(jobs · cache · sessions)]
    end

    B --> SF --> CART --> SESSION[(session cart)]
    SF -->|placeOrder| SPLIT
    SPLIT --> STOCK --> INV
    SPLIT --> SHIP
    SPLIT --> MON
    SPLIT --> ORD
    SF -->|redeem| CPN
    AP -->|verify / reject MFS| PAY --> ESC
    S --> SP -->|hand over| CST
    SP -->|self-deliver| SELF --> CST
    CR -->|signed webhook| API --> CST
    AP -->|record courier update| CST
    CST -->|delivered| ESC
    CST -->|returned| DISP
    SF -->|cancel / return| DISP --> PRS --> ESC
    DISP --> STOCK
    ESC --> WAL
    ESC --> JNL --> GL
    PAY --> JNL
    CST --> JNL
    GL -.-> SBK
    CST -.after commit.-> NOTIF --> Q
    SCHED[[Scheduler<br/>escrow:release-delivered hourly<br/>payments:expire-unverified hourly<br/>monetization:* daily]] --> ESC
    SCHED --> PAY
```
