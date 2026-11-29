# Mix & Match Offers Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Sellers publish tiered % offers over a group of their products; a buyer's combined units from that seller unlock the tier for every eligible unit, priced on the server through cart, checkout, orders and returns.

**Architecture:** A `MixMatchPricing` service (shaped like `FlashSalePricing`) decides which offer prices a product and at what %. `CartSessionService` gains one finalising pass that re-prices every non-quoted line (own-lot bracket → flash sale → offer) after every cart change. Order lines snapshot the offer; returns re-tier kept units through a `MixMatchReturnAdjuster` used by `PartialReturnService`. Money code (escrow, journals, commission) is untouched: it already consumes `unit_price × qty`.

**Tech Stack:** Laravel 12 / PHP 8.5 strict types, Filament 5 (seller + admin panels), Livewire storefront + Tailwind, PHPUnit feature tests, PostgreSQL (SQLite in tests).

**Spec:** `docs/superpowers/specs/2026-11-29-mix-match-offers-design.md` (read it; rule ids R1–R4, P1–P13 are referenced below).

## Global Constraints

- `declare(strict_types=1);` in every new PHP file; explicit param/return types; PHPDoc array shapes; curly braces always.
- Money: unit prices rounded to 2 decimals (`round(x, 2)`), line total = unit × integer qty. Quantities are integers.
- Offer % per tier: `> 0` and `<= 90`. Tiers strictly increasing in both `min_quantity` and `discount_percent`.
- "Live" = approved ∧ `is_active` ∧ `suspended_at` null ∧ not soft-deleted ∧ `starts_at <= now()` ∧ (`ends_at` null ∨ `now() < ends_at`).
- Offers cover both channels; groups key = (seller_id, sales_channel_slug, offer_id). Quoted (RFQ) lines never count and never get an offer.
- Never combine quantities across sellers. Eligibility always filtered by `products.seller_id = offer.seller_id`.
- Overlap winner: earliest `reviewed_at` among live offers containing the product (tie → lower id).
- Buyer-facing copy (exact): badge `Mix & Match · up to {max}% off`; cart `Add {n} more to get {pct}% off`; reached top tier `Top discount unlocked: {pct}% off`; product page line `Mix any eligible products from this store to reach a tier.`; wholesale MOQ hint `Min. {moq} — or mix with eligible products`; return preview `Bulk discount adjusted: −৳{amount}` and when refund is 0 `Refund ৳0 — your bulk discount changed`.
- Audit: new models use `App\Models\Traits\Auditable` with `protected string $auditModule = 'promotions';`.
- After PHP edits: `vendor/bin/pint --dirty --format agent`. Tests: `php artisan test --compact <file>`.
- Follow sibling conventions: test setup like `tests/Feature/CartTierPricingRecalculationTest.php` (seed `SystemLookupSeeder`, `SellerProfile::create`, `$this->approveProducts()`).

## Review Focus

1. A cart session written before this release (lines without `mix_match_offer_id` / `mix_match_percent` keys) must load, re-price and check out without errors. → Task 4 test `test_legacy_session_lines_reprice_without_offer_keys`.
2. An offer ending between the buyer's last cart view and checkout must stop checkout with old → new, never charge silently. → Task 5 test `test_offer_expiring_before_checkout_shows_price_change_stop`.
3. The same product in the cart as both a retail and a wholesale line must form two separate groups (P1). → Task 4 test `test_retail_and_wholesale_lines_of_same_offer_are_counted_separately`.
4. Returning everything after an earlier adjusted return must refund exactly what the buyer paid in total (no double give-back). → Task 6 test `test_returning_rest_after_adjusted_return_refunds_total_paid`.
5. A product moved out of the offer's category after the order must not change refund maths (returns use the order snapshot, not the live offer). → Task 6 test `test_return_uses_order_snapshot_after_offer_changes`.

---

### Task 1: Schema, models, enum, factory

**Files:**
- Create: `database/migrations/2026_11_29_100000_create_mix_match_offers_tables.php`
- Create: `app/Enums/MixMatchApprovalStatus.php`
- Create: `app/Models/MixMatchOffer.php`, `app/Models/MixMatchOfferTier.php`, `app/Models/MixMatchOfferProduct.php`
- Create: `database/factories/MixMatchOfferFactory.php`
- Modify: `app/Models/OrderItem.php` (fillable/casts + `mixMatchOffer()` relation), `app/Models/ReturnRequestItem.php` (fillable/cast `offer_adjustment`)
- Test: `tests/Feature/MixMatchOfferModelTest.php`

