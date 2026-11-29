<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Models\MixMatchOffer;
use App\Models\MixMatchOfferTier;
use App\Models\OrderItem;
use App\Models\ReturnRequestItem;
use App\Models\SubOrder;
use Illuminate\Support\Collection;

/**
 * R4 / spec §7 (owner option A): when part of a Mix & Match parcel comes back, the offer tier is worked out again on
 * the units the buyer keeps, and the discount those kept units lose is taken out of the refund, never below ৳0.
 *
 * Each return stores what it took per line (`return_request_items.offer_adjustment`), so a later return deducts only
 * the difference (or gives some back). The return that completes the parcel takes no adjustment: the
 * "last return takes whatever is left" step in PartialReturnService already gives earlier deductions back.
 *
 * The order snapshot decides which lines belong to an offer, what they paid and which tier ladder they bought under
 * (`order_items.mix_match_tiers`). Only orders placed before that snapshot existed fall back to the offer's current
 * tiers (soft-deleted offers included).
 */
class MixMatchReturnAdjuster
{
    public function __construct(
        protected PartialReturnService $partialReturnService,
    ) {}

    /**
     * What this return's lines give up because the kept units dropped to a lower tier. Positive = kept back from the
     * refund, negative = an earlier deduction given back. Reads only; writes nothing.
     *
     * @param  array<int|string, int|string|null>  $returningQuantities  order item id => units coming back
     * @return array<int, float> order item id => adjustment
     */
    public function adjustments(SubOrder $subOrder, array $returningQuantities, ?int $exceptRequestId = null): array
    {
        $returning = [];
        foreach ($returningQuantities as $itemId => $quantity) {
            if ((int) $quantity > 0) {
                $returning[(int) $itemId] = (int) $quantity;
            }
        }

        $remaining = $this->partialReturnService->remainingQuantities($subOrder, $exceptRequestId);
        $kept = [];
        foreach ($remaining as $itemId => $units) {
            $kept[$itemId] = max(0, $units - ($returning[$itemId] ?? 0));
        }

        if ($returning === [] || array_sum($kept) === 0) {
            return [];
        }

        $groups = $subOrder->items()->whereNotNull('mix_match_offer_id')->orderBy('id')->get()->groupBy('mix_match_offer_id');
        if ($groups->isEmpty()) {
            return [];
        }

        $earlierLines = $this->partialReturnService->approvedReturnLines($subOrder, $exceptRequestId);
        $subtotal = (float) $subOrder->subtotal;
        $discount = $subOrder->allocatedDiscount();
        $adjustments = [];

        foreach ($groups as $offerId => $items) {
            $tiers = $this->tierLadder((int) $offerId, $items);
            if ($tiers === null) {
                continue;
            }

            $adjustments += $this->groupAdjustments($tiers, $items, $kept, $returning, $earlierLines, $subtotal, $discount);
        }

        return $adjustments;
    }

    /**
     * The tiers the group was bought under: the order snapshot, or (orders placed before the snapshot existed) the
     * offer's current tiers. Null when neither is available.
     *
     * @param  Collection<int, OrderItem>  $items
     * @return list<array{min_quantity: int, discount_percent: float}>|null
     */
    private function tierLadder(int $offerId, Collection $items): ?array
    {
        $snapshot = $items->first(fn (OrderItem $item): bool => is_array($item->mix_match_tiers))?->mix_match_tiers;
        if (is_array($snapshot)) {
            return array_values(array_map(fn (array $tier): array => [
                'min_quantity' => (int) $tier['min_quantity'],
                'discount_percent' => (float) $tier['discount_percent'],
            ], $snapshot));
        }

        $offer = MixMatchOffer::withTrashed()->with('tiers')->find($offerId);
        if (! $offer instanceof MixMatchOffer) {
            return null;
        }

        return $offer->tiers
            ->map(fn (MixMatchOfferTier $tier): array => ['min_quantity' => (int) $tier->min_quantity, 'discount_percent' => (float) $tier->discount_percent])
            ->values()
            ->all();
    }

