<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Category-scope offers: a row excludes the product. Products-scope offers: a row includes it.
 */
class MixMatchOfferProduct extends Model
{
    public const MODE_INCLUDE = 'include';

    public const MODE_EXCLUDE = 'exclude';

    use Auditable;

    protected string $auditModule = 'promotions';

    protected $fillable = ['offer_id', 'product_id', 'mode'];

    /**
     * @return BelongsTo<MixMatchOffer, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(MixMatchOffer::class, 'offer_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
