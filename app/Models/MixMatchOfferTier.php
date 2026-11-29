<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MixMatchOfferTier extends Model
{
    protected $fillable = ['offer_id', 'min_quantity', 'discount_percent'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'min_quantity' => 'integer',
            'discount_percent' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<MixMatchOffer, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(MixMatchOffer::class, 'offer_id');
    }
}
