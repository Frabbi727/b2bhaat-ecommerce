<?php

namespace App\Filament\Admin\Resources\Brands\Pages;

use App\Filament\Admin\Resources\Brands\BrandResource;
use App\Filament\Admin\Resources\Brands\Tables\BrandsTable;
use App\Filament\Shared\ConfirmsImageRemovalOnSave;
use Filament\Resources\Pages\EditRecord;

class EditBrand extends EditRecord
{
    use ConfirmsImageRemovalOnSave;

    protected static string $resource = BrandResource::class;

    protected function getHeaderActions(): array
    {
        return [
            BrandsTable::deleteAction(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
