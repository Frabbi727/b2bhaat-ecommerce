<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SellerProfiles\Widgets;

use App\Services\Sellers\SellerOverview;
use Filament\Widgets\ChartWidget;
use Livewire\Attributes\Locked;

/**
 * Orders (bars) and net commission (line) for one seller, per day for ranges up to 31 days and per week beyond.
 * The Overview tab remounts it with a new key whenever the range changes.
 */
class SellerTrendChart extends ChartWidget
{
    #[Locked]
    public int $sellerId;

    #[Locked]
    public string $from;

    #[Locked]
    public string $to;

    protected ?string $heading = 'Orders and commission';

    protected ?string $maxHeight = '260px';

    protected int|string|array $columnSpan = 'full';

    public function getDescription(): ?string
    {
        return $this->trend()['bucket'] === 'week'
            ? 'Per week. Commission is net of refunds, dated by delivery.'
            : 'Per day. Commission is net of refunds, dated by delivery.';
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $trend = $this->trend();

        return [
            'datasets' => [
                [
                    'label' => 'Orders',
                    'data' => $trend['orders'],
                    'backgroundColor' => 'rgba(79, 70, 229, 0.35)',
                    'borderColor' => '#4f46e5',
                    'yAxisID' => 'y',
                    'order' => 2,
                ],
                [
                    'type' => 'line',
                    'label' => 'Commission (৳)',
                    'data' => $trend['commission'],
                    'borderColor' => '#d97706',
                    'backgroundColor' => '#d97706',
                    'tension' => 0.3,
                    'yAxisID' => 'commission',
                    'order' => 1,
                ],
            ],
            'labels' => $trend['labels'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return [
            'scales' => [
                'y' => ['beginAtZero' => true, 'position' => 'left', 'ticks' => ['precision' => 0], 'title' => ['display' => true, 'text' => 'Orders']],
                'commission' => ['beginAtZero' => true, 'position' => 'right', 'grid' => ['drawOnChartArea' => false], 'title' => ['display' => true, 'text' => 'Commission (৳)']],
            ],
        ];
    }

    /**
     * @return array{bucket: 'day'|'week', labels: list<string>, orders: list<int>, commission: list<float>}
     */
    private function trend(): array
    {
        return once(fn (): array => app(SellerOverview::class)->trend($this->sellerId, $this->from, $this->to));
    }
}
