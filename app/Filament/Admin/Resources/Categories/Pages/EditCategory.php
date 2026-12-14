<?php

namespace App\Filament\Admin\Resources\Categories\Pages;

use App\Filament\Admin\Resources\Categories\CategoryResource;
use App\Filament\Admin\Resources\Categories\Tables\CategoriesTable;
use App\Filament\Shared\ConfirmsImageRemovalOnSave;
use Filament\Resources\Pages\EditRecord;

class EditCategory extends EditRecord
{
    use ConfirmsImageRemovalOnSave;

    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CategoriesTable::deleteAction(),
        ];
    }
}
