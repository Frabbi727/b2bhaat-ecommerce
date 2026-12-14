<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Models\StoreSetting;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes uploaded image files from the public disk once nothing points at them any more.
 *
 * Deletion waits for the surrounding database transaction to commit, so a failed save never loses a
 * picture, and a file still used by another record (a duplicated product, a copied flash sale) is kept.
 * Links (https://…) are never touched: they are not files on this server.
 */
#[Singleton]
class StoredImageCleaner
{
    /**
     * Paths captured before a database cascade removes the rows that point at them.
     *
     * @var \WeakMap<object, list<string>>
     */
    private \WeakMap $held;

    public function __construct()
    {
        $this->held = new \WeakMap;
    }

    /**
     * Remember paths now (while the rows still exist) to clean up once the owner's delete has gone through.
     *
     * @param  iterable<?string>  $paths
     */
    public function holdFor(object $owner, iterable $paths): void
    {
        $this->held[$owner] = [...($this->held[$owner] ?? []), ...collect($paths)->filter()->values()->all()];
    }

    public function deleteHeldFor(object $owner): void
    {
        $paths = $this->held[$owner] ?? [];
        unset($this->held[$owner]);

        $this->deleteWhenUnused($paths);
    }

    /**
     * Every column that can hold an uploaded image path.
     *
     * @var array<string, list<string>>
     */
    public const array REFERENCES = [
        'product_images' => ['image_url'],
        'categories' => ['icon_url', 'banner_url'],
        'brands' => ['logo_url'],
        'banners' => ['desktop_image_url', 'mobile_image_url'],
        'flash_sales' => ['banner_path'],
    ];

    /** Store settings keys that hold an uploaded image path. */
    public const array SETTING_KEYS = ['store_logo_path'];

    /**
     * @param  iterable<?string>  $paths
     */
    public function deleteWhenUnused(iterable $paths): void
    {
        $paths = collect($paths)
            ->filter(fn (?string $path): bool => self::isStoredFile($path))
            ->unique()
            ->values();

        if ($paths->isEmpty()) {
            return;
        }

        DB::afterCommit(function () use ($paths): void {
            foreach ($paths as $path) {
                if (! $this->isReferenced($path)) {
                    Storage::disk(ImageShrinker::DISK)->delete($path);
                }
            }
        });
    }

    public function isReferenced(string $path): bool
    {
        foreach (self::REFERENCES as $table => $columns) {
            $query = DB::table($table);

            foreach ($columns as $column) {
                $query->orWhere($column, $path);
            }

            if ($query->exists()) {
                return true;
            }
        }

        return StoreSetting::query()->whereIn('key', self::SETTING_KEYS)->where('value', $path)->exists();
    }

    /**
     * Every uploaded path currently in use, loaded in one pass (for sweeping whole folders).
     *
     * @return array<string, true>
     */
    public function referencedPaths(): array
    {
        $paths = [];

        foreach (self::REFERENCES as $table => $columns) {
            foreach ($columns as $column) {
                DB::table($table)->whereNotNull($column)->distinct()->pluck($column)
                    ->each(function (?string $path) use (&$paths): void {
                        $paths[$path] = true;
                    });
            }
        }

        StoreSetting::query()->whereIn('key', self::SETTING_KEYS)->pluck('value')
            ->each(function (?string $path) use (&$paths): void {
                $paths[(string) $path] = true;
            });

        return $paths;
    }

    public static function isStoredFile(?string $path): bool
    {
        return is_string($path)
            && trim($path) !== ''
            && filter_var($path, FILTER_VALIDATE_URL) === false
            && ! str_contains($path, '..');
    }
}
