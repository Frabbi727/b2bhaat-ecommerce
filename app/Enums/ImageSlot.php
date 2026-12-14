<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The one place that sets how big each kind of uploaded image may be and where it is stored.
 * Change a cap or box here and every form using that slot follows.
 */
enum ImageSlot: string
{
    case ProductPhoto = 'product_photo';
    case CategoryIcon = 'category_icon';
    case CategoryBanner = 'category_banner';
    case BrandLogo = 'brand_logo';
    case StoreLogo = 'store_logo';
    case BannerDesktop = 'banner_desktop';
    case BannerMobile = 'banner_mobile';
    case FlashSaleBanner = 'flash_sale_banner';

    public function maxKilobytes(): int
    {
        return match ($this) {
            self::BannerDesktop, self::BannerMobile, self::FlashSaleBanner, self::CategoryBanner => 500,
            default => 120,
        };
    }

    public function maxBytes(): int
    {
        return $this->maxKilobytes() * 1024;
    }

    /**
     * Images are scaled down (never up) to fit inside this box.
     */
    public function maxWidth(): int
    {
        return match ($this) {
            self::ProductPhoto => 1000,
            self::CategoryIcon => 800,
            self::CategoryBanner => 1600,
            self::BrandLogo, self::StoreLogo => 512,
            self::BannerDesktop, self::FlashSaleBanner => 1920,
            self::BannerMobile => 1080,
        };
    }

    public function maxHeight(): int
    {
        return match ($this) {
            self::BannerMobile => 1920,
            default => $this->maxWidth(),
        };
    }

    public function directory(): string
    {
        return match ($this) {
            self::ProductPhoto => 'products',
            self::CategoryIcon, self::CategoryBanner => 'categories',
            self::BrandLogo => 'brands',
            self::StoreLogo => 'brand',
            self::BannerDesktop, self::BannerMobile => 'banners',
            self::FlashSaleBanner => 'flash-sales',
        };
    }

    /**
     * SVG cannot be shrunk, so it is only accepted where a vector logo makes sense.
     */
    public function allowsSvg(): bool
    {
        return $this === self::StoreLogo;
    }
}
