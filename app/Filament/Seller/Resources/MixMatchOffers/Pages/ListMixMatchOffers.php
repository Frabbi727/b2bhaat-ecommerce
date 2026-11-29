<?php

declare(strict_types=1);

namespace App\Filament\Seller\Resources\MixMatchOffers\Pages;

use App\Filament\Seller\Resources\MixMatchOffers\MixMatchOfferResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMixMatchOffers extends ListRecords
{
    protected static string $resource = MixMatchOfferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('New offer'),
        ];
    }
}
