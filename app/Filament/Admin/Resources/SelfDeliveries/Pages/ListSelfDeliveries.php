<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SelfDeliveries\Pages;

use App\Filament\Admin\Resources\SelfDeliveries\SelfDeliveryResource;
use App\Models\SubOrder;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListSelfDeliveries extends ListRecords
{
    protected static string $resource = SelfDeliveryResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'to_check' => Tab::make('To check')
                ->badge(fn (): int => SelfDeliveryResource::waitingRequestCount())
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->whereHas('fulfillmentStatus', fn (Builder $status) => $status->whereIn('slug', SubOrder::OPEN_SELF_DELIVERY_STATUSES))),
            'auto_closed' => Tab::make('Closed automatically')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->where('delivery_confirmed_by', SubOrder::CONFIRMED_BY_AUTO)
                    ->whereHas('fulfillmentStatus', fn (Builder $status) => $status->where('slug', 'delivered'))),
            'decided' => Tab::make('Decided by admin')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('delivery_request_decided_by')),
            'all' => Tab::make('All self-deliveries'),
        ];
    }
}
