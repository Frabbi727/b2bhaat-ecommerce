# B. Order Lifecycle Documentation

Three status fields drive an order. They are lookup tables seeded by `SystemLookupSeeder`.

| Field | On | Values used by the code | Who changes it |
|---|---|---|---|
| `order_status_id` | `orders` | pending → confirmed → processing / completed / cancelled | Checkout sets `confirmed`; after that only `OrderStatusReconciler` (derived from parcels) |
| `payment_status_id` | `orders` | unpaid, awaiting_verification, paid, failed, expired, refunded | Checkout, `PaymentVerificationService`, `CourierStatusService` (COD at delivery), `OrderStatusReconciler` (refunded) |
| `fulfillment_status_id` | `sub_orders` (one per seller) | unfulfilled → processing → shipped → in_transit → out_for_delivery → delivered → returned; cancelled | `CourierStatusService` only, through `ALLOWED_TRANSITIONS` (`CourierStatusService.php:33-42`) |

Legend for each step: **H** = handler · **T** = tables · **S** = status changes · **E** = events/jobs · **₹** = money · **F** = on failure.

---

### 1. Customer browses products
- **H:** `ProductCatalog` (route `/`), `ProductDetail` (`/product/{slug}`), `SellerStore`, `HeaderSearch`, `FlashSaleIndex/Show`; API `CatalogController`.
- **T:** products (scope `sellable()`: active, approved, seller enabled), product_prices, product_variations, flash_sales, flash_sale_products, product_daily_views.
- **₹:** retail price shown to everyone. Wholesale tiers shown only when `canSeeWholesalePrices()` is true (admin-approved trade licence, owner decision D3). The API masks prices the same way on the server.
- **F:** n/a.

### 2. Adds products to cart
- **H:** `ProductDetail::addToCart` / wholesale matrix → `CartSessionService::addItem` / `addWholesaleLot`; quick view → `ProductCatalog::quickViewAddToCart` (`ProductCatalog.php:159`).
- **T:** none written. The cart is the session key `b2bhaat_cart_items` (`CartSessionService.php:19`).
- **Rules applied** (`CartSessionService::putItem`, `:107-206`): product must be `sellable()`; store not on vacation; a simple product is sold through its hidden default variation so its stock is reserved (`:124-129`); the option must belong to the product and be active (`:88-105`); a channel price must exist; the wholesale MOQ counts the whole lot across all variations (`:149-154`); tier price is resolved from the **cumulative** line quantity (`:156-164`); retail lines take the live flash-sale price (`:473-480`).
- **₹:** `unit_price` per line = tier price, or flash price (retail), or quoted RFQ price (`is_quoted`).
- **F:** exceptions are shown as a toast; nothing is stored.
- **Gap (Critical, WA-CHK-02):** `putItem` never checks `quantity >= 1`. `ProductDetail` clamps the quantity (`ProductDetail.php:212`), but the quick view passes the public Livewire `int $quickViewQuantity` straight through (`ProductCatalog.php:71, 163, 194`). A negative line lowers the subtotal.
- **Gap (Critical, WA-PRC-01):** the line key is `{product}_{variation}_{channel}` (`:146`), and `is_quoted` is inherited from an existing line with that key (`:147`). A normal wholesale add for a product that already has an accepted quote merges into the quoted line at the quoted price, and the MOQ is skipped.

### 3. Updates quantities
- **H:** `CartComponent` → `CartSessionService::updateQuantity` (`:221-268`).
- **Rules:** quantity ≤ 0 removes the line; a quoted line can't be resized; a wholesale change re-checks the lot MOQ and re-prices every line of the lot at the lot total (`repriceWholesaleGroup`, `:353-383`); a retail line re-prices at its own tier and the live flash price.

