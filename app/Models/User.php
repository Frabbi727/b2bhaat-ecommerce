<?php

namespace App\Models;

use App\Models\Traits\Auditable;
use App\Services\Media\StoredImageCleaner;
use App\Services\Sms\OrderNotificationService;
use App\Services\Sms\Support\PhoneNormalizer;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements FilamentUser
{
    use Auditable, HasApiTokens, HasFactory, Notifiable;

    /** AUD-4: account changes (role, password, active, wholesale approval) are security records, kept and written at once. */
    protected string $auditModule = 'auth';

    /** @var list<string> The remember-me token changes on every sign-in and sign-out; sign-ins are logged separately. */
    protected array $auditIgnoredAttributes = ['remember_token'];

    protected $fillable = [
        'role_id',
        'name',
        'business_name',
        'email',
        'phone',
        'trade_license_number',
        'tax_id_number',
        'password',
        'is_active',
        'is_wholesale_approved',
        'wholesale_rejection_reason',
        'wholesale_approved_at',
        'wholesale_rejected_at',
        'wholesale_withdrawn_at',
        'phone_verified_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $attributes = [
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_wholesale_approved' => 'boolean',
            'wholesale_approved_at' => 'datetime',
            'wholesale_rejected_at' => 'datetime',
            'wholesale_withdrawn_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // A seller's products (and their photo rows) go by database cascade, so their files are collected first
        static::deleting(fn (User $user) => app(StoredImageCleaner::class)->holdFor(
            $user,
            ProductImage::query()->whereIn('product_id', $user->products()->select('id'))->pluck('image_url'),
        ));
        static::deleted(fn (User $user) => app(StoredImageCleaner::class)->deleteHeldFor($user));

        static::updated(function (User $user): void {
            $approved = $user->wasChanged('is_wholesale_approved') && $user->is_wholesale_approved;
            $rejected = $user->wasChanged('wholesale_rejected_at') && $user->wholesale_rejected_at !== null;
            if (! $approved && ! $rejected) {
                return;
            }

            DB::afterCommit(function () use ($user): void {
                try {
                    app(OrderNotificationService::class)->sendWholesaleDecision($user);
                } catch (\Throwable $exception) {
                    Log::warning('Wholesale decision SMS not sent: '.$exception->getMessage(), ['user_id' => $user->id]);
                }
            });
        });
    }

    public function isWholesalePending(): bool
    {
        return ! $this->is_wholesale_approved && $this->wholesale_rejected_at === null && (filled($this->trade_license_number) || filled($this->business_name));
    }

    /**
     * Roadmap 5.5: the buyer was approved for wholesale and an admin later took it away.
     */
    public function isWholesaleWithdrawn(): bool
    {
        return ! $this->is_wholesale_approved && $this->wholesale_withdrawn_at !== null;
    }

    public function isWholesaleRejected(): bool
    {
        return ! $this->is_wholesale_approved && $this->wholesale_rejected_at !== null;
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function sellerProfile(): HasOne
    {
        return $this->hasOne(SellerProfile::class);
    }

    public function sellerWallet(): HasOne
    {
        return $this->hasOne(SellerWallet::class, 'seller_id');
    }

    public function sellerSubscriptions(): HasMany
    {
        return $this->hasMany(SellerSubscription::class, 'seller_id');
    }

    public function activeSellerSubscription(): HasOne
    {
        return $this->hasOne(SellerSubscription::class, 'seller_id')
            ->whereIn('status', [SellerSubscription::STATUS_ACTIVE, SellerSubscription::STATUS_GRACE_PERIOD])
            ->latestOfMany();
    }

    public function sellerInvoices(): HasMany
    {
        return $this->hasMany(SellerInvoice::class, 'seller_id');
    }

    public function sellerSuspensionEvents(): HasMany
    {
        return $this->hasMany(SellerSuspensionEvent::class, 'seller_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ProductReview::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'customer_id');
    }

    public function subOrders(): HasMany
    {
        return $this->hasMany(SubOrder::class, 'seller_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'seller_id');
    }

    public function wishlists(): HasMany
    {
        return $this->hasMany(Wishlist::class);
    }

    public function favoriteProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'wishlists')->withTimestamps();
    }

    /**
     * Match a phone in any stored Bangladeshi format (8801…, +8801…, 01…).
     *
     * @param  Builder<User>  $query
     */
    public function scopeWherePhone(Builder $query, string $phone): void
    {
        $normalized = PhoneNormalizer::normalize($phone);

        $query->whereIn('phone', [$normalized, '+'.$normalized, substr($normalized, 2)]);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role?->slug === 'super_admin';
    }

    /**
     * Admins and super admins review product and price changes.
     */
    public function isCatalogReviewer(): bool
    {
        return in_array($this->role?->slug, ['super_admin', 'admin'], true);
    }

    public function isSeller(): bool
    {
        return $this->role?->slug === 'seller';
    }

    /**
     * A wholesale buyer is someone an admin has approved (D3); holding the role alone is not enough.
     */
    public function isWholesaleBuyer(): bool
    {
        return $this->role?->slug === 'wholesale_buyer' && $this->is_wholesale_approved;
    }

    public function canSeeWholesalePrices(): bool
    {
        return $this->isSuperAdmin() || $this->isWholesaleBuyer();
    }

    public function isRetailBuyer(): bool
    {
        return $this->role?->slug === 'retail_buyer';
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($panel->getId() === 'admin') {
            return $this->isSuperAdmin();
        }

        if ($panel->getId() === 'seller') {
            return $this->isSeller() && ($this->sellerProfile?->is_approved ?? false);
        }

        return false;
    }
}
