<?php

declare(strict_types=1);

namespace App\Filament\Seller\Resources\MixMatchOffers\Pages;

use App\Enums\MixMatchApprovalStatus;
use App\Exceptions\MixMatchOfferException;
use App\Filament\Seller\Resources\MixMatchOffers\MixMatchOfferResource;
use App\Models\MixMatchOffer;
use App\Models\MixMatchOfferProduct;
use App\Services\Promotions\MixMatchOfferService;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditMixMatchOffer extends EditRecord
{
    protected static string $resource = MixMatchOfferResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var MixMatchOffer $offer */
        $offer = $this->getRecord();
        $offer->loadMissing(['tiers', 'productRules']);

        $data['tiers'] = $offer->tiers
            ->map(fn ($tier): array => [
                'min_quantity' => (int) $tier->min_quantity,
                'discount_percent' => (float) $tier->discount_percent,
            ])
            ->all();

        $idsFor = fn (string $mode): array => $offer->productRules
            ->where('mode', $mode)
            ->pluck('product_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        $data['excluded_product_ids'] = $idsFor(MixMatchOfferProduct::MODE_EXCLUDE);
        $data['included_product_ids'] = $idsFor(MixMatchOfferProduct::MODE_INCLUDE);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var MixMatchOffer $record */
        $payload = MixMatchOfferResource::toServiceData($data);
        $payload['starts_at'] = $this->keepStoredMinute($payload['starts_at'], $record->starts_at);
        $payload['ends_at'] = $this->keepStoredMinute($payload['ends_at'], $record->ends_at);

        try {
            return app(MixMatchOfferService::class)->save(auth()->user(), $payload, $record);
        } catch (MixMatchOfferException $e) {
            Notification::make()
                ->title('The offer was not saved')
                ->body($e->getMessage())
                ->danger()
                ->send();

            $this->halt();
        }
    }

    protected function getSavedNotification(): Notification
    {
        /** @var MixMatchOffer $offer */
        $offer = $this->getRecord();

        if ($offer->approval_status === MixMatchApprovalStatus::Pending) {
            return Notification::make()
                ->success()
                ->title('Offer sent for review')
                ->body('Buyers will see it once our team approves it.');
        }

        return Notification::make()->success()->title('Offer saved');
    }

    /**
     * The date picker has no seconds, so an untouched date must not look like a change to the stored one.
     */
    private function keepStoredMinute(mixed $submitted, ?Carbon $stored): mixed
    {
        if ($submitted === null || $stored === null) {
            return $submitted;
        }

        try {
            $submittedAt = Carbon::parse((string) $submitted);
        } catch (\Throwable) {
            return $submitted;
        }

        return $submittedAt->format('Y-m-d H:i') === $stored->copy()->setTimezone($submittedAt->getTimezone())->format('Y-m-d H:i')
            ? $stored->toDateTimeString()
            : $submitted;
    }
}