**Interfaces:**
- Produces:
  - Tables per spec §5.1. Plus `order_items.mix_match_offer_id` (nullable FK `mix_match_offers`, nullOnDelete), `order_items.mix_match_percent` (decimal 5,2 nullable), `return_request_items.offer_adjustment` (decimal 12,2, default 0, may be negative).
  - `enum MixMatchApprovalStatus: string { case Pending = 'pending'; case Approved = 'approved'; case Rejected = 'rejected'; }` with `label(): string`.
  - `MixMatchOffer` consts `SCOPE_CATEGORY = 'category'`, `SCOPE_PRODUCTS = 'products'`; uses `SoftDeletes`, `Auditable`, `HasFactory`. Approval/review/suspension columns NOT fillable (service writes them via `forceFill`).
  - `MixMatchOffer::tiers(): HasMany` (ordered by `min_quantity`), `productRules(): HasMany`, `seller(): BelongsTo`, `category(): BelongsTo`.
  - `MixMatchOffer::scopeLive(Builder $query): Builder`, `isLive(): bool`.
  - `MixMatchOffer::eligibleProductQuery(): Builder<Product>` — seller's products; category scope: `category_id = offer.category_id` minus `exclude` rules; products scope: `include` rules only. Always `where('seller_id', $this->seller_id)`. Does NOT apply `sellable()` (callers do).
  - `MixMatchOffer::maxPercent(): float`.
  - Factory states: `approved()` (sets approval_status approved, reviewed_at now, starts_at yesterday), `withTiers(array $tiers)` where `$tiers = [[min, pct], ...]`.

- [ ] **Step 1: Write failing tests** in `MixMatchOfferModelTest`:
  - `test_live_scope_requires_approved_active_unsuspended_and_in_dates` — five offers (pending; approved+inactive; approved+suspended; approved future start; approved+ended) none live; one approved in-dates is live.
  - `test_category_scope_eligible_products_exclude_rules_and_other_sellers` — category with 3 own products (1 excluded) + 1 other seller's product → eligible ids = the 2.
  - `test_products_scope_ignores_products_of_another_seller` — include rule pointing at another seller's product → not eligible.
  - `test_order_item_stores_offer_snapshot_columns` — create OrderItem with `mix_match_offer_id`, `mix_match_percent = 10` → reads back `'10.00'`.
- [ ] **Step 2:** `php artisan test --compact tests/Feature/MixMatchOfferModelTest.php` → FAIL (class not found).
- [ ] **Step 3:** Create migration (`php artisan make:migration ... --no-interaction`), enum, models, factory as above.
- [ ] **Step 4:** Run the test file → PASS. Run `php artisan test --compact tests/Feature/DatabaseCheckConstraintsTest.php tests/Feature/AuditCoverageTest.php` → PASS (AuditCoverageTest may list auditable models; add the three if it enumerates them).
- [ ] **Step 5:** pint; commit `feat(promotions): mix & match offer tables and models`.

### Task 2: `MixMatchPricing` service

**Files:**
- Create: `app/Services/Promotions/MixMatchPricing.php`
- Modify: `app/Providers/AppServiceProvider.php` (register `scoped(MixMatchPricing::class)` next to `FlashSalePricing`)
- Test: `tests/Feature/MixMatchPricingTest.php`

**Interfaces:**
- Consumes: Task 1 models.
- Produces (all public):
  - `offerFor(Product $product): ?MixMatchOffer` — live offer containing the product; overlap winner per Global Constraints; memoised per request.
  - `primeFor(iterable<Product> $products): void` — loads offers for many products in ≤3 queries.
  - `tierFor(MixMatchOffer $offer, int $combinedQuantity): ?MixMatchOfferTier` — highest tier with `min_quantity <= qty`, else null.
  - `nextTierFor(MixMatchOffer $offer, int $combinedQuantity): ?MixMatchOfferTier`.
  - `discountedPrice(float $basePrice, float $percent): float` — `round($basePrice * (1 - $percent / 100), 2)`.
  - `badgeFor(Product $product): ?string` — `"Mix & Match · up to {max}% off"` (max formatted without trailing `.00`, e.g. `10`, `12.5`).
  - `flush(): void`.

