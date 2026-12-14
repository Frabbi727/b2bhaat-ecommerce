<?php

namespace App\Models;

use App\Models\Traits\Auditable;
use App\Models\Traits\CleansUpStoredImages;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Brand extends Model
{
    use Auditable;
    use CleansUpStoredImages;

    protected $fillable = [
        'name',
        'slug',
        'logo_url',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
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
        return ['logo_url'];
    }

    /**
     * Browser-ready URL for logo_url: links pass through, uploaded paths resolve via the public disk.
     *
     * @return Attribute<?string, never>
     */
    protected function logoPublicUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => ProductImage::resolvePublicUrl($this->logo_url));
    }
}