### 4. Applies coupon
- **H:** `CartComponent::applyCoupon` / `CheckoutComponent::applyCheckoutCoupon` (`:122-150`) → `CartSessionService::applyCoupon` → `CouponService::applyCoupon` → `Coupon::validateForSubtotal` + `calculateDiscount` (`Coupon.php:76-134`).
- **T:** coupons (read); session key `b2bhaat_applied_coupon`.
- **₹:** percentage (rounded to 2 dp, capped by `max_discount_amount`) or fixed, never above the subtotal. **One coupon per order, platform-wide, platform-funded** (booked to `promotional_discount_expense`). No seller coupons, campaign coupons, or stacking.
- **Re-validated** on every read against the current subtotal (`CartSessionService::getAppliedCoupon`, `:552-579`).
- **Gap:** no rate limit on wrong codes (WA-SEC-01).

### 5. Selects shipping address
- **H:** `CheckoutComponent::selectSavedAddress` (`:161-176`); district list `BangladeshDistricts::ALL`; `updatedCity` picks the zone for the district (`:206-215`).
- **T:** customer_addresses (read; written only if "save to address book").
- **Stored:** the address is copied as JSON into `orders.shipping_address` (`CheckoutComponent.php:378-386`). This is a snapshot, so later address edits don't change past orders.

### 6. Shipping fee calculation
- **H:** `ShippingCalculatorService::calculateShipping` (`:58-131`).
- **₹ rule:** **one fee per seller (per parcel)**, not per item, weight or quantity. Fee = 0 if that seller's subtotal ≥ their free-shipping threshold (seller override, else platform default ৳10,000). Otherwise the fee is the seller's own zone rate (only `inside_dhaka` and `outside_dhaka` can be overridden), else the admin zone default (`getDeliveryFee`). Zones: inside_dhaka, sub_dhaka, outside_dhaka.
- **Not implemented:** weight, volume or quantity pricing; remote-area surcharges; courier-quoted rates; shipping discounts.

### 7. Checkout validation
- **H:** `CheckoutComponent::placeOrder` (`:217-348`).
- **Checks, in order:** form fields and BD phone regex; district → zone allowed; payment method available (`PaymentMethod::availableToBuyers`: mock gateway hidden outside local/testing, bKash/Nagad hidden until the admin sets a receiving number); for MFS a TrxID that hasn't been used (`Order::trxIdAlreadyUsed`, plus the DB unique index `orders(mfs_gateway, mfs_transaction_id)`); `refreshPrices()` (refuses if any price changed); guest checkout allowed; items still sellable; wholesale MOQ; minimum basket per channel; COD maximum (৳50,000 default); for a guest, a phone OTP that signs them in or creates an account (`ResolveCheckoutCustomer`).
- **Missing checks:** wholesale eligibility is not re-checked (WA-PRC-02); there is no idempotency token or per-user lock against a double submit (WA-CHK-03).

### 8. Order creation
- **H:** `OrderSplitterService::createAndSplitOrder` (`:80-248`) inside the checkout transaction.
- **T:** orders, sub_orders, order_items; product_variations (stock); flash_sale_products (claims).
- **Sequence:** re-check sellable → claim flash units under lock (`FlashSaleAllocationService::claim`) → refuse vacationing sellers → re-check options → **deduct stock under `SELECT … FOR UPDATE`** (`StockReservationService::reserveStock`) → create `orders` (status pending/unpaid, `total_amount = items + shipping − discount`) → group lines by `product.seller_id` → one `sub_orders` row per seller (`{order_number}-A`, `-B`, …) with `subtotal`, `commission_amount`, `shipping_amount`.
- **F:** any exception rolls back everything, including stock and flash claims.

