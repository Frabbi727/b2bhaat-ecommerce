<?php

declare(strict_types=1);

namespace App\Filament\Seller\Resources\MixMatchOffers\Pages;

use App\Filament\Seller\Resources\MixMatchOffers\MixMatchOfferResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewMixMatchOffer extends ViewRecord
{
    protected static string $resource = MixMatchOfferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