- [ ] **Step 1: Write failing tests:**
  - `test_tier_for_picks_highest_reached_tier` — tiers 10→5, 20→10, 50→15, 100→20: qty 9→null, 10→5, 35→10, 100→20.
  - `test_next_tier_for` — qty 16 → tier 20/10; qty 120 → null.
  - `test_discounted_price_rounds_to_paisa` — (100,10)→90.0; (120,10)→108.0; (33.33,15)→28.33.
  - `test_offer_for_returns_null_for_non_live_or_other_seller_offer`.
  - `test_overlapping_live_offers_earliest_approved_wins`.
  - `test_prime_for_avoids_per_product_queries` — prime 10 products, then `DB::enableQueryLog()`, call `offerFor` on each → 0 queries.
  - `test_badge_text` → `'Mix & Match · up to 10% off'`.
- [ ] **Step 2:** run → FAIL.
- [ ] **Step 3:** implement.
- [ ] **Step 4:** run → PASS.
- [ ] **Step 5:** pint; commit `feat(promotions): mix & match pricing service`.

### Task 3: Offer lifecycle service (save, validate, approve, reject, suspend)

**Files:**
- Create: `app/Services/Promotions/MixMatchOfferService.php`
- Create: `app/Exceptions/MixMatchOfferException.php` (extends `DomainException`)
- Create: `app/Notifications/Catalog/MixMatchOfferSubmitted.php` (to admins; mirror `ProductChangeSubmitted`), `app/Notifications/Catalog/MixMatchOfferDecided.php` (to seller; mirror `ProductChangeDecided`; covers approved / rejected / suspended)
- Test: `tests/Feature/MixMatchOfferLifecycleTest.php`

**Interfaces:**
- Produces:
  - `save(User $seller, array $data, ?MixMatchOffer $offer = null): MixMatchOffer` — `$data` shape `array{name: string, description: ?string, scope: string, category_id: ?int, product_ids: list<int>, tiers: list<array{min_quantity: int, discount_percent: float}>, starts_at: string, ends_at: ?string, is_active: bool}`; `product_ids` = exclusions for category scope, inclusions for products scope. In a DB transaction. Throws `MixMatchOfferException` with a plain message on any rule failure. Creating → Pending and notifies admins. Editing an offer not owned by `$seller` throws. Editing any of scope/category/products/tiers/starts_at/ends_at → back to Pending (clears reviewed_at) and notifies admins; name/description/is_active only → status unchanged (P6).
  - `approve(MixMatchOffer $offer, User $admin): void` — re-runs overlap check (P11) and throws on overlap; sets Approved, reviewed_by/at; notifies seller.
  - `reject(MixMatchOffer $offer, User $admin, string $reason): void`.
  - `suspend(MixMatchOffer $offer, User $admin, string $reason): void` / `unsuspend(MixMatchOffer $offer, User $admin): void`.
  - `validationErrors(array $data, User $seller, ?MixMatchOffer $offer): list<string>` (public for the form preview).
- Validation (spec §6): ≥1 tier; ints ≥1; strictly increasing min qty and %; no duplicate min; % in (0, 90]; `ends_at > starts_at`; category required for category scope; ≥1 eligible sellable product; all `product_ids` belong to seller; no overlap with another approved (not soft-deleted) offer of the same seller whose date range intersects and whose eligible product set intersects.

- [ ] **Step 1: Write failing tests:**
  - `test_rejects_bad_tiers` — data provider: duplicate min; decreasing %; 0%; 95%; min 0 → each throws with message.
  - `test_rejects_products_of_another_seller`.
  - `test_new_offer_is_pending_and_admins_notified` (`Notification::fake()`).
  - `test_editing_tiers_sends_offer_back_to_pending` / `test_editing_name_keeps_approval`.
  - `test_approve_refuses_overlap_with_live_offer`.
  - `test_seller_cannot_edit_another_sellers_offer`.
  - `test_suspend_stops_offer_being_live_and_notifies_seller`.
- [ ] **Step 2:** run → FAIL. **Step 3:** implement. **Step 4:** run → PASS.
- [ ] **Step 5:** pint; commit `feat(promotions): mix & match offer approval lifecycle`.

