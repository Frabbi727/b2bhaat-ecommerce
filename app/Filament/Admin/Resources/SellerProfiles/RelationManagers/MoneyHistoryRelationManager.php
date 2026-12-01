<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SellerProfiles\RelationManagers;

use App\Enums\Accounting\AccountingEvent;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\Concerns\HasDateRange;
use App\Models\SellerProfile;
use App\Services\Accounting\SellerMoneyService;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

/**
 * The seller's money movements from the journal (`SellerMoneyService::timeline()`), filtered by date range and
 * event, newest first, 50 at a time. Each row links to its journal entry.
 */
class MoneyHistoryRelationManager extends RelationManager
{
    use HasDateRange;

    public const PAGE_SIZE = 50;

    public string $event = '';

    #[Locked]
    public int $limit = self::PAGE_SIZE;

    protected static string $relationship = 'subOrders';

    protected static ?string $title = 'Money history';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return in_array(auth()->user()?->role?->slug, ['super_admin', 'admin'], true);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.admin.resources.seller-profiles._money-history-tab'),
        ]);
    }

    /**
     * Events a seller's balance can move on, labelled as the timeline labels them.
     *
     * @return array<string, string>
     */
    public static function eventOptions(): array
    {
        $events = [
            AccountingEvent::COD_DELIVERED->value => 'Order delivered, cash on delivery (money on hold)',
            AccountingEvent::ORDER_PREPAID_RECEIVED->value => 'Order delivered, prepaid (money on hold)',
        ];

        foreach ([
            AccountingEvent::COD_SELF_DELIVERED,
            AccountingEvent::ESCROW_RELEASED,
            AccountingEvent::REFUND_PROCESSED,
            AccountingEvent::PAYOUT_REQUESTED,
            AccountingEvent::PAYOUT_REJECTED,
            AccountingEvent::PAYOUT_DISBURSED,
            AccountingEvent::COD_DEFICIT_PAID,
            AccountingEvent::SUBSCRIPTION_PAID,
            AccountingEvent::LISTING_PACK_PAID,
            AccountingEvent::SELF_DELIVERY_FEE_MOVED,
            AccountingEvent::MANUAL_JOURNAL,
        ] as $event) {
            $events[$event->value] = SellerMoneyService::eventLabel($event->value);
        }

        $events['reversal'] = SellerMoneyService::eventLabel('reversal');

        return $events;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['preset', 'from', 'to', 'event'], true)) {
            $this->limit = self::PAGE_SIZE;
        }
    }

    public function showOlder(): void
    {
        $this->limit += self::PAGE_SIZE;
    }

    /**
     * One row more than shown, so the view knows whether older rows exist.
     *
     * @return list<array{entry_id: int, entry_number: string, date: string, event: string, description: string, sub_order_number: ?string, change: float, moved: bool, balance_after: float}>
     */
    public function timeline(): array
    {
        [$from, $to] = $this->resolvedRange();
        $event = array_key_exists($this->event, self::eventOptions()) ? $this->event : null;

        /** @var SellerProfile $profile */
        $profile = $this->getOwnerRecord();

        return app(SellerMoneyService::class)->timeline((int) $profile->user_id, max($this->limit, self::PAGE_SIZE) + 1, $from, $to, $event);
    }

    public function entryUrl(int $entryId): string
    {
        return CommissionRelationManager::entryUrl($entryId);
    }
}
