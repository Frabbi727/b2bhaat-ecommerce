<?php

namespace App\Models;

use App\Models\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

class OrderItem extends Model
{
    use Auditable;

    protected $fillable = [
        'sub_order_id',
        'product_id',
        'variation_id',
        'sales_channel_id',
        'flash_sale_product_id',
        'mix_match_offer_id',
        'mix_match_percent',
        'mix_match_tiers',
        'unit_price',
        'unit_cost',
        'original_unit_price',
        'quantity',
        'total_price',
        'commission_rate',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'unit_cost' => 'decimal:2',
            'original_unit_price' => 'decimal:2',
            'mix_match_percent' => 'decimal:2',
            'mix_match_tiers' => 'array',
            'quantity' => 'integer',
            'total_price' => 'decimal:2',
            'commission_rate' => 'decimal:2',
        ];
    }

    public function subOrder(): BelongsTo
    {
        return $this->belongsTo(SubOrder::class);
    }

    public function order(): HasOneThrough
    {
        return $this->hasOneThrough(Order::class, SubOrder::class, 'id', 'id', 'sub_order_id', 'parent_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variation(): BelongsTo
    {
        return $this->belongsTo(ProductVariation::class);
    }

    public function salesChannel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class);
    }

    public function flashSaleProduct(): BelongsTo
    {
        return $this->belongsTo(FlashSaleProduct::class);
    }

    public function mixMatchOffer(): BelongsTo
    {
        return $this->belongsTo(MixMatchOffer::class);
    }
}
