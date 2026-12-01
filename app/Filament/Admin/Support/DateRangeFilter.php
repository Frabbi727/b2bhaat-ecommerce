<?php

declare(strict_types=1);

namespace App\Filament\Admin\Support;

use App\Services\Formatting\DisplayDate;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * One date filter for the seller details tabs: Today, Last 7 days, This month, Last month or a custom range, in
 * Dhaka days. A column ending in `_at` is a stored UTC moment, so the picked days become exact UTC bounds; any other
 * column is a calendar date (such as a journal entry date) and is compared as Y-m-d.
 *
 * Custom dates must be real Y-m-d calendar dates before they reach SQL; anything else falls back to this month.
 */
class DateRangeFilter
{
    public const NAME = 'date_range';

    public const PRESETS = [
        'today' => 'Today',
        '7_days' => 'Last 7 days',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'custom' => 'Custom',
    ];

    public static function make(string $column, string $default = 'this_month'): Filter
    {
        return Filter::make(self::NAME)
            ->schema([
                Select::make('preset')
                    ->label('Dates')
                    ->options(self::PRESETS)
                    ->default($default)
                    ->selectablePlaceholder(false)
                    ->live(),
                DatePicker::make('from')
                    ->label('From')
                    ->visible(fn (Get $get): bool => $get('preset') === 'custom'),
                DatePicker::make('to')
                    ->label('To')
                    ->visible(fn (Get $get): bool => $get('preset') === 'custom'),
            ])
            ->columns(3)
            ->columnSpanFull()
            ->query(function (Builder $query, array $data) use ($column, $default): Builder {
                [$from, $to] = self::resolve($data, $default);
                $qualified = $query->qualifyColumn($column);

                if (str_ends_with($column, '_at')) {
                    return DisplayDate::whereOnDays($query, $qualified, $from, $to);
                }

                return $query->where($qualified, '>=', $from)->where($qualified, '<=', $to);
            })
            ->indicateUsing(function (array $data) use ($default): string {
                [$from, $to] = self::resolve($data, $default);

                return self::label($from, $to);
            });
    }

    /**
     * The picked range as inclusive Y-m-d dates in the display timezone. Reversed custom dates are swapped.
     *
     * @param  array{preset?: mixed, from?: mixed, to?: mixed}|null  $data
     * @return array{0: string, 1: string}
     */
    public static function resolve(?array $data, string $default = 'this_month'): array
    {
        $today = Carbon::now(DisplayDate::timezone())->startOfDay();
        $preset = $data['preset'] ?? null;
        $preset = is_string($preset) && array_key_exists($preset, self::PRESETS) ? $preset : $default;
        $thisMonth = [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()];

        return match ($preset) {
            'today' => [$today->toDateString(), $today->toDateString()],
            '7_days' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString()],
            'last_month' => [
                $today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(),
                $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString(),
            ],
            'custom' => self::customRange($data['from'] ?? null, $data['to'] ?? null) ?? $thisMonth,
            default => $thisMonth,
        };
    }

    public static function label(string $from, string $to): string
    {
        $start = Carbon::parse($from);

        return $from === $to
            ? $start->format('j M Y')
            : $start->format('j M').' – '.Carbon::parse($to)->format('j M Y');
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private static function customRange(mixed $from, mixed $to): ?array
    {
        $from = self::parseDate($from);
        $to = self::parseDate($to);

        if ($from === null || $to === null) {
            return null;
        }

        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    private static function parseDate(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year) ? $value : null;
    }
}
