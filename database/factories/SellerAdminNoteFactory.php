<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SellerAdminNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SellerAdminNote>
 */
class SellerAdminNoteFactory extends Factory
{
    protected $model = SellerAdminNote::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'seller_id' => User::factory(),
            'author_id' => User::factory(),
            'kind' => SellerAdminNote::KIND_NOTE,
            'body' => fake()->sentence(),
        ];
    }
}
