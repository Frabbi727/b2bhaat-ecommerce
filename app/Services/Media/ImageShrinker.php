<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Enums\ImageSlot;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The only place uploaded images are compressed. Each upload is turned upright, scaled down to its
 * slot's box, re-encoded as WebP (JPEG when WebP is unavailable) and stepped down in quality until it
 * fits the slot's size cap, then written to the public disk.
 */
class ImageShrinker
{
    public const string DISK = 'public';

    /** Larger photos would not decode inside a shared host's memory limit. */
    public const int MAX_MEGAPIXELS = 50;

    private const int START_QUALITY = 85;

    private const int MIN_QUALITY = 40;

    private const int QUALITY_STEP = 8;

    private const string UNSUPPORTED_MESSAGE = 'Please upload a JPG, PNG or WebP image.';

    /**
     * Shrinks the upload for the slot, stores it and returns its path on the public disk.
     *
     * @throws ImageShrinkException
     */
    public function store(UploadedFile $file, ImageSlot $slot): string
    {
        if ($this->isSvg($file)) {
            return $this->storeSvg($file, $slot);
        }

        $info = @getimagesize($file->getRealPath());

        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new ImageShrinkException(self::UNSUPPORTED_MESSAGE);
        }

        if (($problem = self::megapixelProblem($info[0], $info[1])) !== null) {
            throw new ImageShrinkException($problem);
        }

        $this->raiseMemoryLimit();

        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));

        if (! $source instanceof GdImage) {
            throw new ImageShrinkException(self::UNSUPPORTED_MESSAGE);
        }

        if ($info[2] === IMAGETYPE_JPEG) {
            $source = $this->orientUpright($source, $file->getRealPath());
        }

        [$bytes, $extension] = $this->encodeUnderCap($source, $slot);

        $path = $slot->directory().'/'.Str::ulid()->toBase32().'.'.$extension;
        Storage::disk(self::DISK)->put($path, $bytes);

        return $path;
    }

    /**
     * A message explaining why this upload can never be stored in the slot, or null when it can.
     */
    public function problemWith(UploadedFile $file, ImageSlot $slot): ?string
    {
        if ($this->isSvg($file)) {
            return $this->svgProblem($file, $slot);
        }

        $info = @getimagesize($file->getRealPath());

        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return self::UNSUPPORTED_MESSAGE;
        }

        return self::megapixelProblem($info[0], $info[1]);
    }

    public static function megapixelProblem(int $width, int $height): ?string
    {
        if ($width * $height <= self::MAX_MEGAPIXELS * 1_000_000) {
            return null;
        }

        return 'This photo is too large ('.round($width * $height / 1_000_000).' megapixels). Please resize it below '.self::MAX_MEGAPIXELS.' megapixels and try again.';
    }

    /**
     * @return array{0: string, 1: string} encoded bytes and file extension
     */
    private function encodeUnderCap(GdImage $source, ImageSlot $slot): array
    {
        $useWebp = function_exists('imagewebp') && (gd_info()['WebP Support'] ?? false);
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, $slot->maxWidth() / $width, $slot->maxHeight() / $height);

        while (true) {
            $canvas = $this->resized($source, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), $useWebp);

            for ($quality = self::START_QUALITY; $quality >= self::MIN_QUALITY; $quality -= self::QUALITY_STEP) {
                $bytes = $this->encode($canvas, $quality, $useWebp);

                if (strlen($bytes) <= $slot->maxBytes()) {
                    return [$bytes, $useWebp ? 'webp' : 'jpg'];
                }
            }

            // Still too heavy at the lowest acceptable quality: give up some pixels instead.
            $scale *= 0.85;
        }
    }

    private function resized(GdImage $source, int $width, int $height, bool $keepAlpha): GdImage
    {
        $canvas = imagecreatetruecolor($width, $height);

        if ($keepAlpha) {
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        } else {
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        }

        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

        return $canvas;
    }

    private function encode(GdImage $canvas, int $quality, bool $useWebp): string
    {
        ob_start();
        $useWebp ? imagewebp($canvas, null, $quality) : imagejpeg($canvas, null, $quality);

        return (string) ob_get_clean();
    }

    /**
     * Phone cameras store rotation as EXIF metadata, which re-encoding would drop.
     */
    private function orientUpright(GdImage $image, string $path): GdImage
    {
        $orientation = function_exists('exif_read_data') ? (@exif_read_data($path)['Orientation'] ?? 1) : 1;

        $rotated = match ((int) $orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    private function raiseMemoryLimit(): void
    {
        $current = ini_get('memory_limit');

        if ($current === '-1' || $current === false) {
            return;
        }

        if ($this->toBytes($current) < 256 * 1024 * 1024) {
            @ini_set('memory_limit', '256M');
        }
    }

    private function toBytes(string $value): int
    {
        $number = (int) $value;

        return match (strtolower(substr(trim($value), -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function isSvg(UploadedFile $file): bool
    {
        return strtolower($file->getClientOriginalExtension()) === 'svg'
            || in_array($file->getMimeType(), ['image/svg+xml', 'image/svg'], true);
    }

    private function svgProblem(UploadedFile $file, ImageSlot $slot): ?string
    {
        if (! $slot->allowsSvg()) {
            return self::UNSUPPORTED_MESSAGE;
        }

        if ((int) $file->getSize() > $slot->maxBytes()) {
            return 'SVG files cannot be shrunk automatically. Please upload one under '.$slot->maxKilobytes().' KB.';
        }

        return null;
    }

    private function storeSvg(UploadedFile $file, ImageSlot $slot): string
    {
        if (($problem = $this->svgProblem($file, $slot)) !== null) {
            throw new ImageShrinkException($problem);
        }

        $path = $slot->directory().'/'.Str::ulid()->toBase32().'.svg';
        Storage::disk(self::DISK)->put($path, (string) file_get_contents($file->getRealPath()));

        return $path;
    }
}
