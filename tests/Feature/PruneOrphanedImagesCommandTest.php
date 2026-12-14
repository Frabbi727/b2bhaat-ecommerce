<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\StoreSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PruneOrphanedImagesCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_without_force_it_only_lists_unused_files(): void
    {
        $this->oldFile('products/orphan.webp');

        $this->artisan('images:prune-orphans')
            ->expectsOutputToContain('products/orphan.webp')
            ->expectsOutputToContain('Run again with --force')
            ->assertSuccessful();

        Storage::disk('public')->assertExists('products/orphan.webp');
    }

    public function test_force_deletes_only_unused_old_image_files(): void
    {
        $this->oldFile('products/orphan.webp');
        $this->oldFile('brands/used.webp');
        $this->oldFile('brand/logo.webp');
        $this->oldFile('temp_csv_imports/import.csv');
        Storage::disk('public')->put('banners/just-uploaded.webp', 'x');

        Brand::create(['name' => 'Kept', 'slug' => 'kept', 'logo_url' => 'brands/used.webp', 'is_active' => true]);
        StoreSetting::setTypedValue('store_logo_path', 'brand/logo.webp');

        $this->artisan('images:prune-orphans', ['--force' => true])
            ->expectsOutputToContain('Deleted 1 unused image files')
            ->assertSuccessful();

        Storage::disk('public')->assertMissing('products/orphan.webp');
        Storage::disk('public')->assertExists('brands/used.webp');
        Storage::disk('public')->assertExists('brand/logo.webp');
        Storage::disk('public')->assertExists('temp_csv_imports/import.csv');
        Storage::disk('public')->assertExists('banners/just-uploaded.webp');
    }

    private function oldFile(string $path): void
    {
        Storage::disk('public')->put($path, 'x');
        touch(Storage::disk('public')->path($path), now()->subDays(2)->getTimestamp());
    }
}
