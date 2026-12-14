<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ImageSlot;
use App\Filament\Admin\Resources\Brands\Pages\CreateBrand;
use App\Filament\Admin\Resources\Brands\Pages\EditBrand;
use App\Filament\Admin\Resources\Categories\Pages\EditCategory;
use App\Models\Brand;
use App\Models\Category;
use App\Models\User;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Category and brand images can be uploaded (and are shrunk) or given as a link.
 */
class AdminCategoryBrandImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->seed(SystemLookupSeeder::class);
        $this->seed(DemoCatalogSeeder::class);

        $this->actingAs(User::where('email', 'admin@b2bhaat.com')->firstOrFail());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_uploaded_category_icon_and_banner_are_shrunk_and_stored(): void
    {
        $category = Category::create(['name' => 'Test Category', 'slug' => 'test-category', 'sort_order' => 0, 'is_active' => true]);

        Livewire::test(EditCategory::class, ['record' => $category->getRouteKey()])
            ->fillForm([
                'icon_url' => UploadedFile::fake()->image('icon.jpg', 2000, 2000),
                'banner_url' => UploadedFile::fake()->image('banner.png', 3000, 1000),
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $category->refresh();
        $this->assertStringStartsWith('categories/', $category->icon_url);
        $this->assertStringEndsWith('.webp', $category->icon_url);
        Storage::disk('public')->assertExists([$category->icon_url, $category->banner_url]);

        $icon = Storage::disk('public')->get($category->icon_url);
        $this->assertLessThanOrEqual(ImageSlot::CategoryIcon->maxBytes(), strlen($icon));
        $this->assertSame(800, getimagesizefromstring($icon)[0]);
        $this->assertSame(1600, getimagesizefromstring(Storage::disk('public')->get($category->banner_url))[0]);
    }

    public function test_brand_logo_can_be_a_link_instead_of_an_upload(): void
    {
        Livewire::test(CreateBrand::class)
            ->fillForm([
                'name' => 'Link Brand',
                'slug' => 'link-brand',
                'is_active' => true,
                'logo_url_source' => 'link',
                'logo_url_link' => 'https://cdn.example.com/logo.png',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('https://cdn.example.com/logo.png', Brand::where('slug', 'link-brand')->value('logo_url'));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_existing_link_opens_on_the_link_side_and_survives_an_unrelated_save(): void
    {
        $brand = self::brand('https://cdn.example.com/old.png');

        Livewire::test(EditBrand::class, ['record' => $brand->getRouteKey()])
            ->assertFormSet(['logo_url_source' => 'link', 'logo_url_link' => 'https://cdn.example.com/old.png'])
            ->fillForm(['name' => 'Renamed'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('https://cdn.example.com/old.png', $brand->fresh()->logo_url);
    }

    public function test_only_http_links_are_accepted(): void
    {
        $brand = self::brand();

        Livewire::test(EditBrand::class, ['record' => $brand->getRouteKey()])
            ->fillForm(['logo_url_source' => 'link', 'logo_url_link' => 'javascript:alert(1)'])
            ->call('save')
            ->assertHasFormErrors(['logo_url_link']);
    }

    public function test_upload_that_is_not_an_image_is_rejected(): void
    {
        $brand = self::brand();

        Livewire::test(EditBrand::class, ['record' => $brand->getRouteKey()])
            ->fillForm(['logo_url' => UploadedFile::fake()->create('logo.heic', 100, 'image/heic')])
            ->call('save')
            ->assertHasFormErrors(['logo_url']);

        $this->assertNull($brand->fresh()->logo_url);
    }

    public function test_removing_an_uploaded_logo_asks_for_confirmation_then_deletes_the_file(): void
    {
        Storage::disk('public')->put('brands/old.webp', 'x');
        $brand = self::brand('brands/old.webp');

        Livewire::test(EditBrand::class, ['record' => $brand->getRouteKey()])
            ->fillForm(['logo_url' => null])
            ->mountAction(TestAction::make('save')->schemaComponent('form-actions', 'content'))
            ->assertActionMounted(TestAction::make('save')->schemaComponent('form-actions', 'content'))
            ->assertMountedActionModalSee('1 uploaded image will be permanently deleted from storage when you save.')
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertNull($brand->fresh()->logo_url);
        Storage::disk('public')->assertMissing('brands/old.webp');
    }

    public function test_saving_without_touching_images_needs_no_confirmation(): void
    {
        Storage::disk('public')->put('brands/keep.webp', 'x');
        $brand = self::brand('brands/keep.webp');

        Livewire::test(EditBrand::class, ['record' => $brand->getRouteKey()])
            ->fillForm(['name' => 'Renamed'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Renamed', $brand->fresh()->name);
        Storage::disk('public')->assertExists('brands/keep.webp');
    }

    private static function brand(?string $logo = null): Brand
    {
        return Brand::create(['name' => 'Test Brand', 'slug' => 'test-brand', 'logo_url' => $logo, 'is_active' => true]);
    }
}
