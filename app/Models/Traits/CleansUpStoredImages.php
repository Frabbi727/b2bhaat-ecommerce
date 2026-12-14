<?php

declare(strict_types=1);

namespace App\Models\Traits;

use App\Services\Media\StoredImageCleaner;
use Illuminate\Database\Eloquent\Model;

/**
 * Removes a model's uploaded image files from disk when they are replaced, cleared or the model is deleted.
 *
 * The model lists its image columns in {@see storedImageColumns()}. Files are only removed after the save
 * commits and only when no other record still uses them (see {@see StoredImageCleaner}).
 */
trait CleansUpStoredImages
{
    /**
     * @return list<string>
     */
    abstract public function storedImageColumns(): array;

    protected static function bootCleansUpStoredImages(): void
    {
        static::updated(function (Model $model): void {
            /** @var Model&self $model */
            $replaced = collect($model->storedImageColumns())
                ->filter(fn (string $column): bool => $model->wasChanged($column))
                ->map(fn (string $column): ?string => $model->getOriginal($column));

            app(StoredImageCleaner::class)->deleteWhenUnused($replaced);
        });

        static::deleted(function (Model $model): void {
            /** @var Model&self $model */
            app(StoredImageCleaner::class)->deleteWhenUnused(
                collect($model->storedImageColumns())->map(fn (string $column): ?string => $model->getAttribute($column)),
            );
        });
    }
}