### Task 4: Cart pricing pass, group summary, MOQ via group

**Files:**
- Modify: `app/Services/Cart/CartSessionService.php`
- Test: `tests/Feature/MixMatchCartPricingTest.php`; regression: `CartTierPricingRecalculationTest`, `WholesaleLotMoqTest`, `WholesaleTierPricingTest`, `FlashSalePricingTest`, `FlashSaleCheckoutIntegrityTest`, `CartCouponCheckoutAndPromotionsTest`

**Interfaces:**
- Consumes: `MixMatchPricing` (Task 2).
- Produces:
  - New cart line keys (optional, default null): `mix_match_offer_id: ?int`, `mix_match_percent: ?float`.
  - `private function repriceAllLines(): void` — for every non-quoted line: pre-offer price exactly as today (retail: `linePricing()` at line qty incl. flash; wholesale: own-lot bracket via the logic in `repriceWholesaleGroup`, `lot_quantity` kept), then group by (seller_id, sales_channel_slug, offer id from `offerFor`) over lines whose product is sellable, sum qty, `tierFor`. Per grouped line: if no tier → pre-offer price, `mix_match_offer_id` = offer id, percent null. Else `offerPrice = discountedPrice(bracketPrice, pct)`; if the line's flash price exists and `<= offerPrice` → keep flash pricing, percent null (P2, line still counted); otherwise `unit_price = offerPrice`, `original_unit_price = bracketPrice`, `flash_sale_product_id = null`, `mix_match_percent = pct`. Lines in no offer get both keys null.
  - Called at the end of `putItem`, `removeItem`, `updateQuantity`, and inside `refreshPricesWithChanges()` (replacing its current re-pricing loops; the change-detection comparison stays).
  - `public function offerGroups(): list<array{offer_id: int, name: string, seller_name: string, channel: string, quantity: int, percent: float, next_min_quantity: ?int, next_percent: ?float, units_to_next: ?int, saving: float}>` — `saving = Σ (original_unit_price − unit_price) × qty` over lines with percent.
  - `public function cartSaving(): float` (sum of group savings).
  - MOQ (R3/P13): add-time checks in `putItem` (`$enforceLotMoq` branch), `addWholesaleLot`, and `updateQuantity` are skipped when `offerFor($product)` is non-null. `wholesaleMoqViolations()` reports a product only when own lot `< moq` AND its group quantity (same seller, wholesale, same offer) `< moq`.

- [ ] **Step 1: Write failing tests** (spec example: offer Nails tiers 11→10, 21→15, 51→20, 101→25 for §2 example; use the 10/20/50/100 ladder elsewhere):
  - `test_spec_example_four_products_twenty_units_get_ten_percent` — Concrete 100×5, Iron 120×5, Roofing 80×4, Wire 150×6 with tiers 11→10 → unit prices 90/108/72/135; `offerGroups()[0]` quantity 20, percent 10, next 21/15, units_to_next 1.
  - `test_dropping_below_tier_reprices_all_lines` — remove one line → percent falls.
  - `test_two_sellers_never_combine`.
  - `test_non_eligible_line_not_discounted_or_counted`.
  - `test_retail_and_wholesale_lines_of_same_offer_are_counted_separately` (Review Focus 3).
  - `test_wholesale_base_is_own_lot_bracket` — brackets 50–99 ৳110 / 100–249 ৳95, 5 units of it in 120-unit group, offer 100→20 → unit 88.00.
  - `test_wholesale_add_below_own_moq_allowed_when_in_offer_and_group_meets_moq_at_checkout` — `wholesaleMoqViolations()` empty when group ≥ moq, non-empty when group < moq.
  - `test_flash_price_lower_wins_and_line_still_counts`.
  - `test_quoted_line_neither_counts_nor_discounts`.
  - `test_suspended_seller_lines_do_not_count`.
  - `test_legacy_session_lines_reprice_without_offer_keys` (Review Focus 1) — `Session::put` a line array lacking the new keys, call `refreshPrices()` → no exception, keys present.
- [ ] **Step 2:** run → FAIL.
- [ ] **Step 3:** implement.
- [ ] **Step 4:** run new test file + every regression file listed → PASS. Fix regressions without changing their assertions.
- [ ] **Step 5:** pint; commit `feat(cart): price mix & match offer groups on every cart change`.

