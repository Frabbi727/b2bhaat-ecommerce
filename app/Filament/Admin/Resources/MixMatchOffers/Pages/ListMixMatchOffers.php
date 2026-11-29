<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\MixMatchOffers\Pages;

use App\Filament\Admin\Resources\MixMatchOffers\MixMatchOfferResource;
use Filament\Resources\Pages\ListRecords;

class ListMixMatchOffers extends ListRecords
{
    protected static string $resource = MixMatchOfferResource::class;
}
