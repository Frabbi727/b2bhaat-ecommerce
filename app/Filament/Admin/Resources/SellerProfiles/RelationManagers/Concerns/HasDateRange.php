<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SellerProfiles\RelationManagers\Concerns;

use App\Filament\Admin\Support\DateRangeFilter;

/**
 * The date range for the seller details tabs that are not tables (Overview, Money history). Same presets and
 * validation as the tables' DateRangeFilter: custom dates that are not real Y-m-d dates fall back to this month.
 */
trait HasDateRange
{
    public string $preset = 'this_month';

    public ?string $from = null;

    public ?string $to = null;

    /**
     * @return array{0: string, 1: string}
     */
    public function resolvedRange(): array
    {
        return DateRangeFilter::resolve(['preset' => $this->preset, 'from' => $this->from, 'to' => $this->to]);
    }

    public function rangeLabel(): string
    {
        [$from, $to] = $this->resolvedRange();

        return DateRangeFilter::label($from, $to);
    }
}
