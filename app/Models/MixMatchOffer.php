<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MixMatchApprovalStatus;
use App\Models\Traits\Auditable;
use Database\Factories\MixMatchOfferFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A seller's tiered percentage discount over a group of their own products: the more of the group a buyer
 * adds, the bigger the discount on all of it. Approval, review and suspension fields are written only by the
 * offer service (forceFill), so they are not mass assignable.
 */
class MixMatchOffer extends Model
{
    /** @use HasFactory<MixMatchOfferFactory> */
    use Auditable, HasFactory, SoftDeletes;

    public const SCOPE_CATEGORY = 'category';

    public const SCOPE_PRODUCTS = 'products';

    protected string $auditModule = 'promotions';

    protected $fillable = [
        'seller_id',
        'name',
        'description',
        'scope',
        'category_id',
        'starts_at',
        'ends_at',
        'is_active',
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'approval_status' => MixMatchApprovalStatus::class,
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return HasMany<MixMatchOfferTier, $this>
     */
    public function tiers(): HasMany
    {
        return $this->hasMany(MixMatchOfferTier::class, 'offer_id')->orderBy('min_quantity');
    }

    /**
     * @return HasMany<MixMatchOfferProduct, $this>
     */
    public function productRules(): HasMany
    {
        return $this->hasMany(MixMatchOfferProduct::class, 'offer_id');
    }

    /**
     * @param  Builder<MixMatchOffer>  $query
     * @return Builder<MixMatchOffer>
     */
    public function scopeLive(Builder $query): Builder
    {
        $now = now();

        return $query
            ->where('approval_status', MixMatchApprovalStatus::Approved->value)
            ->where('is_active', true)
            ->whereNull('suspended_at')
            ->where('starts_at', '<=', $now)
            ->where(function (Builder $window) use ($now): void {
                $window->whereNull('ends_at')->orWhere('ends_at', '>', $now);
            });
    }

    public function isLive(): bool
    {
        return $this->approval_status === MixMatchApprovalStatus::Approved
            && $this->is_active
            && $this->suspended_at === null
            && $this->deleted_at === null
            && $this->starts_at !== null
            && $this->starts_at->lte(now())
            && ($this->ends_at === null || $this->ends_at->gt(now()));
    }

    /**
     * The seller's products this offer covers. Callers add sellable() themselves.
     *
     * @return Builder<Product>
     */
    public function eligibleProductQuery(): Builder
    {
        $query = Product::query()->where('seller_id', $this->seller_id);

        if ($this->scope === self::SCOPE_CATEGORY) {
            return $query
                ->where('category_id', $this->category_id)
                ->whereNotIn('id', $this->productRules()->where('mode', MixMatchOfferProduct::MODE_EXCLUDE)->select('product_id'));
        }

        return $query->whereIn('id', $this->productRules()->where('mode', MixMatchOfferProduct::MODE_INCLUDE)->select('product_id'));
    }

    public function maxPercent(): float
    {
        return (float) $this->tiers()->reorder()->max('discount_percent');
    }
}