### 9. Order item creation
- `order_items` per cart line: `unit_price` (from the cart), `quantity`, `total_price` (poisha-exact), `commission_rate` (the rate at order time, `:241`), `unit_cost` (the seller's cost snapshot, `:236`), `flash_sale_product_id`, `original_unit_price`, `sales_channel_id`.
- These snapshots mean later price, rate or cost changes never alter a past order. **Good practice.**

### 10. Payment initiation
| Method | What happens at checkout (`CheckoutComponent.php:431-457`) |
|---|---|
| COD | order → `confirmed`; payment stays `unpaid`. No escrow, no journal yet. |
| bKash / Nagad (manual) | Buyer has already sent money to the admin's number and typed the TrxID. Order → `confirmed`, payment → `awaiting_verification`. Seller is **not** notified yet. |
| Mock gateway (local/testing only) | payment → `paid`; escrow held per parcel; `ORDER_PREPAID_RECEIVED` journal posted. |
| SSLCommerz | Present in the table but excluded (`PaymentMethod::NOT_INTEGRATED`). **No gateway is integrated.** |

Then the coupon is redeemed under a row lock (`CouponService::redeem`, `:75-89`), which writes `coupon_usages` and increments `used_count`. After commit: SMS to the buyer, SMS to sellers (not for MFS), `OrderPlacedEvent` → queued emails, cart cleared, redirect to tracking.

### 11. Payment confirmation
- **MFS:** admin `OrdersTable` → `verifyPayment` → `PaymentVerificationService::markVerified` (`:158-211`): lock the order, set payment → `paid`, post `ORDER_PREPAID_RECEIVED`, `holdInEscrow` for each live parcel (a parcel the buyer already cancelled gets a Refund row instead), then notify sellers by SMS and email. `rejectPayment` → payment `failed`, order `cancelled`, unshipped parcels cancelled, stock and flash units restored, TrxID freed. `payments:expire-unverified` (hourly) reminds the admin at 12 h and cancels at 72 h as `expired`.
- **COD:** payment becomes `paid` when the parcel is delivered (`CourierStatusService.php:236-239`). "Paid" here means the courier has the cash; the platform's cash arrives later through courier settlement (step 19).
- **Duplicate confirmation:** guarded by the `awaiting_verification` check under a row lock, plus the journal idempotency key `order_prepaid_received_{id}`.

### 12. Seller receives the order
- Sub-order appears in seller `SubOrderResource`, scoped to `seller_id = auth()->id()` (`SubOrderResource.php:60-64`). SMS through `OrderNotificationService::notifySellersOfNewOrder`; email through `SendSellerNewConsignmentEmailListener`. MFS orders reach the seller only after verification.

### 13. Seller accepts or rejects the order — **not implemented**
- There is no accept, decline or reject action. The available actions are Dispatch Courier, Book Pickup (local/testing only), Deliver Myself, print label/challan, and resend or verify the handover code (`SubOrdersTable.php:143-400`). A seller who can't fulfil a parcel has no way to cancel it, and neither does an admin (WA-ORD-01).

### 14. Seller processes the order
- `processing` is reached only through "Book Courier Pickup", which is refused outside local/testing (`CourierBookingService.php:30-32`). **In production a parcel goes straight from `unfulfilled` to `shipped`.** There is no picking or packing state.

### 15. Order packaging
- Not modelled: no package, weight or dimension records. Shipping label and delivery challan are printable (`ShippingLabelController`; seller or super_admin only, `:35, :76`) and show the COD amount to collect (`SubOrder::codCollectAmount`).

### 16. Shipment assignment
- **Courier:** "Dispatch Courier" → `CourierStatusService::handOver(…, 'shipped', courier_name, tracking_number)` (`:128-159`). This is refused unless `isClearedForDispatch()` is true (COD, or the order is paid). The seller types the tracking number by hand. No courier API.
- **Self-delivery:** "Deliver Myself" → `SelfDeliveryService::dispatchSelfDelivery`: status `in_transit`, `is_self_delivered = true`, a random 6-digit handover code sent by SMS to the buyer, tracking `FD-XXXXXXXX`.
- **One parcel = one shipment.** No split shipments (WA-ORD-04).

### 17. Delivery tracking
- Buyer: `/track/{token}` (token expires), or order number + exact phone (rate-limited, `OrderTracking.php:126-169`), or signed in. The timeline comes from `order_tracking_logs`.
- Status updates come from three places: the **signed courier webhook** (`CourierWebhookController`; HMAC over timestamp + body, 5-minute window, replay cache, `VerifyCourierSignature.php`), the **admin's "Record update"** after checking the courier's panel (`CourierParcelResource.php:82-119`), and the **buyer's handover code** for self-delivery.
- Each change fires an after-commit SMS and email (`SubOrder.php:41-61`).

### 18. Successful delivery
- `CourierStatusService::handleDeliveredSettlement` (`:212-244`) in the same transaction:
  - **Courier, prepaid:** escrow already held → post `COMMISSION_EARNED` (moves commission from deferred to revenue).
  - **Courier, COD:** `holdInEscrow` (seller net), post `COD_DELIVERED` (Dr courier receivable / Dr coupon expense; Cr seller escrow / Cr commission revenue / Cr shipping revenue), set payment → `paid`.
  - **Self-delivered COD:** `settleSelfCollectedCod`: the seller kept the cash, so the platform debits the seller's available balance by (cash collected − seller's share), which equals commission − coupon share. Post `COD_SELF_DELIVERED`.
  - Then `OrderStatusReconciler` sets the order to `completed` once every parcel is finished.
