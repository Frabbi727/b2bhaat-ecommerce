<?php

declare(strict_types=1);

namespace App\Notifications\Catalog;

use App\Filament\Seller\Resources\MixMatchOffers\MixMatchOfferResource;
use App\Models\MixMatchOffer;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a seller their Mix & Match offer was approved, not approved or suspended, with the reason when there is one.
 */
class MixMatchOfferDecided extends Notification implements ShouldQueue
{
    use Queueable;

    public const DECISION_APPROVED = 'approved';

    public const DECISION_REJECTED = 'rejected';

    public const DECISION_SUSPENDED = 'suspended';

    public function __construct(
        public MixMatchOffer $offer,
        public string $decision,
        public ?string $reason = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->headline())
            ->line('Offer: '.$this->offer->name);

        if ($this->reason !== null) {
            $mail->line('Reason from the reviewer:')->line($this->reason);
        } elseif ($this->decision === self::DECISION_APPROVED) {
            $mail->line('Buyers can now get the offer discount when it is live.');
        }

        return $mail;
    }

    /**
     * Filament's notification bell reads the title, body and status keys; the rest is kept for other readers.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $bell = FilamentNotification::make()
            ->title($this->headline())
            ->body(e($this->offer->name).($this->reason !== null ? ': '.e($this->reason) : ''));

        $bell->actions([
            Action::make('view')
                ->label('View offer')
                ->button()
                ->url(MixMatchOfferResource::getUrl('view', ['record' => $this->offer], panel: 'seller')),
        ]);

        if ($this->decision === self::DECISION_APPROVED) {
            $bell->success();
        } else {
            $bell->danger();
        }

        return [...$this->toArray($notifiable), ...$bell->getDatabaseMessage()];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'offer_id' => $this->offer->id,
            'title' => $this->offer->name,
            'decision' => $this->decision,
            'reason' => $this->reason,
        ];
    }

    private function headline(): string
    {
        return match ($this->decision) {
            self::DECISION_APPROVED => 'Your Mix & Match offer was approved',
            self::DECISION_SUSPENDED => 'Your Mix & Match offer was suspended',
            default => 'Your Mix & Match offer was not approved',
        };
    }
}
