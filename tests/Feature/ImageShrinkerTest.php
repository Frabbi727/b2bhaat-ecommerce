<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ImageSlot;
use App\Services\Media\ImageShrinker;
use App\Services\Media\ImageShrinkException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Every uploaded image is shrunk in one place to its slot's size cap and box.
 */
class ImageShrinkerTest extends TestCase
{
    private ImageShrinker $shrinker;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->shrinker = app(ImageShrinker::class);
    }

    public function test_slot_caps_are_500_kb_for_banners_and_120_kb_for_everything_else(): void
    {
        foreach ([ImageSlot::BannerDesktop, ImageSlot::BannerMobile, ImageSlot::FlashSaleBanner, ImageSlot::CategoryBanner] as $slot) {
            $this->assertSame(500 * 1024, $slot->maxBytes(), $slot->name);
        }

        foreach ([ImageSlot::ProductPhoto, ImageSlot::CategoryIcon, ImageSlot::BrandLogo, ImageSlot::StoreLogo] as $slot) {
            $this->assertSame(120 * 1024, $slot->maxBytes(), $slot->name);
        }
    }

    public function test_large_noisy_photo_is_shrunk_under_cap_and_inside_box(): void
    {
        $file = $this->noisyJpeg(3000, 2000);
        $this->assertGreaterThan(ImageSlot::ProductPhoto->maxBytes(), $file->getSize());

        $path = $this->shrinker->store($file, ImageSlot::ProductPhoto);

        $this->assertStringStartsWith('products/', $path);
        $contents = Storage::disk('public')->get($path);
        $this->assertLessThanOrEqual(ImageSlot::ProductPhoto->maxBytes(), strlen($contents));

        [$width, $height] = getimagesizefromstring($contents);
        $this->assertLessThanOrEqual(ImageSlot::ProductPhoto->maxWidth(), $width);
        $this->assertLessThanOrEqual(ImageSlot::ProductPhoto->maxHeight(), $height);
    }

    public function test_banner_keeps_its_larger_box_and_cap(): void
    {
        $path = $this->shrinker->store($this->noisyJpeg(2400, 800), ImageSlot::BannerDesktop);

        $contents = Storage::disk('public')->get($path);
        $this->assertStringStartsWith('banners/', $path);
        $this->assertLessThanOrEqual(ImageSlot::BannerDesktop->maxBytes(), strlen($contents));
        $this->assertSame(1920, getimagesizefromstring($contents)[0]);
    }

    public function test_small_image_is_never_upscaled(): void
    {
        $path = $this->shrinker->store(UploadedFile::fake()->image('tiny.png', 200, 100), ImageSlot::CategoryIcon);

        $this->assertSame([200, 100], array_slice(getimagesizefromstring(Storage::disk('public')->get($path)), 0, 2));
    }

    public function test_transparent_png_keeps_alpha(): void
    {
        $image = imagecreatetruecolor(600, 600);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledellipse($image, 300, 300, 300, 300, imagecolorallocate($image, 200, 20, 60));
        $file = $this->fileFromGd($image, 'logo.png', 'png');

        $path = $this->shrinker->store($file, ImageSlot::BrandLogo);

        $result = imagecreatefromstring(Storage::disk('public')->get($path));
        $this->assertSame(127, (imagecolorat($result, 0, 0) >> 24) & 0x7F, 'corner should stay fully transparent');
    }

    public function test_svg_passes_through_only_where_allowed_and_under_cap(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>';
        $file = UploadedFile::fake()->createWithContent('logo.svg', $svg);

        $path = $this->shrinker->store($file, ImageSlot::StoreLogo);
        $this->assertStringEndsWith('.svg', $path);
        $this->assertSame($svg, Storage::disk('public')->get($path));

        $this->expectException(ImageShrinkException::class);
        $this->shrinker->store(UploadedFile::fake()->createWithContent('icon.svg', $svg), ImageSlot::CategoryIcon);
    }

    public function test_non_image_is_rejected_with_a_clear_message(): void
    {
        $this->expectException(ImageShrinkException::class);
        $this->expectExceptionMessage('JPG, PNG or WebP');

        $this->shrinker->store(UploadedFile::fake()->createWithContent('photo.heic', 'not really an image'), ImageSlot::ProductPhoto);
    }

    public function test_problem_returns_message_for_oversized_megapixels(): void
    {
        $file = UploadedFile::fake()->image('ok.jpg', 100, 100);
        $this->assertNull($this->shrinker->problemWith($file, ImageSlot::ProductPhoto));

        $this->assertStringContainsString('too large', (string) ImageShrinker::megapixelProblem(9000, 6000));
        $this->assertNull(ImageShrinker::megapixelProblem(4000, 3000));
    }

    private function noisyJpeg(int $width, int $height): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        mt_srand(42);
        for ($y = 0; $y < $height; $y += 4) {
            for ($x = 0; $x < $width; $x += 4) {
                imagefilledrectangle($image, $x, $y, $x + 3, $y + 3, imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
            }
        }

        return $this->fileFromGd($image, 'photo.jpg', 'jpeg');
    }

    private function fileFromGd(\GdImage $image, string $name, string $format): UploadedFile
    {
        ob_start();
        $format === 'png' ? imagepng($image) : imagejpeg($image, null, 95);

        return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
    }
}