- Delivery time is always server time, so it can't be backdated past the escrow window (`CourierWebhookController.php:61-63`).

### 19. Payment settlement
- **Seller side:** `escrow:release-delivered` (hourly) releases a parcel's hold 48 h after delivery, unless a return is pending (`ReleaseDeliveredEscrowCommand.php:58-94` → `EscrowLedgerService::releaseFromEscrow`, journal `ESCROW_RELEASED`). The seller then requests a payout (`requestPayout`: minimum ৳500, blocked while a bill is overdue) and the admin disburses it with a unique TrxID (`disbursePayout`, `Cache::lock` + journal check) or rejects it (balance credited back).
- **Platform side:** the admin records courier COD remittances parcel by parcel (`SettlementService::settleCourierRemittance`: clears `courier_cod_receivable`, books `courier_delivery_expense`) and gateway transfers (`settleGatewayTransfer`, `gateway_fee_expense`).

### 20. Commission calculation
- Rate per line at order time: `MonetizationEngineService::resolveCommissionRate` (`:50-59`). The order of precedence is the subscription's custom retail/wholesale rate, then the plan terms captured at purchase, then the seller profile rate, then the platform default (10%). The rate is 0 when monetization is switched off.
- `sub_orders.commission_amount = round(Σ line_total_poisha × rate / 100)` (`OrderSplitterService.php:213, 224`). **Base = gross goods value before the coupon** (coupons are platform-funded) and excluding shipping.
- Booked as **deferred** at prepaid payment and as **revenue** at delivery (owner decision "commission booked on delivery").

### 21. Seller payable calculation
- `SubOrder::sellerPayableAmount()` = `subtotal − commission_amount` (+ `shipping_amount` when self-delivered) (`SubOrder.php:137-140`). This is the amount held in escrow and later released. Payouts are drawn from the wallet's `available_balance`, not per order.

### 22. Refund, cancellation, return
| Trigger | Handler | Stock | Seller money | Buyer money | Order status |
|---|---|---|---|---|---|
| Buyer cancels a parcel (≤ 24 h, before dispatch) | `OrderDisputeService::cancelSubOrder` | restored | escrow hold refunded (if any) | Refund row = `paidAmount()` if paid | reconciled |
| Buyer cancels the whole order | `cancelFullOrder` | restored for unshipped parcels | as above | as above | reconciled |
| Seller or admin cancels | **not implemented** (WA-ORD-01) | — | — | — | — |
| MFS rejected / expired | `PaymentVerificationService` | restored | nothing was held | nothing paid | cancelled |
| Courier RTO (returned) | `CourierStatusService::handleReturnedConsignment` | restored | hold refunded, or released credit reversed (wallet may go negative) | Refund row if paid (COD: nothing was paid) | reconciled |
| Whole-parcel return approved by seller | `OrderDisputeService::resolveReturnRequest` | restored | `reverseReturnedSubOrder` | Refund row incl. delivery fee | reconciled |
| Partial return approved | `PartialReturnService::settle` | returned units only | item price − its commission share | item price − coupon share (delivery fee only on the final return) | parcel `returned` when nothing is left |
| Replacement approved | `resolveReturnRequest` | **not deducted** (WA-ORD-03) | released on schedule | — | unchanged |
| Seller rejects a return | `resolveReturnRequest` | — | released on schedule | — | **final; no admin appeal** (WA-ORD-02) |
| Refund paid out | admin `RefundResource::markPaid` (method + reference) → `CUSTOMER_REFUND_DISBURSED` journal | — | — | manual transfer, recorded | — |

