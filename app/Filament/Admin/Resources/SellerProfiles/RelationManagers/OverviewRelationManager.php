<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SellerProfiles\RelationManagers;

use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\Concerns\HasDateRange;
use App\Models\SellerProfile;
use App\Services\Sellers\SellerOverview;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

/**
 * The first tab: a small trend of orders and commission for the range and the top 5 products by value. It is not
 * a table, so it renders its own content; the relationship is only there because tabs are relation managers.
 */
class OverviewRelationManager extends RelationManager
{
    use HasDateRange;

    protected static string $relationship = 'subOrders';

    protected static ?string $title = 'Overview';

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
            View::make('filament.admin.resources.seller-profiles._overview-tab'),
        ]);
    }

    public function sellerId(): int
    {
        /** @var SellerProfile $profile */
        $profile = $this->getOwnerRecord();

        return (int) $profile->user_id;
    }

    /**
     * @return list<array{product_id: int, title: string, quantity: int, value: float}>
     */
    public function topProducts(): array
    {
        [$from, $to] = $this->resolvedRange();

        return app(SellerOverview::class)->topProducts($this->sellerId(), $from, $to);
    }
}