### Task 5: Checkout and order snapshot

**Files:**
- Modify: `app/Livewire/Storefront/CheckoutComponent.php:~430-440` (pass `mix_match_offer_id`, `mix_match_percent` into item data), `app/Services/Orders/OrderSplitterService.php` (PHPDoc shape line ~47 and item create ~271)
- Test: `tests/Feature/MixMatchCheckoutTest.php`

**Interfaces:**
- Consumes: cart line keys (Task 4), `OrderItem` columns (Task 1).

- [ ] **Step 1: Write failing tests:**
  - `test_order_items_snapshot_offer_and_original_price` — order from spec example → each item has `mix_match_offer_id`, `mix_match_percent = 10.00`, `original_unit_price` = regular price, `unit_price` discounted; sub-order subtotal = `2088.00` (5×90 + 5×108 + 4×72 + 6×135).
  - `test_commission_is_on_discounted_amount` — commission_amount = 2088 × plan rate.
  - `test_offer_expiring_before_checkout_shows_price_change_stop` (Review Focus 2) — build cart, `travelTo` past `ends_at`, submit checkout → no order created, component shows old → new for each line.
  - `test_suspended_offer_reprices_at_checkout` — same with `suspend()`.
- [ ] **Step 2:** run → FAIL. **Step 3:** implement. **Step 4:** run + `OrderSplitterTest`, `CheckoutAtomicityTest`, `PlainLanguageCheckoutTest`, `CheckoutQueryCountTest` → PASS (raise the query-count ceiling only if the new pass is the cause, by at most the number of queries `primeFor` adds, and say so in the commit message).
- [ ] **Step 5:** pint; commit `feat(checkout): snapshot mix & match offer on order lines`.

### Task 6: Returns re-tier kept units (R4, §7 option A)

**Files:**
- Create: `app/Services/Orders/MixMatchReturnAdjuster.php`
- Modify: `app/Services/Orders/PartialReturnService.php` (`priceLines`), `app/Livewire/Storefront/OrderTracking.php` + `resources/views/livewire/storefront/order-tracking.blade.php` (return form preview)
- Test: `tests/Feature/MixMatchReturnTest.php`; regression `PartialReturnRefundTest`, `ReturnEscalationTest`, `EscrowIntegrityTest`

**Interfaces:**
- Consumes: order item snapshot (Task 5), `MixMatchPricing::tierFor`, `MixMatchOffer` tiers (loaded `withTrashed()` — snapshot offer id may be soft-deleted).
- Produces:
  - `adjustments(SubOrder $subOrder, array $returningQuantities, ?int $exceptRequestId = null): array<int, float>` — order_item_id ⇒ adjustment for this request's returned lines (positive = deducted from refund). Pure (no writes).
  - (Refinement of spec §7: the adjustment is stored per line on `return_request_items.offer_adjustment` instead of on the return request, because `priceLines` already stores money per line; the request total is their sum.)
  - `PartialReturnService::previewOfferAdjustment(SubOrder $subOrder, array $quantities): float` — sum of `adjustments`, for the buyer's form.
- Algorithm (per offer group = order items of the sub-order sharing `mix_match_offer_id`; skipped entirely when the request completes the parcel — the existing "last return takes whatever is left" step already gives earlier deductions back):

```
p0      = the group's mix_match_percent (same for all discounted lines)
K       = Σ remaining qty of all group lines after this request
pNew    = min(p0, tierFor(offer, K)?.discount_percent ?? 0)
required= Σ over discounted lines (percent not null): keptQty_i × round(original_i × (p0 − pNew)/100, 2)
prev    = Σ offer_adjustment of earlier approved return lines of this group
adj     = required − prev            (may be negative: gives back earlier deductions)
cap     = Σ this request's group-line (goods − coupon share)
adj     = min(adj, cap)              (refund floored at 0 — option A)
distribute adj over this request's group lines in proportion to goods; last line takes rounding remainder
```
  - In `priceLines`, per line: `goods -= offer_adjustment` before commission/seller/refund maths; store `offer_adjustment` on the `ReturnRequestItem`. Commission uses the line's `commission_rate` on the reduced goods as today.
  - Buyer form: under the quantity inputs, when preview > 0 show `Bulk discount adjusted: −৳{amount}`; when the estimated refund ≤ 0 show `Refund ৳0 — your bulk discount changed`.

