<?php

namespace App\Models;

use App\Models\Traits\Auditable;
use App\Models\Traits\CleansUpStoredImages;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    use Auditable;
    use CleansUpStoredImages;

    protected $fillable = [
        'parent_id',
        'name',
        'slug',
        'icon_url',
        'banner_url',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * @return list<string>
     */
    public function storedImageColumns(): array
    {
        return ['icon_url', 'banner_url'];
    }

    /**
     * Browser-ready URL for icon_url: links pass through, uploaded paths resolve via the public disk.
     *
     * @return Attribute<?string, never>
     */
    protected function iconPublicUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => ProductImage::resolvePublicUrl($this->icon_url));
    }

    /**
     * Browser-ready URL for banner_url: links pass through, uploaded paths resolve via the public disk.
     *
     * @return Attribute<?string, never>
     */
    protected function bannerPublicUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => ProductImage::resolvePublicUrl($this->banner_url));
    }
}
