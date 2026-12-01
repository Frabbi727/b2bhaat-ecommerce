<?php

declare(strict_types=1);

namespace App\Services\Promotions;

use App\Enums\MixMatchApprovalStatus;
use App\Exceptions\MixMatchOfferException;
use App\Models\MixMatchOffer;
use App\Models\MixMatchOfferProduct;
use App\Models\Product;
use App\Models\User;
use App\Notifications\Catalog\MixMatchOfferDecided;
use App\Notifications\Catalog\MixMatchOfferSubmitted;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Creates, edits and reviews Mix & Match offers. Sellers save offers (which wait for approval); admins approve,
 * reject, suspend and unsuspend them.
 *
 * @phpstan-type OfferData array{name: string, description: ?string, scope: string, category_id: ?int, product_ids: list<int>, tiers: list<array{min_quantity: int, discount_percent: float}>, starts_at: string, ends_at: ?string, is_active: bool}
 */
class MixMatchOfferService
{
    public const MAX_PERCENT = 90;

    /**
     * @param  OfferData  $data
     */
    public function save(User $seller, array $data, ?MixMatchOffer $offer = null): MixMatchOffer
    {
        if ($offer !== null && (int) $offer->seller_id !== (int) $seller->id) {
            throw new MixMatchOfferException('You can only edit your own offers.');
        }

        $errors = $this->validationErrors($data, $seller, $offer, $this->editChangesApprovedTerms($offer, $data));

        if ($errors !== []) {
            throw new MixMatchOfferException($errors[0]);
        }

        $sentBackToPending = false;

        $saved = DB::transaction(function () use ($seller, $data, $offer, &$sentBackToPending): MixMatchOffer {
            $attributes = [
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'scope' => $data['scope'],
                'category_id' => $data['scope'] === MixMatchOffer::SCOPE_CATEGORY ? $data['category_id'] : null,
                'starts_at' => Carbon::parse($data['starts_at']),
                'ends_at' => ($data['ends_at'] ?? null) !== null ? Carbon::parse($data['ends_at']) : null,
                'is_active' => $data['is_active'],
            ];

            if ($offer === null) {
                $saved = new MixMatchOffer([...$attributes, 'seller_id' => $seller->id]);
                $saved->forceFill(['approval_status' => MixMatchApprovalStatus::Pending]);
                $saved->save();
                $sentBackToPending = true;
            } else {
                $saved = $offer;
                $sentBackToPending = $this->changesApprovedTerms($saved, $data, $attributes);
                $saved->fill($attributes);

                if ($sentBackToPending) {
                    $saved->forceFill([
                        'approval_status' => MixMatchApprovalStatus::Pending,
                        'reviewed_by' => null,
                        'reviewed_at' => null,
                        'rejection_reason' => null,
                    ]);
                }

                $saved->save();
            }

            if ($sentBackToPending) {
                $saved->tiers()->get()->each->delete();
                foreach ($data['tiers'] as $tier) {
                    $saved->tiers()->create([
                        'min_quantity' => (int) $tier['min_quantity'],
                        'discount_percent' => $tier['discount_percent'],
                    ]);
                }

                $saved->productRules()->get()->each->delete();
                $mode = $data['scope'] === MixMatchOffer::SCOPE_CATEGORY
                    ? MixMatchOfferProduct::MODE_EXCLUDE
                    : MixMatchOfferProduct::MODE_INCLUDE;
                foreach (array_unique(array_map('intval', $data['product_ids'])) as $productId) {
                    $saved->productRules()->create(['product_id' => $productId, 'mode' => $mode]);
                }
            }

            return $saved;
        });

        $this->flushPricing();

        if ($sentBackToPending) {
            $this->notifyAdmins($saved);
        }

        return $saved->load(['tiers', 'productRules']);
    }

