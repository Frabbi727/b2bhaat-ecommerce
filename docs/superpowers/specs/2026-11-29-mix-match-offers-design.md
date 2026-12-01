# Mix & Match Offers (Category-Based Mixed-SKU Volume Pricing) — Design

Date: 2026-11-29 · Status: approved approach, awaiting doc approval

## 1. Intent

Buyers on B2Bhaat often need a handful of each of many related products (ten kinds of nail, not 100 of one).
Today volume pricing is per product only, and each wholesale product has its own MOQ, so a buyer mixing
products neither gets a better price nor gets past MOQ. A **Mix & Match Offer** lets a seller set one discount
ladder over a group of their products; the buyer's combined units unlock the tier for every eligible unit.

Success: a seller can publish "Nails: 10+ → 5%, 20+ → 10%", a buyer mixing four nail products sees the
discount and progress in the cart, pays the right amount, and seller pay, commission, refunds and reports
stay consistent with no manual fixes.

## 2. Goals / non-goals / anti-goals

Goals
- Seller-owned offers over a category (with exclusions) or a hand-picked product list.
- Percentage tiers, highest qualifying tier applies to all eligible units ("all-units", not graduated).
- Works in retail and wholesale channels; group total satisfies wholesale MOQ.
- Server-authoritative pricing in cart and checkout; order lines keep a snapshot.
- Admin approval, suspension, monitoring; seller performance summary.

Non-goals (this release)
- Fixed unit price or fixed ৳-off-per-unit tiers.
- Marketplace-wide (platform-funded, cross-seller) mix & match.
- Decimal / weight-based quantities (quantities are integers app-wide).
- Promotion view tracking / conversion analytics.
- API endpoints beyond what the storefront already uses (there is no public cart/pricing API to extend).

Anti-goals (failure even if it "works")
- Quantities from different sellers ever combining into one offer.
- A price the buyer did not see being charged (silent change at checkout).
- Discounts stacking unintentionally (offer + flash sale).
- Any change to escrow, commission or journal rules beyond the line price they already consume.
- Breaking existing per-product tier, MOQ, flash-sale, RFQ-quote or coupon behaviour.

## 3. Business rules (decided by the owner, 2026-11-29)

R1. **Channels:** offers apply in both retail and wholesale, as an extra % off the price the line would
    otherwise have. Wholesale lines still require an approved wholesale buyer, as today.
R2. **Base price on wholesale:** the product's bracket is chosen by **that product's own lot quantity**
    (all its variations together, as today), not the group total. Example: brackets 50–99 ৳110 / 100–249 ৳95;
    5 units inside a 120-unit mixed group → base ৳110, then offer % off. If the own quantity is below the
    lowest bracket, the lowest bracket's price is the base.
R3. **MOQ:** on wholesale, a product's MOQ is satisfied if *either* its own lot quantity *or* the combined
    quantity of its offer group (same seller, same channel, same offer) reaches its MOQ. Products not in a
    live offer keep today's per-product MOQ.
R4. **Returns recalculate the tier.** When units are returned (partial return; the app has no line-level
    cancellation — whole-parcel cancellation needs no adjustment),
    the offer tier is recomputed on the units the buyer keeps in that offer group. The discount lost on kept
    units is deducted from the refund. (See §7.)

## 4. Rules proposed by Claude and accepted by the owner (P11–P13 are Claude's calls from the builder check)

P1. Retail and wholesale quantities are counted separately, even for the same offer.
P2. Offer vs flash sale: the buyer gets the lower of (flash-sale price) and (tier price − offer %). Never both.
    Flash sales are retail-only, so this only arises on retail lines. A flash-won line still **counts toward the
    group quantity**; it keeps `mix_match_offer_id` with `mix_match_percent` = null (counted, not discounted),
    and a return never adjusts its price.