- [ ] **Step 1: Write failing tests** (20 units ৳100, tiers 10→5, 20→10, paid 1800):
  - `test_partial_return_deducts_lost_discount` — return 5 → refund 375.00, `offer_adjustment` sum 75.00; seller reversal = goods 375 less commission.
  - `test_second_return_uses_cumulative_adjustment` — then return 6 → refund 525.00 (total 900.00).
  - `test_returning_rest_after_adjusted_return_refunds_total_paid` (Review Focus 4) — return 5 then remaining 15 → total refunds 1800.00.
  - `test_refund_floored_at_zero_when_lost_discount_exceeds_refund` — 50 units ৳100, tiers 50→10, 10→5; return 1 → refund 0.00, adjustment 90.00.
  - `test_flash_priced_line_counts_but_is_never_adjusted`.
  - `test_return_uses_order_snapshot_after_offer_changes` (Review Focus 5) — after order, edit/suspend/soft-delete the offer and move a product out of the category → same refund as first test.
  - `test_order_tracking_return_form_shows_adjustment_preview` (Livewire).
- [ ] **Step 2:** run → FAIL. **Step 3:** implement. **Step 4:** run + regressions → PASS.
- [ ] **Step 5:** pint; commit `feat(returns): re-tier mix & match units the buyer keeps`.

### Task 7: Seller panel

**Files:**
- Create: `app/Filament/Seller/Resources/MixMatchOffers/MixMatchOfferResource.php` + `Pages/ListMixMatchOffers.php`, `Pages/CreateMixMatchOffer.php`, `Pages/EditMixMatchOffer.php`, `Pages/ViewMixMatchOffer.php`
- Create: `app/Services/Promotions/MixMatchPerformance.php`
- Test: `tests/Feature/SellerMixMatchOffersTest.php`

**Interfaces:**
- Consumes: `MixMatchOfferService::save/validationErrors`, `MixMatchPricing::discountedPrice`.
- Produces: `MixMatchPerformance::for(MixMatchOffer $offer): array{orders: int, units: int, discount: float, net_sales: float, returned_units: int}` — from `order_items` where `mix_match_offer_id` = offer, excluding sub-orders whose fulfillment status slug is cancelled (same rule as `FlashSale` unit counting); discount = Σ (original − unit) × qty for lines with percent.
- Resource: navigation group `Marketing`, sort 2 (after Flash Sales), label "Mix & Match offer(s)". `getEloquentQuery()` scoped to `seller_id = auth()->id()`. Form per spec §6 (scope as `ToggleButtons`, category `Select`, products `Select::multiple()` limited to own products, tiers `Repeater` of min qty + %, dates, active `Toggle`). Create/Edit pages call `MixMatchOfferService::save` (not Eloquent directly) and surface `MixMatchOfferException` as a Filament danger notification. Preview `Placeholder` lists first 5 eligible products × each tier price. Table columns: name, category, tiers summary (`10+ 5% · 20+ 10%`), status badge (Pending / Approved / Rejected / Suspended / Scheduled / Live / Ended), dates. View page shows performance + rejection/suspension reason.

- [ ] **Step 1: Write failing tests:** `test_seller_lists_only_own_offers`; `test_seller_creates_offer_via_form_as_pending` (Livewire `CreateMixMatchOffer` fill + create); `test_invalid_tiers_show_error_and_save_nothing`; `test_seller_cannot_open_other_sellers_offer` (404/403); `test_view_page_shows_performance_numbers`.
- [ ] **Step 2:** FAIL. **Step 3:** implement. **Step 4:** PASS + `FilamentPanelsSmokeTest`, `PanelNavigationTest`.
- [ ] **Step 5:** pint; commit `feat(seller): manage mix & match offers`.

### Task 8: Admin panel

**Files:**
- Create: `app/Filament/Admin/Resources/MixMatchOffers/MixMatchOfferResource.php` + `Pages/ListMixMatchOffers.php`, `Pages/ViewMixMatchOffer.php`
- Test: `tests/Feature/AdminMixMatchOffersTest.php`