    /**
     * The percentage of the highest tier whose minimum is reached by $units, or 0.
     *
     * @param  list<array{min_quantity: int, discount_percent: float}>  $tiers
     */
    private function percentAt(array $tiers, int $units): float
    {
        $reached = null;
        foreach ($tiers as $tier) {
            if ($tier['min_quantity'] <= $units && ($reached === null || $tier['min_quantity'] > $reached['min_quantity'])) {
                $reached = $tier;
            }
        }

        return $reached['discount_percent'] ?? 0.0;
    }

    /**
     * @param  list<array{min_quantity: int, discount_percent: float}>  $tiers  the ladder the group was bought under
     * @param  Collection<int, OrderItem>  $items  the offer group's lines in this parcel
     * @param  array<int, int>  $kept  order item id => units the buyer keeps after this return
     * @param  array<int, int>  $returning  order item id => units coming back now
     * @param  Collection<int, ReturnRequestItem>  $earlierLines  lines of earlier approved refund returns
     * @return array<int, float>
     */
    private function groupAdjustments(array $tiers, Collection $items, array $kept, array $returning, Collection $earlierLines, float $subtotal, float $discount): array
    {
        $discounted = $items->filter(fn (OrderItem $item): bool => $item->mix_match_percent !== null);
        $returningLines = $discounted->filter(fn (OrderItem $item): bool => ($returning[$item->id] ?? 0) > 0)->values();
        if ($returningLines->isEmpty()) {
            return [];
        }

        $oldPercent = (float) $discounted->max(fn (OrderItem $item): float => (float) $item->mix_match_percent);
        $keptUnits = (int) $items->sum(fn (OrderItem $item): int => $kept[$item->id] ?? 0);
        $newPercent = min($oldPercent, $this->percentAt($tiers, $keptUnits));

        $required = 0.0;
        foreach ($discounted as $item) {
            $required += ($kept[$item->id] ?? 0) * round((float) $item->original_unit_price * ($oldPercent - $newPercent) / 100, 2);
        }

        $groupItemIds = $items->pluck('id')->all();
        $previous = (float) $earlierLines
            ->filter(fn (ReturnRequestItem $line): bool => in_array((int) $line->order_item_id, $groupItemIds, true))
            ->sum(fn (ReturnRequestItem $line): float => (float) $line->offer_adjustment);

        $goods = $returningLines->mapWithKeys(fn (OrderItem $item): array => [$item->id => round((float) $item->unit_price * $returning[$item->id], 2)]);
        $lineCaps = $goods->map(fn (float $lineGoods): float => round($lineGoods - PartialReturnService::couponShare($lineGoods, $subtotal, $discount), 2));
        $cap = round((float) $lineCaps->sum(), 2);

        $adjustment = round($required - $previous, 2);
        if ($adjustment >= $cap) {
            // Refund floored at ৳0 (option A): every returned line gives up exactly what it would have refunded
            return $lineCaps->all();
        }

        if ($adjustment == 0.0) {
            return [];
        }

        // Spread in proportion to the goods coming back; the last line takes the rounding remainder
        $totalGoods = (float) $goods->sum();
        // and no line ever gives up more than its own refund (goods − coupon share), so no line refund goes below ৳0
        $spread = [];
        $lastId = $returningLines->last()->id;
        foreach ($goods as $itemId => $lineGoods) {
            $proposed = $itemId === $lastId
                ? round($adjustment - array_sum($spread), 2)
                : ($totalGoods > 0 ? round($adjustment * $lineGoods / $totalGoods, 2) : 0.0);
            $spread[$itemId] = min($proposed, $lineCaps[$itemId]);
        }

        // A paisa clamped off one line goes to a line that still has room; the request total stays exactly $adjustment
        $leftover = round($adjustment - array_sum($spread), 2);
        foreach ($spread as $itemId => $lineAdjustment) {
            if ($leftover <= 0) {
                break;
            }

            $take = min($leftover, round($lineCaps[$itemId] - $lineAdjustment, 2));
            $spread[$itemId] = round($lineAdjustment + $take, 2);
            $leftover = round($leftover - $take, 2);
        }

        return $spread;
    }
}
