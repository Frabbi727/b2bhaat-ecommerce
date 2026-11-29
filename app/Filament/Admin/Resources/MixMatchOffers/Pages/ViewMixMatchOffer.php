<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\MixMatchOffers\Pages;

use App\Filament\Admin\Resources\MixMatchOffers\MixMatchOfferResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewMixMatchOffer extends ViewRecord
{
    protected static string $resource = MixMatchOfferResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            ...MixMatchOfferResource::reviewActions(),
            Action::make('auditLog')
                ->label('Audit log')
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->isSuperAdmin() === true)
                ->url(fn (): string => MixMatchOfferResource::auditLogUrl($this->getRecord())),
        ];
    }
}