**Interfaces:**
- Consumes: `MixMatchOfferService::approve/reject/suspend/unsuspend`, `MixMatchPerformance::for`.
- Resource: read-only (no create/edit). Filters: seller, category, status. Table/View actions: Approve (only Pending), Reject (Pending; required reason), Suspend (Approved & not suspended; required reason), Unsuspend. Each wraps the service and shows `MixMatchOfferException` messages. View page: tiers, eligible products, performance incl. `returned_units` (misuse signal), link to audit log filtered to the offer (reuse `AuditLogs` resource URL with its existing filters).

- [ ] **Step 1: Write failing tests:** `test_admin_sees_all_sellers_offers_and_filters_by_status`; `test_admin_approves_pending_offer`; `test_reject_requires_reason`; `test_suspend_action_suspends_and_notifies`; `test_seller_cannot_access_admin_resource`.
- [ ] **Step 2:** FAIL. **Step 3:** implement. **Step 4:** PASS + `FilamentPanelsSmokeTest`.
- [ ] **Step 5:** pint; commit `feat(admin): review and suspend mix & match offers`.

### Task 9: Storefront (badge, product page, category banner, eligible list, cart block)

**Files:**
- Modify: `resources/views/components/storefront/product-card.blade.php` (badge from `MixMatchPricing::badgeFor`)
- Modify: `app/Livewire/Storefront/ProductCatalog.php` + `product-catalog.blade.php` (`#[Url(as: 'offer')] public ?int $offerId = null;` filters to `eligibleProductQuery()` of a live offer, else ignored; banner above results when the selected category has live offers — max 3, text `{store}: mix any eligible {category} products — {min}+ get {pct}% off` using the offer's first tier; `primeFor` the page's products)
- Modify: `app/Livewire/Storefront/ProductDetail.php` + `product-detail.blade.php` (tier table "Quantity / Discount" rows `{min}+` / `{pct}% OFF`, the product-page line from Global Constraints, link `route('catalog.index', ['offer' => id])`; wholesale MOQ hint when in an offer)
- Modify: `app/Livewire/Storefront/CartComponent.php` + `cart-component.blade.php` (one block per `offerGroups()` entry: name · seller, `{qty} eligible units · {pct}% off`, progress bar `qty / next_min`, next-tier copy or top-tier copy, "See eligible products" link; struck-through `original_unit_price` on discounted lines; `You save ৳{cartSaving}` in totals)
- Modify: `app/Http/Resources/ProductResource.php` — add `mix_match_offer: null | {id, name, tiers: list<{min_quantity, discount_percent}>}` for a live offer (the existing public catalog API, `api/v1/catalog/products`); eager-load via `primeFor` in `Api\V1\CatalogController`.
- Test: `tests/Feature/MixMatchStorefrontTest.php`

- [ ] **Step 1: Write failing tests:** `test_catalog_api_includes_live_offer_tiers`; `test_product_card_shows_badge_only_for_live_offer`; `test_catalog_offer_filter_lists_only_eligible_products`; `test_category_banner_shows_live_offer`; `test_product_page_shows_tier_table`; `test_cart_shows_group_progress_and_next_tier_copy` (asserts `Add 4 more to get 10% off` for 16 units on 10→5/20→10); `test_cart_shows_top_tier_copy`; `test_listing_query_count_unchanged_by_badges` (catalog page with 12 offer products: queries ≤ baseline + 3).
- [ ] **Step 2:** FAIL. **Step 3:** implement with existing Tailwind classes from sibling components (activate `tailwindcss-development` skill). **Step 4:** PASS + `StorefrontLivewireTest`, `NoLazyLoadingQueriesTest`, `StorefrontResponsivenessAndCartCheckoutUXTest`; `npm run build`.
- [ ] **Step 5:** pint; commit `feat(storefront): show mix & match offers, progress and savings`.

### Task 10: Final verification

- [ ] **Step 1:** `php artisan test --compact` → all pass (baseline 572 + new). Report the count.
- [ ] **Step 2:** `vendor/bin/pint --dirty --format agent` → clean.
- [ ] **Step 3:** `php artisan migrate:fresh --seed` on a scratch DB → no errors.
- [ ] **Step 4:** Manually walk through the spec §2–3 nail example in the browser (seller creates → admin approves → buyer adds 4 products → cart shows 10% → checkout → partial return); note results.
- [ ] **Step 5:** Commit any fixes; leave branch ready for review.