P3. Coupons (admin, platform-wide, order-level) still apply on top, after line prices, as today.
P4. RFQ-quoted lines never take an offer and never count toward a group (negotiated price is final).
P5. Percentage only. Allowed range per tier: > 0 and ≤ 90%. (90% cap is Claude's call — §10.)
P6. Offers need admin approval before going live; editing tiers, products, category or dates sends the offer
    back to pending (the live version stops applying until re-approved). Name/description edits do not.
P7. One seller per offer; groups are always per seller. Order splitting already gives one sub-order per seller,
    so a whole offer group always sits inside one sub-order.
P8. Price lock: the price is locked when the order is placed. Before that, every cart change and checkout
    re-prices on the server; if the payable amount changed since the buyer last saw it, checkout stops and
    shows old → new using the existing price-change stop (`refreshPricesWithChanges`, commit a13260e).
P9. Only sellable lines count: product `sellable()` (active, approved, not blocked, seller active/approved/
    monetization active), store not on vacation, variation active. These are already removed/refused by the
    cart, so they simply never enter a group. Stock is enforced exactly as today at checkout reservation.
P10. Discount is seller-funded. Commission is a % of the discounted line amount (as with flash sales).
P11. Every offer covers both channels (no channel column); groups are still counted per channel (P1).
     A product is priced by at most **one** offer. Approval refuses an offer whose product set overlaps another
     approved offer of the same seller over overlapping dates. If an overlap arises later (e.g. a product moved
     into a category), the **earliest-approved** live offer wins, deterministically.
P12. Category-scope offers include new products automatically once the product itself is approved (every
     product already passes admin approval); this does not send the offer back to pending.
P13. Cart MOQ under R3: `putItem`, `addWholesaleLot` and `updateQuantity` allow a wholesale quantity below the
     product's own MOQ when the product is in a live offer; `wholesaleMoqViolations()` (checkout) refuses only when
     neither own lot nor group total reaches MOQ. Product page says "Min. 50 — or mix with eligible products".

## 5. Architecture (approach 1 — chosen)

Approaches considered:
1. **New pricing layer beside flash sales (chosen).** `MixMatchPricing` service, shaped like
   `App\Services\Promotions\FlashSalePricing` (scoped singleton, per-request memo, batch priming for listings).
   Keeps all money maths where it is; cost is ~3 new tables and the cart grouping logic.
2. Reuse flash-sale tables as an "offer type" — rejected: flash sales are admin campaigns sellers enrol in,
   retail-only, one discount per product; bending that lifecycle risks working code.
3. Coupon-style order-level discount allocated over lines — rejected: coupons are platform-funded and
   commission ignores them; a seller-funded discount would need per-line commission/seller adjustments anyway,
   and buyers lose the per-product "৳100 → ৳90".
   (Dropped earlier: writing offers into `product_prices` — brackets are single-product.)

### 5.1 Data

`mix_match_offers`
- id, seller_id (FK users, cascade), name, description (nullable)
- scope: `category` | `products`
- category_id (nullable FK categories, restrict) — required when scope=category
- starts_at, ends_at (nullable ends_at = open-ended)
- is_active (seller on/off switch)
- approval_status: pending | approved | rejected (enum, like `ProductApprovalStatus`)
- reviewed_by, reviewed_at, rejection_reason
- suspended_at, suspended_by, suspension_reason (admin)
- timestamps, softDeletes
- indexes: (seller_id, approval_status), (category_id)

`mix_match_offer_tiers`
- id, offer_id (FK cascade), min_quantity (int ≥ 1), discount_percent (decimal 5,2)
- unique (offer_id, min_quantity)

`mix_match_offer_products`
- offer_id, product_id (FK cascade), mode: `include` | `exclude`
- scope=category → rows are exclusions; scope=products → rows are the inclusions
- unique (offer_id, product_id)

`order_items` (add, nullable): `mix_match_offer_id` (FK nullOnDelete), `mix_match_percent` (decimal 5,2).
`original_unit_price` already exists and holds the pre-offer price (as for flash sales).

Eligible product set = scope=category: seller's products whose `category_id` = offer category
(**direct category only, not children** — Claude's call, §10) minus exclusions; scope=products: the inclusions,
filtered to the offer's seller. Products from another seller are never eligible (enforced in the query and
validated on save).

Models use the `Auditable` trait (audit module `promotions`) so create/edit/approve/suspend are in the audit log.

"Live" = approved ∧ is_active ∧ not suspended ∧ not soft-deleted ∧ starts_at ≤ now < ends_at (Dhaka time,
consistent with `DisplayDate`).

### 5.2 Pricing service

`App\Services\Promotions\MixMatchPricing`
- `offerFor(Product, channelSlug): ?MixMatchOffer` and `primeFor(iterable<Product>)` for listings.
- `tierFor(offer, combinedQty): ?Tier`, `nextTierFor(offer, combinedQty): ?Tier`.
- `applyPercent(float basePrice, float percent): float` — `round(base × (1 − p/100), 2)`; unit price rounded to
  paisa, line total = unit × qty (same as today's lines, no fractional line totals).

### 5.3 Cart (`CartSessionService`)

After any add/update/remove/refresh, a single `repriceOfferGroups()` pass:
1. Base price per line as today (bracket by own lot quantity — `resolveTierRecord`).
2. Group non-quoted sellable lines by (seller, channel, offer).
3. combinedQty = Σ quantity; tier = highest tier with min ≤ combinedQty.
4. Offer price = base − %; on retail compare with flash-sale price (P2) and keep the lower, recording which won.
5. Line stores `unit_price`, `original_unit_price` (base), `mix_match_offer_id`, `mix_match_percent`.
`wholesaleMoqViolations()` applies R3. Line keys and session shape stay backward compatible (new keys optional).

Cart summary per group: offer name, seller, combined qty, current %, next tier and units needed, group saving.

### 5.4 Checkout and orders

- Checkout already calls `refreshPricesWithChanges()`; it now includes offer re-pricing, so expiry/suspension/
  price change/stock removal surfaces as the old → new stop (P8).
- `OrderSplitterService` copies `mix_match_offer_id`, `mix_match_percent`, `original_unit_price` onto order items.
- Concurrency/duplicates: unchanged — the existing checkout lock/idempotency and stock reservation apply;
  pricing is recomputed inside the same request that creates the order.

### 5.5 Money

No change to `EscrowLedgerService`, journals or commission code: they consume `unit_price × qty`.
Gross / discount / net for reports: gross = original_unit_price × qty, discount = (original − unit) × qty
for lines with `mix_match_offer_id`.

## 6. UI

Seller panel (Filament 5, `app/Filament/Seller/Resources/MixMatchOffers`, nav beside Flash Sales):
- Single form: name, description, scope toggle (category | pick products), category select, exclusions
  multi-select (category scope) or products multi-select (product scope) — both limited to own products;
  tiers repeater (min qty, %); start/end; active toggle.
- Validation: ≥1 tier; min qty positive ints; strictly increasing min qty with strictly increasing %;
  no duplicate thresholds; % in (0, 90]; end > start; ≥1 eligible product; no overlap (P11).
- Preview: first 5 eligible products with price at each tier.
- Status badge (pending / approved / rejected with reason / suspended / live / scheduled / ended).
- Performance panel on the view page: orders, units, discount given, net sales (from order_items, excluding
  cancelled sub-orders, as `FlashSale` unit counting does).

Admin panel (`app/Filament/Admin/Resources/MixMatchOffers`):
- List with filters seller / category / status; view page with tiers, products, performance.
- Actions: Approve, Reject (reason), Suspend (reason) / Unsuspend. Seller notified of decisions via the
  existing notification pattern (`ProductChangeDecided`-style).
- Misuse signal: show return rate of offer units on the view page (no automated detection).

Storefront (Livewire `app/Livewire/Storefront`, existing Tailwind styles):
- Product card: one small badge "Mix & Match · up to X% off" (only if live in the viewer's channel).
- Product page: tier table, line "Mix any eligible products from this store", link to eligible products list.
- Category page: banner when the category has a live offer (one line per seller offer, max 3).
- Eligible products list: reuse the store/category listing filtered to the offer (`?offer={id}`).
- Cart: per-group block — name, combined qty, current %, progress bar, "Add N more to get Y% off",
  "See eligible products" link; struck-through original price per line; total saving.

## 7. Returns, cancellations, refunds (R4)

Applies in `PartialReturnService::priceLines` and parcel/line cancellation:
- Kept qty in the group K = ordered qty − all returned/cancelled qty (including this request) across the
  group's lines in the sub-order.
- New % = tier for K (possibly 0). For every **kept** unit: lost discount = original_unit_price × (old% − new%),
  rounded to paisa, summed.
- Refund for returned lines = their paid goods − coupon share (as today) − lost discount, **floored at 0**.
- Recovered discount = min(lost discount, refund before deduction). Only the recovered amount moves money:
  the seller's reversal and the commission reversal are reduced by it (seller keeps recovered − commission at
  the line's commission_rate). Any lost discount above the refund is not recovered (owner option A).
- The return form shows the buyer the exact refund, including "Refund ৳0 — your bulk discount changed",
  before they submit; they may choose not to return.
- Each return request stores the recalculation (`offer_adjustment` amount on the return request) so
  successive returns do not double-count: each uses the % already applied by previous returns as "old%".
- Whole-parcel return/cancel: nothing kept → no adjustment; full refund as today.
- Buyer sees the deduction explained on the return/refund screen: "Bulk discount adjusted: kept 5 units no
  longer qualify for 10% (−৳50)".

## 8. Edge cases (behaviour)

| Case | Behaviour |
|---|---|
| Multiple sellers | separate groups, never combined |
| Eligible + non-eligible lines | only eligible lines count/discount |
| Product in two offers | prevented at approval (P11) |
| Tier reached / lost | cart re-prices immediately; progress text updates |
| Out of stock / suspended / deleted product, seller suspended, vacation | line removed/refused by cart → not counted |
| Seller changes product price | approved price change flows into base; offer % on top |
| Offer disabled / suspended / expired | stops applying at next re-price; checkout shows old → new stop |
| Future start | shows nowhere until live |
| Seller edits live offer | goes pending; stops applying until approved (P6) |
| Concurrent cart updates / double submit | existing session + checkout idempotency; price recomputed server-side |
| API/form manipulation | client never sends prices; all computed from DB |
| Decimal / weight quantities | not supported (integers app-wide) |
| Rounding | unit price rounded to 0.01 BDT; totals are sums of rounded line totals |

## 9. Testing

Feature tests (PHPUnit, factories): tier selection & all-units; seller isolation; channel separation;
R2 base bracket; R3 MOQ via group; flash-sale lower-wins; RFQ lines excluded; expiry → checkout stop;
order item snapshot; commission/escrow amounts on a discounted order; partial return recalculation incl.
two successive returns and full return; seller validation rules; approval/suspension authorisation
(seller cannot edit another seller's offer, cannot self-approve). Full suite must stay green.

## 10. Calls left to / made by the builder

- Direct category only (no subcategories) — Claude's call; revisit if categories are deeply nested.
- P11–P13 and the §7 cap (option A, Claude's recommendation pending owner confirmation).
- Tiers must have strictly increasing min qty *and* strictly increasing % — Claude's call.
- 90% maximum per tier — Claude's call.
- Exact component structure, notification copy, badge wording.
- Whether performance numbers are queried live or cached (live is fine at current volume).
