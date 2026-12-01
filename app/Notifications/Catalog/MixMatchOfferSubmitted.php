<?php

declare(strict_types=1);

namespace App\Notifications\Catalog;

use App\Filament\Admin\Resources\MixMatchOffers\MixMatchOfferResource;
use App\Models\MixMatchOffer;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Admin bell entry: a seller created or changed a Mix & Match offer that needs approval.
 */
class MixMatchOfferSubmitted extends Notification
{
    use Queueable;

    public function __construct(public MixMatchOffer $offer) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Filament's notification bell reads the title, body and status keys; the rest is kept for other readers.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $data = $this->toArray($notifiable);

        $bell = FilamentNotification::make()
            ->title($data['title'])
            ->body(e($data['body']))
            ->warning()
            ->actions([
                Action::make('review')
                    ->label('Review')
                    ->button()
                    ->url(MixMatchOfferResource::getUrl('view', ['record' => $this->offer], panel: 'admin')),
            ]);

        return [...$data, ...$bell->getDatabaseMessage()];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'offer_id' => $this->offer->id,
            'title' => 'Mix & Match offer waiting for review',
            'body' => $this->offer->name,
            'seller_id' => $this->offer->seller_id,
        ];
    }
}