    public function approve(MixMatchOffer $offer, User $admin): void
    {
        $this->requirePending($offer);

        $overlap = $this->overlappingOffer($offer);

        if ($overlap !== null) {
            throw new MixMatchOfferException($this->overlapMessage($overlap));
        }

        $offer->forceFill([
            'approval_status' => MixMatchApprovalStatus::Approved,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
            'rejection_reason' => null,
        ])->save();

        $this->flushPricing();
        $this->notifySeller($offer, MixMatchOfferDecided::DECISION_APPROVED, null);
    }

    public function reject(MixMatchOffer $offer, User $admin, string $reason): void
    {
        $this->requirePending($offer);

        $reason = trim($reason);

        if ($reason === '') {
            throw new MixMatchOfferException('Give a reason for not approving this offer.');
        }

        $offer->forceFill([
            'approval_status' => MixMatchApprovalStatus::Rejected,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
            'rejection_reason' => $reason,
        ])->save();

        $this->flushPricing();
        $this->notifySeller($offer, MixMatchOfferDecided::DECISION_REJECTED, $reason);
    }

    public function suspend(MixMatchOffer $offer, User $admin, string $reason): void
    {
        $offer->refresh();

        if ($offer->approval_status !== MixMatchApprovalStatus::Approved || $offer->suspended_at !== null) {
            throw new MixMatchOfferException('Only an approved offer that is not suspended can be suspended.');
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw new MixMatchOfferException('Give a reason for suspending this offer.');
        }

        $offer->forceFill([
            'suspended_at' => now(),
            'suspended_by' => $admin->id,
            'suspension_reason' => $reason,
        ])->save();

        $this->flushPricing();
        $this->notifySeller($offer, MixMatchOfferDecided::DECISION_SUSPENDED, $reason);
    }

    public function unsuspend(MixMatchOffer $offer, User $admin): void
    {
        $offer->refresh();

        if ($offer->suspended_at === null) {
            throw new MixMatchOfferException('This offer is not suspended.');
        }

        $offer->forceFill([
            'suspended_at' => null,
            'suspended_by' => null,
            'suspension_reason' => null,
        ])->save();

        $this->flushPricing();
    }

