<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SellerProfiles\RelationManagers\Concerns;

use App\Filament\Admin\Resources\SellerProfiles\Pages\ViewSellerProfile;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;

/**
 * A tab of the seller details page. Tabs open for admins on that page only, never on the Edit page (where
 * applications are reviewed), so their queries and row actions do not run there. A tab re-renders when the page
 * or another tab changes the seller, and tells the others when one of its own row actions does.
 */
trait IsSellerDetailsTab
{
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $pageClass === ViewSellerProfile::class
            && in_array(auth()->user()?->role?->slug, ['super_admin', 'admin'], true);
    }

    /**
     * Nothing to reload by hand: the owner record and the rows are read again on this render.
     */
    #[On(ViewSellerProfile::UPDATED_EVENT)]
    public function refreshSellerDetails(): void {}

    protected function announceSellerDetailsUpdated(): void
    {
        $this->dispatch(ViewSellerProfile::UPDATED_EVENT);
    }
}
