<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SellerMonetization;

use App\Filament\Admin\Resources\SellerMonetization\Pages\ListSellerMonetizations;
use App\Filament\Admin\Support\SellerDecisionActions;
use App\Models\SellerInvoice;
use App\Models\SellerPayment;
use App\Models\SellerProfile;
use App\Services\Formatting\Money;
use App\Services\Monetization\SellerInvoiceSettlementService;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class SellerMonetizationResource extends Resource
{
    protected static ?string $model = SellerProfile::class;

    protected static ?string $slug = 'seller-monetization';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static UnitEnum|string|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Seller billing';

    protected static ?string $modelLabel = 'seller billing';

    protected static ?string $pluralModelLabel = 'seller monetization';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user && in_array($user->role?->slug, ['super_admin', 'admin'], true);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with([
                'user.activeSellerSubscription.plan',
                'user.sellerInvoices',
            ])->withCount(['products' => fn ($q) => $q->where('products.is_active', true)]))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('store_name')
                    ->label('Store')
                    ->description(fn (SellerProfile $record): ?string => $record->user?->name)
                    ->weight('medium')
                    ->searchable(),

                TextColumn::make('user.activeSellerSubscription.plan.name')
                    ->label('Current Plan')
                    ->placeholder('No Plan')
                    ->badge(),

                TextColumn::make('monetization_status')
                    ->label('Billing Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'active' => 'success',
                        'grace_period' => 'warning',
                        'suspended' => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('products_count')
                    ->label('Active Listings / Quota')
                    ->formatStateUsing(function ($state, SellerProfile $record): string {
                        $sub = $record->user?->activeSellerSubscription;
                        $limit = $sub?->termListingLimitEnabled() ? $sub->termMaxActiveProducts() : null;
                        $limitText = $limit ? "{$limit}" : '∞';

                        return "{$state} / {$limitText}";
                    }),

                TextColumn::make('outstanding_balance')
                    ->label('Unpaid Invoices (৳)')
                    ->state(fn (SellerProfile $record): float => (float) SellerInvoice::where('seller_id', $record->user_id)
                        ->where('status', SellerInvoice::STATUS_UNPAID)
                        ->sum('total_amount'))
                    ->formatStateUsing(fn ($state): string => Money::taka($state))
                    ->color(fn ($state): string => (float) $state > 0 ? 'danger' : 'gray'),

                TextColumn::make('payments_to_check')
                    ->label('Payments to check')
                    ->state(fn (SellerProfile $record): array => SellerDecisionActions::submittedPayments($record)
                        ->map(fn (SellerPayment $payment): string => sprintf('%s %s · %s', SellerInvoiceSettlementService::SUBMITTABLE_METHODS[$payment->payment_method] ?? $payment->payment_method, $payment->transaction_reference, Money::taka($payment->amount)))
                        ->all())
                    ->badge()
                    ->color('warning')
                    ->placeholder('—'),
            ])
            ->recordActions([
                SellerDecisionActions::checkSubmittedPayment(),
                SellerDecisionActions::suspend(),
                SellerDecisionActions::restore(),
                ActionGroup::make([
                    SellerDecisionActions::markBillPaid(),
                    SellerDecisionActions::extendGrace(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSellerMonetizations::route('/'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $count = SellerPayment::where('status', SellerPayment::STATUS_PENDING_VERIFICATION)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Payments sellers sent for checking';
    }
}
