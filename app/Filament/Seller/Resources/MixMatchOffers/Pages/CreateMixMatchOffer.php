<?php

declare(strict_types=1);

namespace App\Filament\Seller\Resources\MixMatchOffers\Pages;

use App\Exceptions\MixMatchOfferException;
use App\Filament\Seller\Resources\MixMatchOffers\MixMatchOfferResource;
use App\Services\Promotions\MixMatchOfferService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateMixMatchOffer extends CreateRecord
{
    protected static string $resource = MixMatchOfferResource::class;

    protected static bool $canCreateAnother = false;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(MixMatchOfferService::class)->save(auth()->user(), MixMatchOfferResource::toServiceData($data));
        } catch (MixMatchOfferException $e) {
            Notification::make()
                ->title('The offer was not saved')
                ->body($e->getMessage())
                ->danger()
                ->send();

            $this->halt();
        }
    }

    protected function getCreatedNotification(): Notification
    {
        return Notification::make()
            ->success()
            ->title('Offer sent for review')
            ->body('Buyers will see it once our team approves it.');
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
