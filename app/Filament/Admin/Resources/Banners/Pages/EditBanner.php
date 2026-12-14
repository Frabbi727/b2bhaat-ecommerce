<?php

namespace App\Filament\Admin\Resources\Banners\Pages;

use App\Filament\Admin\Resources\Banners\BannerResource;
use App\Filament\Shared\ConfirmsImageRemovalOnSave;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBanner extends EditRecord
{
    use ConfirmsImageRemovalOnSave;

    protected static string $resource = BannerResource::class;

    public function getTitle(): string
    {
        return 'Edit banner';
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->label('Delete banner')
                ->modalDescription('It is removed from the shop straight away and its uploaded pictures are permanently deleted from storage. To take it down for now, turn off "Show in the shop" instead.'),
        ];
    }
}