---

## Lifecycle diagram

```mermaid
stateDiagram-v2
    direction LR
    [*] --> Cart: add to cart (session)
    Cart --> Checkout: validate · refreshPrices · MOQ · COD limit · OTP (guest)
    Checkout --> OrderCreated: OrderSplitterService<br/>stock deducted FOR UPDATE<br/>1 order → N sub_orders

    state OrderCreated {
        direction LR
        [*] --> COD: payment=unpaid
        [*] --> MFS: payment=awaiting_verification
        MFS --> PaidMFS: admin verifies → paid<br/>journal ORDER_PREPAID_RECEIVED<br/>escrow hold per parcel
        MFS --> Rejected: admin rejects / 72h expiry<br/>stock restored · order cancelled
    }

    state "Per sub-order (seller parcel)" as Parcel {
        direction LR
        unfulfilled --> shipped: Dispatch Courier (tracking # typed)
        unfulfilled --> in_transit: Deliver Myself (handover code SMS)
        unfulfilled --> cancelled: buyer ≤24h · MFS reject/expiry
        processing --> shipped
        shipped --> in_transit: webhook / admin
        in_transit --> out_for_delivery
        out_for_delivery --> delivered: courier webhook · admin record · buyer code
        shipped --> returned: RTO
        in_transit --> returned
        out_for_delivery --> returned
        delivered --> returned: return approved / courier
    }

    COD --> Parcel
    PaidMFS --> Parcel

    delivered --> EscrowHeld: COD: hold + COD_DELIVERED, payment=paid<br/>Prepaid: COMMISSION_EARNED<br/>Self COD: seller charged commission − coupon
    EscrowHeld --> Released: +48h, no pending return<br/>ESCROW_RELEASED → available_balance
    EscrowHeld --> ReturnFlow: buyer return request (≤48h)
    ReturnFlow --> Refunded: seller approves → Refund row (pending) → admin marks paid
    ReturnFlow --> Released: seller rejects (final)
    Released --> Payout: seller requests ≥ ৳500 → admin disburses (TrxID)
    returned --> Refunded
    cancelled --> Refunded: only if already paid
    Payout --> [*]
    Refunded --> [*]
```

```mermaid
sequenceDiagram
    autonumber
    participant B as Buyer
    participant CO as CheckoutComponent
    participant SP as OrderSplitterService
    participant DB as PostgreSQL
    participant AD as Admin
    participant SE as Seller
    participant CR as Courier / Admin record
    participant CS as CourierStatusService
    participant ES as EscrowLedgerService
    participant GL as Journals

    B->>CO: Place order
    CO->>CO: validate, refreshPrices, MOQ, COD cap
    CO->>DB: BEGIN
    CO->>SP: createAndSplitOrder
    SP->>DB: lock variations, decrement stock
    SP->>DB: insert order, sub_orders, order_items
    CO->>DB: status confirmed (+ awaiting_verification for MFS)
    CO->>DB: coupon lock + usage
    CO->>DB: COMMIT
    CO-->>B: SMS + email, tracking page
    alt bKash/Nagad
        AD->>ES: markVerified → holdInEscrow per parcel
        ES->>GL: ORDER_PREPAID_RECEIVED
    end
    CO-->>SE: SMS + email (MFS: after verify)
    SE->>CS: handOver(shipped, tracking#)
    CR->>CS: updateStatus(delivered) [signed webhook or admin record]
    CS->>ES: hold (COD) / settle self-collected
    CS->>GL: COD_DELIVERED or COMMISSION_EARNED
    Note over ES: 48 h hold, returns allowed
    ES->>ES: escrow:release-delivered → available_balance
    ES->>GL: ESCROW_RELEASED
    SE->>ES: requestPayout
    AD->>ES: disbursePayout(TrxID)
    ES->>GL: PAYOUT_DISBURSED
```
