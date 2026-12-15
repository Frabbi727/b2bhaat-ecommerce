<?php

declare(strict_types=1);

namespace App\Filament\Admin\Support;

use App\Models\SubOrder;
use App\Services\Orders\ParcelRecallService;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;

/**
 * The recall badge, filter and Withdraw action shared by the courier and self-delivery parcel lists.
 */
class ParcelRecallTable
{
    public static function badgeColumn(): TextColumn
    {
        return TextColumn::make('recall_badge')
            ->label('Recall')
            ->badge()
            ->color('warning')
            ->state(fn (SubOrder $record): ?string => $record->hasOpenRecall() ? 'Recall requested' : null)
            ->tooltip(fn (SubOrder $record): ?string => $record->hasOpenRecall()
                ? "{$record->recall_reason} · ".$record->recall_requested_at->diffForHumans(null, true)
                : null)
            ->placeholder('—');
    }

    public static function filter(): Filter
    {
        return Filter::make('recall_requested')
            ->label('Recall requested')
            ->toggle()
            ->query(fn (Builder $query): Builder => $query->withOpenRecall());
    }

    public static function withdrawAction(): Action
    {
        return Action::make('withdrawRecall')
            ->label('Withdraw recall')
            ->icon(Heroicon::OutlinedArrowUturnRight)
            ->color('gray')
            ->visible(fn (SubOrder $record): bool => $record->hasOpenRecall())
            ->modalHeading('Withdraw this recall?')
            ->modalDescription('The buyer was told this parcel is cancelled. Contact them before withdrawing.')
            ->modalSubmitActionLabel('Withdraw recall')
            ->schema([
                TextInput::make('reason')
                    ->label('Reason')
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (SubOrder $record, array $data): void {
                try {
                    app(ParcelRecallService::class)->withdraw($record, auth()->user(), trim((string) $data['reason']));
                } catch (DomainException $exception) {
                    Notification::make()->title('Recall not withdrawn')->body($exception->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title("Recall withdrawn for #{$record->sub_order_number}")->success()->send();
            });
    }
}
