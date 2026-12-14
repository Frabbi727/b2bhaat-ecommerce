<?php

declare(strict_types=1);

namespace App\Filament\Shared;

use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;

/**
 * For edit pages of models with image fields: when saving would permanently delete uploaded images
 * (removed, replaced, or switched to a link), Save asks for confirmation first.
 *
 * @mixin EditRecord
 */
trait ConfirmsImageRemovalOnSave
{
    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()
            ->submit(null)
            ->action(fn () => $this->save())
            ->requiresConfirmation(fn (): bool => $this->storedImagesRemovedOnSave() > 0)
            ->modalHeading('Delete images permanently?')
            ->modalDescription(fn (): string => trans_choice(
                ':count uploaded image will be permanently deleted from storage when you save.|:count uploaded images will be permanently deleted from storage when you save.',
                $this->storedImagesRemovedOnSave(),
            ))
            ->modalSubmitActionLabel('Save and delete');
    }

    protected function storedImagesRemovedOnSave(): int
    {
        $columns = $this->getRecord()->storedImageColumns();

        return ImageField::countStoredImagesRemoved(
            $this->data ?? [],
            collect($columns)->mapWithKeys(fn (string $column): array => [$column => $this->getRecord()->getRawOriginal($column)])->all(),
        );
    }
}
