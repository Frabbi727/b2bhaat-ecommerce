<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Resources\SellerProfiles\Pages\ViewSellerProfile;
use App\Filament\Admin\Resources\SellerProfiles\SellerProfileResource;
use App\Models\SellerProfile;
use Filament\Pages\Page;

/**
 * Old per-seller money page. The money history now lives on the seller details page, so old links and bookmarks
 * land on its Money history tab. Applicants have no details page and go to their profile form instead.
 */
class SellerMoneyPage extends Page
{
    protected static ?string $slug = 'sellers/{seller}/money';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return (bool) ($user && in_array($user->role?->slug, ['super_admin', 'admin'], true));
    }

    public function mount(int|string $seller): void
    {
        $profile = SellerProfile::query()->where('user_id', $seller)->first();
        abort_if($profile === null, 404);

        if (! $profile->is_approved) {
            $this->redirect(SellerProfileResource::getUrl('edit', ['record' => $profile]));

            return;
        }

        $tab = ViewSellerProfile::moneyHistoryTabKey();

        $this->redirect(SellerProfileResource::getUrl('view', ['record' => $profile] + ($tab === null ? [] : ['relation' => $tab])));
    }
}
