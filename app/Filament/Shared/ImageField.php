<?php

declare(strict_types=1);

namespace App\Filament\Shared;

use App\Enums\ImageSlot;
use App\Services\Media\ImageShrinker;
use App\Services\Media\ImageShrinkException;
use App\Services\Media\StoredImageCleaner;
use Closure;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The one image input used by every form: the user either uploads a file (shrunk by {@see ImageShrinker}
 * to the slot's cap) or pastes a link. Both end up in the same column — a disk path or a URL.
 */
class ImageField
{
    public const string UPLOAD = 'upload';

    public const string LINK = 'link';

    public static function make(
        string $name,
        ImageSlot $slot,
        string|Closure $label,
        bool $required = false,
        string|Closure|null $helperText = null,
        bool|Closure $disabled = false,
    ): Group {
        $source = $name.'_source';
        $link = $name.'_link';

        return Group::make([
            ToggleButtons::make($source)
                ->label($label)
                ->options([self::UPLOAD => 'Upload', self::LINK => 'Link'])
                ->inline()
                ->grouped()
                ->default(self::UPLOAD)
                ->live()
                ->dehydrated(false)
                ->disabled($disabled)
                ->afterStateHydrated(fn (ToggleButtons $component, Get $get) => $component->state(
                    self::isLink(self::currentValue($get($name))) ? self::LINK : self::UPLOAD,
                )),

            self::upload($name, $slot, $source, $required, $helperText, $disabled),

            TextInput::make($link)
                ->hiddenLabel()
                ->placeholder('https://…')
                ->url()
                ->rule('url:http,https')
                ->maxLength(2048)
                ->dehydrated(false)
                ->disabled($disabled)
                ->required(fn (Get $get): bool => $required && $get($source) === self::LINK)
                ->visible(fn (Get $get): bool => $get($source) === self::LINK)
                ->helperText('Linked images are shown as-is and never stored on this server.')
                ->afterStateHydrated(function (TextInput $component, Get $get) use ($name): void {
                    $value = self::currentValue($get($name));
                    $component->state(self::isLink($value) ? $value : null);
                }),
        ]);
    }

    public static function isLink(?string $value): bool
    {
        return $value !== null && filter_var($value, FILTER_VALIDATE_URL) !== false;
    }

    private static function upload(string $name, ImageSlot $slot, string $source, bool $required, string|Closure|null $helperText, bool|Closure $disabled): FileUpload
    {
        $types = ['image/jpeg', 'image/png', 'image/webp', ...($slot->allowsSvg() ? ['image/svg+xml'] : [])];

        return FileUpload::make($name)
            ->hiddenLabel()
            ->image()
            ->disk(ImageShrinker::DISK)
            ->directory($slot->directory())
            ->visibility('public')
            ->acceptedFileTypes($types)
            // The raw upload may be big; it is shrunk to the slot's cap before it is stored.
            ->maxSize(10240)
            ->imageResizeMode('contain')
            ->imageResizeTargetWidth((string) $slot->maxWidth())
            ->imageResizeTargetHeight((string) $slot->maxHeight())
            ->imageResizeUpscale(false)
            ->imagePreviewHeight('160')
            ->fetchFileInformation(false)
            ->disabled($disabled)
            ->helperText($helperText ?? 'Large photos are shrunk automatically to '.$slot->maxKilobytes().' KB.')
            ->required(fn (Get $get): bool => $required && $get($source) !== self::LINK)
            ->visible(fn (Get $get): bool => $get($source) !== self::LINK)
            // Hidden while "Link" is chosen, but it still owns the column and writes the link into it.
            ->dehydratedWhenHidden()
            ->dehydrateStateUsing(fn (mixed $state, Get $get): ?string => $get($source) === self::LINK
                ? (filled($get($name.'_link')) ? trim((string) $get($name.'_link')) : null)
                : (is_array($state) ? (array_values($state)[0] ?? null) : $state))
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($slot): void {
                if ($value instanceof UploadedFile && ($problem = app(ImageShrinker::class)->problemWith($value, $slot)) !== null) {
                    $fail($problem);
                }
            })
            ->saveUploadedFileUsing(function (FileUpload $component, TemporaryUploadedFile $file, Get $get) use ($slot, $source): ?string {
                if ($get($source) === self::LINK) {
                    return null;
                }

                try {
                    return app(ImageShrinker::class)->store($file, $slot);
                } catch (ImageShrinkException $exception) {
                    throw ValidationException::withMessages([$component->getStatePath() => $exception->getMessage()]);
                }
            })
            ->getUploadedFileUsing(fn (FileUpload $component, string $file, string|array|null $storedFileNames): ?array => self::isLink($file)
                ? ['name' => basename((string) parse_url($file, PHP_URL_PATH)) ?: 'image', 'size' => 0, 'type' => null, 'url' => $file]
                : $component->getUploadedFile($file, $storedFileNames));
    }

    /**
     * How many stored (uploaded) images a save of this raw form data would replace or clear.
     *
     * @param  array<string, mixed>  $data  The form's raw Livewire state.
     * @param  array<string, ?string>  $saved  Column => value currently saved.
     */
    public static function countStoredImagesRemoved(array $data, array $saved): int
    {
        return collect($saved)
            ->filter(function (?string $savedValue, string $name) use ($data): bool {
                if (! StoredImageCleaner::isStoredFile($savedValue)) {
                    return false;
                }

                $next = ($data[$name.'_source'] ?? null) === self::LINK
                    ? trim((string) ($data[$name.'_link'] ?? ''))
                    : (is_array($data[$name] ?? null) ? (array_values($data[$name])[0] ?? null) : ($data[$name] ?? null));

                return $next !== $savedValue;
            })
            ->count();
    }

    private static function currentValue(mixed $state): ?string
    {
        if (is_array($state)) {
            $state = array_values($state)[0] ?? null;
        }

        return is_string($state) && $state !== '' ? $state : null;
    }
}