    /**
     * Every rule the offer breaks, in the order a seller should fix them.
     *
     * When $termsChanged is false (a rename or on/off switch only) the product and overlap checks are skipped, so a
     * seller can always rename an offer or switch it off.
     *
     * @param  OfferData  $data
     * @return list<string>
     */
    public function validationErrors(array $data, User $seller, ?MixMatchOffer $offer, bool $termsChanged = true): array
    {
        $errors = [...$this->tierErrors($data['tiers'] ?? [])];

        $startsAt = $this->parseDate($data['starts_at'] ?? null);
        $endsAt = $this->parseDate($data['ends_at'] ?? null);

        if ($startsAt === null) {
            $errors[] = 'Choose a valid start date.';
        }

        if (($data['ends_at'] ?? null) !== null && $endsAt === null) {
            $errors[] = 'Choose a valid end date.';
        } elseif ($startsAt !== null && $endsAt !== null && ! $endsAt->gt($startsAt)) {
            $errors[] = 'The end date must be after the start date.';
        }

        $scope = $data['scope'] ?? null;

        if (! in_array($scope, [MixMatchOffer::SCOPE_CATEGORY, MixMatchOffer::SCOPE_PRODUCTS], true)) {
            $errors[] = 'Choose whether the offer covers a category or chosen products.';

            return $errors;
        }

        if ($scope === MixMatchOffer::SCOPE_CATEGORY && empty($data['category_id'])) {
            $errors[] = 'Choose a category for the offer.';

            return $errors;
        }

        $productIds = array_values(array_unique(array_map('intval', $data['product_ids'] ?? [])));

        if ($productIds !== []) {
            $owned = Product::query()->where('seller_id', $seller->id)->whereIn('id', $productIds)->count();

            if ($owned !== count($productIds)) {
                $errors[] = 'You can only use your own products in an offer.';

                return $errors;
            }
        }

        if (! $termsChanged) {
            return $errors;
        }

        $categoryId = $scope === MixMatchOffer::SCOPE_CATEGORY ? (int) $data['category_id'] : null;

        if (! $this->eligibleProducts((int) $seller->id, $scope, $categoryId, $productIds)->sellable()->exists()) {
            $errors[] = 'The offer must cover at least one product that buyers can currently buy.';
        }

        if ($errors === [] && $startsAt !== null) {
            $overlap = $this->findOverlap(
                (int) $seller->id,
                $this->eligibleProducts((int) $seller->id, $scope, $categoryId, $productIds)->pluck('id')->all(),
                $startsAt,
                $endsAt,
                $offer?->id,
            );

            if ($overlap !== null) {
                $errors[] = $this->overlapMessage($overlap);
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function tierErrors(mixed $tiers): array
    {
        if (! is_array($tiers) || $tiers === []) {
            return ['Add at least one discount tier.'];
        }

        $errors = [];
        $previousQuantity = null;
        $previousPercent = null;
        $seenQuantities = [];

        foreach (array_values($tiers) as $tier) {
            $quantity = $tier['min_quantity'] ?? null;
            $percent = $tier['discount_percent'] ?? null;

            if (filter_var($quantity, FILTER_VALIDATE_INT) === false || (int) $quantity < 1) {
                return ['Each tier needs a whole minimum quantity of 1 or more.'];
            }

            if (! is_numeric($percent) || (float) $percent <= 0 || (float) $percent > self::MAX_PERCENT) {
                return ['Each tier discount must be above 0% and at most '.self::MAX_PERCENT.'%.'];
            }

            $quantity = (int) $quantity;
            $percent = (float) $percent;

            if (in_array($quantity, $seenQuantities, true)) {
                return ['Two tiers cannot have the same minimum quantity.'];
            }

            $seenQuantities[] = $quantity;

            if ($previousQuantity !== null && $quantity <= $previousQuantity) {
                $errors[] = 'Tier minimum quantities must increase from one tier to the next.';
            }

            if ($previousPercent !== null && $percent <= $previousPercent) {
                $errors[] = 'Tier discounts must increase from one tier to the next.';
            }

            $previousQuantity = $quantity;
            $previousPercent = $percent;
        }

        return array_values(array_unique($errors));
    }

    /**
     * The seller's products the described offer would cover, before the sellable filter.
     *
     * @param  list<int>  $productIds
     * @return Builder<Product>
     */
    public function eligibleProducts(int $sellerId, string $scope, ?int $categoryId, array $productIds): Builder
    {
        $query = Product::query()->where('seller_id', $sellerId);

        if ($scope === MixMatchOffer::SCOPE_CATEGORY) {
            return $query->where('category_id', $categoryId)->whereNotIn('id', $productIds);
        }

        return $query->whereIn('id', $productIds);
    }

    /**
     * @param  list<int>  $productIds
     */
    private function findOverlap(int $sellerId, array $productIds, Carbon $startsAt, ?Carbon $endsAt, ?int $ignoreOfferId): ?MixMatchOffer
    {
        if ($productIds === []) {
            return null;
        }

        $candidates = MixMatchOffer::query()
            ->where('seller_id', $sellerId)
            ->where('approval_status', MixMatchApprovalStatus::Approved->value)
            ->when($ignoreOfferId !== null, fn ($query) => $query->where('id', '!=', $ignoreOfferId))
            ->when($endsAt !== null, fn ($query) => $query->where('starts_at', '<', $endsAt))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $startsAt))
            ->orderBy('id')
            ->get();

        /** @var Collection<int, MixMatchOffer> $candidates */
        foreach ($candidates as $candidate) {
            if ($candidate->eligibleProductQuery()->whereIn('id', $productIds)->exists()) {
                return $candidate;
            }
        }

        return null;
    }

    private function overlappingOffer(MixMatchOffer $offer): ?MixMatchOffer
    {
        return $this->findOverlap(
            (int) $offer->seller_id,
            $offer->eligibleProductQuery()->pluck('id')->all(),
            $offer->starts_at,
            $offer->ends_at,
            $offer->id,
        );
    }

    private function overlapMessage(MixMatchOffer $other): string
    {
        return 'Another approved offer ("'.$other->name.'") already covers some of these products in the same dates.';
    }

    /**
     * Whether the edit touches anything the admin approved: scope, category, products, tiers or dates.
     *
     * @param  OfferData  $data
     * @param  array<string, mixed>  $attributes
     */
    private function changesApprovedTerms(MixMatchOffer $offer, array $data, array $attributes): bool
    {
        $offer->loadMissing(['tiers', 'productRules']);

        $newProducts = array_values(array_unique(array_map('intval', $data['product_ids'])));
        sort($newProducts);
        $oldProducts = $offer->productRules->pluck('product_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();

        $newTiers = collect($data['tiers'])
            ->map(fn (array $tier): string => (int) $tier['min_quantity'].':'.number_format((float) $tier['discount_percent'], 2, '.', ''))
            ->sort()->values()->all();
        $oldTiers = $offer->tiers
            ->map(fn ($tier): string => (int) $tier->min_quantity.':'.number_format((float) $tier->discount_percent, 2, '.', ''))
            ->sort()->values()->all();

        $sameEnd = ($offer->ends_at === null && $attributes['ends_at'] === null)
            || ($offer->ends_at !== null && $attributes['ends_at'] !== null && $offer->ends_at->equalTo($attributes['ends_at']));

        return $offer->scope !== $attributes['scope']
            || (int) $offer->category_id !== (int) $attributes['category_id']
            || $oldProducts !== $newProducts
            || $oldTiers !== $newTiers
            || $offer->starts_at === null
            || ! $offer->starts_at->equalTo($attributes['starts_at'])
            || ! $sameEnd;
    }

    /**
     * @param  OfferData  $data
     */
    private function editChangesApprovedTerms(?MixMatchOffer $offer, array $data): bool
    {
        if ($offer === null) {
            return true;
        }

        try {
            $attributes = [
                'scope' => $data['scope'] ?? null,
                'category_id' => ($data['scope'] ?? null) === MixMatchOffer::SCOPE_CATEGORY ? ($data['category_id'] ?? null) : null,
                'starts_at' => Carbon::parse($data['starts_at']),
                'ends_at' => ($data['ends_at'] ?? null) !== null ? Carbon::parse($data['ends_at']) : null,
            ];

            return $this->changesApprovedTerms($offer, [...$data, 'product_ids' => $data['product_ids'] ?? [], 'tiers' => $data['tiers'] ?? []], $attributes);
        } catch (Throwable) {
            return true;
        }
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Re-reads the offer so a second click on a stale page cannot decide it twice.
     */
    private function requirePending(MixMatchOffer $offer): void
    {
        $offer->refresh();

        if ($offer->approval_status !== MixMatchApprovalStatus::Pending) {
            throw new MixMatchOfferException('This offer was already reviewed.');
        }
    }

    private function flushPricing(): void
    {
        app(MixMatchPricing::class)->flush();
    }

    private function notifyAdmins(MixMatchOffer $offer): void
    {
        try {
            $admins = User::query()
                ->whereHas('role', fn ($query) => $query->whereIn('slug', ['super_admin', 'admin']))
                ->where('is_active', true)
                ->get();

            Notification::send($admins, new MixMatchOfferSubmitted($offer));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function notifySeller(MixMatchOffer $offer, string $decision, ?string $reason): void
    {
        $seller = User::query()->find($offer->seller_id);

        if ($seller === null) {
            return;
        }

        try {
            Notification::send($seller, new MixMatchOfferDecided($offer, $decision, $reason));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
