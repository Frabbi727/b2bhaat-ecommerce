<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SellerAdminNoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * An append-only note an admin (or the system) leaves on a seller. Sellers never see these.
 */
class SellerAdminNote extends Model
{
    /** @use HasFactory<SellerAdminNoteFactory> */
    use HasFactory;

    public const KIND_NOTE = 'note';

    public const KIND_SMS_REMINDER = 'sms_reminder';

    public const KIND_SUSPENDED = 'suspended';

    public const KIND_RESTORED = 'restored';

    public const KIND_BILL_PAID = 'bill_paid';

    public const KIND_PAYMENT_REJECTED = 'payment_rejected';

    public const KIND_PAYOUT_PAID = 'payout_paid';

    public const KIND_PAYOUT_REJECTED = 'payout_rejected';

    public const KIND_GRACE_EXTENDED = 'grace_extended';

    protected $fillable = [
        'seller_id',
        'author_id',
        'kind',
        'body',
    ];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Seller notes cannot be edited.');
        });

        static::deleting(function (): never {
            throw new LogicException('Seller notes cannot be deleted.');
        });
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
