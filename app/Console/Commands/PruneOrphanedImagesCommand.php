<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ImageSlot;
use App\Services\Media\ImageShrinker;
use App\Services\Media\StoredImageCleaner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;

/**
 * Finds uploaded image files that no record uses any more (left behind before automatic cleanup existed)
 * and, with --force, deletes them. Only the image folders from {@see ImageSlot} are scanned, and files
 * touched in the last day are skipped so an upload that is still being saved is never removed.
 */
class PruneOrphanedImagesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'images:prune-orphans
                            {--force : Delete the files (without it, only lists what would be deleted)}';

    /**
     * @var string
     */
    protected $description = 'Delete uploaded image files that no product, banner, category, brand, flash sale or setting uses';

    private const int GRACE_SECONDS = 86400;

    public function handle(StoredImageCleaner $cleaner): int
    {
        $disk = Storage::disk(ImageShrinker::DISK);
        $referenced = $cleaner->referencedPaths();
        $cutoff = now()->getTimestamp() - self::GRACE_SECONDS;

        $folders = collect(ImageSlot::cases())->map(fn (ImageSlot $slot): string => $slot->directory())->unique();

        $orphans = $folders
            ->flatMap(fn (string $folder): array => $disk->allFiles($folder))
            ->reject(fn (string $path): bool => isset($referenced[$path]))
            ->filter(fn (string $path): bool => $disk->lastModified($path) < $cutoff)
            ->values();

        if ($orphans->isEmpty()) {
            $this->info('No unused image files found.');

            return self::SUCCESS;
        }

        $bytes = $orphans->sum(fn (string $path): int => $disk->size($path));

        if (! $this->option('force')) {
            $orphans->each(fn (string $path) => $this->line($path));
            $this->info(sprintf('%d unused image files (%s) would be deleted. Run again with --force to delete them.', $orphans->count(), Number::fileSize($bytes)));

            return self::SUCCESS;
        }

        $disk->delete($orphans->all());
        $this->info(sprintf('Deleted %d unused image files, freeing %s.', $orphans->count(), Number::fileSize($bytes)));

        return self::SUCCESS;
    }
}
