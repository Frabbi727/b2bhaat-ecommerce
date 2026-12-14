<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\SalesChannel;
use App\Models\StoreSetting;
use App\Models\Unit;
use App\Models\User;
use App\Services\Media\StoredImageCleaner;
use App\Services\Settings\StoreConfigurationService;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class StoredImageCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->seed(SystemLookupSeeder::class);
        $this->seed(DemoCatalogSeeder::class);
    }

    public function test_replacing_and_clearing_a_category_image_deletes_the_old_files(): void
    {
        $category = $this->category(['icon_url' => $this->file('categories/old-icon.webp'), 'banner_url' => $this->file('categories/old-banner.webp')]);

        $category->update(['icon_url' => $this->file('categories/new-icon.webp'), 'banner_url' => null]);

        Storage::disk('public')->assertMissing(['categories/old-icon.webp', 'categories/old-banner.webp']);
        Storage::disk('public')->assertExists('categories/new-icon.webp');
    }

    public function test_switching_an_uploaded_logo_to_a_link_deletes_the_uploaded_file(): void
    {
        $brand = Brand::create(['name' => 'Acme', 'slug' => 'acme', 'logo_url' => $this->file('brands/acme.webp'), 'is_active' => true]);

        $brand->update(['logo_url' => 'https://cdn.example.com/acme.png']);

        Storage::disk('public')->assertMissing('brands/acme.webp');
    }

    public function test_deleting_records_deletes_their_files(): void
    {
        $brand = Brand::create(['name' => 'Acme', 'slug' => 'acme', 'logo_url' => $this->file('brands/acme.webp'), 'is_active' => true]);
        $banner = Banner::create([
            'title' => 'Slide',
            'desktop_image_url' => $this->file('banners/d.webp'),
            'mobile_image_url' => $this->file('banners/m.webp'),
            'link_url' => '/',
            'position' => Banner::POSITION_HERO,
        ]);

        $brand->delete();
        $banner->delete();

        Storage::disk('public')->assertMissing(['brands/acme.webp', 'banners/d.webp', 'banners/m.webp']);
    }

    public function test_deleting_a_product_deletes_its_photo_files(): void
    {
        $product = $this->product('lone');
        $product->images()->create(['image_url' => $this->file('products/a.webp'), 'is_primary' => false, 'sort_order' => 9]);

        $product->delete();

        Storage::disk('public')->assertMissing('products/a.webp');
    }

    public function test_a_photo_shared_with_a_duplicated_product_is_kept_until_the_last_user_goes(): void
    {
        $original = $this->product('original');
        $copy = $this->product('copy');
        $path = $this->file('products/shared.webp');
        $first = $original->images()->create(['image_url' => $path, 'is_primary' => false, 'sort_order' => 9]);
        $second = $copy->images()->create(['image_url' => $path, 'is_primary' => false, 'sort_order' => 9]);

        $first->delete();
        Storage::disk('public')->assertExists($path);

        $second->delete();
        Storage::disk('public')->assertMissing($path);
    }

    public function test_a_failed_save_keeps_the_old_file(): void
    {
        $category = $this->category(['icon_url' => $this->file('categories/keep.webp')]);

        try {
            DB::transaction(function () use ($category): void {
                $category->update(['icon_url' => null]);
                throw new RuntimeException('save failed');
            });
        } catch (RuntimeException) {
        }

        Storage::disk('public')->assertExists('categories/keep.webp');
    }

    public function test_deleting_a_seller_deletes_their_product_photo_files(): void
    {
        $seller = User::factory()->create();
        $product = $this->product('seller-owned', $seller);
        $product->images()->create(['image_url' => $this->file('products/seller.webp'), 'is_primary' => false, 'sort_order' => 9]);

        $seller->delete();

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
        Storage::disk('public')->assertMissing('products/seller.webp');
    }

    public function test_replacing_the_store_logo_deletes_the_old_file(): void
    {
        $service = app(StoreConfigurationService::class);
        $service->set('store_logo_path', $this->file('brand/old-logo.webp'));

        $service->set('store_logo_path', $this->file('brand/new-logo.webp'));

        Storage::disk('public')->assertMissing('brand/old-logo.webp');
        Storage::disk('public')->assertExists('brand/new-logo.webp');
        $this->assertSame('brand/new-logo.webp', StoreSetting::where('key', 'store_logo_path')->value('value'));
    }

    public function test_links_and_seeded_images_are_never_touched(): void
    {
        $this->assertFalse(StoredImageCleaner::isStoredFile('https://cdn.example.com/a.png'));
        $this->assertFalse(StoredImageCleaner::isStoredFile('../.env'));
        $this->assertFalse(StoredImageCleaner::isStoredFile(''));
        $this->assertTrue(StoredImageCleaner::isStoredFile('products/a.webp'));
    }

    private function product(string $slug, ?User $seller = null): Product
    {
        $seller ??= User::where('email', 'seller@nailsfactory.com')->firstOrFail();

        return Product::create([
            'seller_id' => $seller->id,
            'category_id' => Category::query()->value('id'),
            'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->value('id'),
            'unit_id' => Unit::where('symbol', 'pc')->value('id'),
            'title' => 'Photo test '.$slug,
            'slug' => 'photo-test-'.$slug,
            'regular_price' => 100,
            'buy_price' => 50,
        ]);
    }

    private function file(string $path): string
    {
        Storage::disk('public')->put($path, 'x');

        return $path;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function category(array $attributes): Category
    {
        return Category::create(['name' => 'Pics', 'slug' => 'pics', 'sort_order' => 0, 'is_active' => true, ...$attributes]);
    }
}
