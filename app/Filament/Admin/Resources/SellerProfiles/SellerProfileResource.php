<?php

namespace App\Filament\Admin\Resources\SellerProfiles;

use App\Filament\Admin\Resources\SellerProfiles\Pages\CreateSellerProfile;
use App\Filament\Admin\Resources\SellerProfiles\Pages\EditSellerProfile;
use App\Filament\Admin\Resources\SellerProfiles\Pages\ListSellerProfiles;
use App\Filament\Admin\Resources\SellerProfiles\Pages\ViewSellerProfile;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\BillsRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\CommissionRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\MoneyHistoryRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\NotesRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\OrdersRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\OverviewRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\PayoutsRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\Schemas\SellerProfileForm;
use App\Filament\Admin\Resources\SellerProfiles\Tables\SellerProfilesTable;
use App\Models\SellerProfile;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class SellerProfileResource extends Resource
{
    protected static ?string $model = SellerProfile::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static UnitEnum|string|null $navigationGroup = 'Sellers & Customers';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Sellers';

    protected static ?string $modelLabel = 'seller';

    protected static ?string $pluralModelLabel = 'sellers';

    public static function getNavigationBadge(): ?string
    {
        $count = SellerProfile::where('is_approved', false)->whereNull('rejected_at')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    public static function form(Schema $schema): Schema
    {
        return SellerProfileForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SellerProfilesTable::configure($table);
    }

    public static function getRelations(): array
    {
        // Tab order: Overview, Orders, Commission, Bills & plan, Payouts, Money history, Notes.
        return [
            OverviewRelationManager::class,
            OrdersRelationManager::class,
            CommissionRelationManager::class,
            BillsRelationManager::class,
            PayoutsRelationManager::class,
            MoneyHistoryRelationManager::class,
            NotesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSellerProfiles::route('/'),
            'create' => CreateSellerProfile::route('/create'),
            'view' => ViewSellerProfile::route('/{record}'),
            'edit' => EditSellerProfile::route('/{record}/edit'),
        ];
    }
}
