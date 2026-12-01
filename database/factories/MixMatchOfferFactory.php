<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\MixMatchApprovalStatus;
use App\Models\MixMatchOffer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MixMatchOffer>
 */
class MixMatchOfferFactory extends Factory
{
    protected $model = MixMatchOffer::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'seller_id' => User::factory(),
            'name' => fake()->unique()->words(3, true).' offer',
            'description' => fake()->sentence(),
            'scope' => MixMatchOffer::SCOPE_CATEGORY,
            'category_id' => null,
            'starts_at' => now()->subDay(),
            'ends_at' => null,
            'is_active' => true,
            'approval_status' => MixMatchApprovalStatus::Pending,
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (): array => [
            'approval_status' => MixMatchApprovalStatus::Approved,
            'reviewed_at' => now(),
            'starts_at' => now()->subDay(),
        ]);
    }

    /**
     * @param  list<array{0: int, 1: int|float}>  $tiers  [[min_quantity, discount_percent], ...]
     */
    public function withTiers(array $tiers): static
    {
        return $this->afterCreating(function (MixMatchOffer $offer) use ($tiers): void {
            foreach ($tiers as [$minQuantity, $percent]) {
                $offer->tiers()->create(['min_quantity' => $minQuantity, 'discount_percent' => $percent]);
            }
        });
    }
}
