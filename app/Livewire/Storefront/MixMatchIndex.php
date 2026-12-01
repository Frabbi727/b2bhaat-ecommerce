<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Models\MixMatchOffer;
use App\Services\Cart\CartSessionService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.storefront')]
class MixMatchIndex extends Component
{
    public function render(CartSessionService $cart): View
    {
        $offers = MixMatchOffer::query()
            ->live()
            ->with(['tiers', 'category', 'seller.sellerProfile'])
            ->orderByDesc('id')
            ->get()
            ->map(function (MixMatchOffer $offer): ?array {
                $baseQuery = $offer->eligibleProductQuery()->listable();
                $totalProducts = (clone $baseQuery)->count();

                if ($totalProducts === 0) {
                    return null;
                }

                $previewProducts = (clone $baseQuery)
                    ->with(['primaryImage'])
                    ->orderBy('title')
                    ->take(4)
                    ->get();

                return [
                    'offer' => $offer,
                    'totalProducts' => $totalProducts,
                    'previewProducts' => $previewProducts,
                ];
            })
            ->filter()
            ->values();

        $cartGroupsByOffer = collect($cart->offerGroups())->keyBy('offer_id');

        return view('livewire.storefront.mix-match-index', [
            'offers' => $offers,
            'cartGroupsByOffer' => $cartGroupsByOffer,
        ]);
    }
}
