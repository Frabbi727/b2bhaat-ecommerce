<?php

declare(strict_types=1);

namespace App\Services\Sellers;

use App\Services\Accounting\SellerMoneyService;
use App\Services\Formatting\DisplayDate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The seller details Overview tab: orders and commission per day (per week for ranges over 31 days) and the top
 * products by value. Every figure is a SQL aggregate; commission comes from the journal, not from sub-orders.
 */
class SellerOverview
{
    public const DAILY_LIMIT_DAYS = 31;

    public function __construct(private readonly SellerMoneyService $money) {}

    /**
     * Orders (count of sub-orders created on the Dhaka day) and net commission (journal entry date) per bucket.
     *
     * @return array{bucket: 'day'|'week', labels: list<string>, orders: list<int>, commission: list<float>}
     */
    public function trend(int $sellerId, string $from, string $to): array
    {
        $start = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->startOfDay();
        $days = (int) $start->diffInDays($end) + 1;
        $bucket = $days > self::DAILY_LIMIT_DAYS ? 'week' : 'day';
        $size = $bucket === 'week' ? 7 : 1;

        $bucketCount = intdiv($days - 1, $size) + 1;
        $labels = [];
        for ($index = 0; $index < $bucketCount; $index++) {
            $labels[] = $start->copy()->addDays($index * $size)->format('j M');
        }

        $orders = array_fill(0, $bucketCount, 0);
        foreach ($this->ordersPerDay($sellerId, $from, $to) as $day => $count) {
            $orders[$this->bucketIndex($start, $day, $size)] += $count;
        }

        $commissionPoisha = array_fill(0, $bucketCount, 0);
        foreach ($this->commissionPerDay($sellerId, $from, $to) as $day => $poisha) {
            $commissionPoisha[$this->bucketIndex($start, $day, $size)] += $poisha;
        }

        return [
            'bucket' => $bucket,
            'labels' => $labels,
            'orders' => $orders,
            'commission' => array_map(fn (int $poisha): float => $poisha / 100.0, $commissionPoisha),
        ];
    }

    /**
     * The seller's best products by line value on sub-orders created in range.
     *
     * @return list<array{product_id: int, title: string, quantity: int, value: float}>
     */
    public function topProducts(int $sellerId, string $from, string $to, int $limit = 5): array
    {
        $query = DB::table('order_items')
            ->join('sub_orders', 'sub_orders.id', '=', 'order_items.sub_order_id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->where('sub_orders.seller_id', $sellerId);

        return DisplayDate::whereOnDays($query, 'sub_orders.created_at', $from, $to)
            ->groupBy('order_items.product_id', 'products.title')
            ->select('order_items.product_id', 'products.title')
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as quantity')
            ->selectRaw('COALESCE(SUM(order_items.total_price), 0) as value')
            ->orderByDesc('value')
            ->orderBy('order_items.product_id')
            ->limit($limit)
            ->get()
            ->map(fn (object $row): array => [
                'product_id' => (int) $row->product_id,
                'title' => (string) ($row->title ?? 'Deleted product'),
                'quantity' => (int) $row->quantity,
                'value' => round((float) $row->value, 2),
            ])
            ->all();
    }

    /**
     * @return array<string, int> Y-m-d Dhaka day => sub-orders created that day
     */
    private function ordersPerDay(int $sellerId, string $from, string $to): array
    {
        $day = $this->displayDayExpression('sub_orders.created_at');
        $query = DB::table('sub_orders')->where('sub_orders.seller_id', $sellerId);

        return DisplayDate::whereOnDays($query, 'sub_orders.created_at', $from, $to)
            ->selectRaw("{$day} as day, COUNT(*) as orders_count")
            ->groupByRaw($day)
            ->get()
            ->mapWithKeys(fn (object $row): array => [substr((string) $row->day, 0, 10) => (int) $row->orders_count])
            ->all();
    }

    /**
     * @return array<string, int> Y-m-d entry date => net commission in poisha
     */
    private function commissionPerDay(int $sellerId, string $from, string $to): array
    {
        $dayAfter = Carbon::parse($to)->addDay()->toDateString();

        return DB::query()
            ->fromSub($this->money->commissionLinesQuery($sellerId), 'commission_lines')
            ->where('commission_lines.entry_date', '>=', $from)
            ->where('commission_lines.entry_date', '<', $dayAfter)
            ->groupBy('commission_lines.entry_date')
            ->select('commission_lines.entry_date')
            ->selectRaw('COALESCE(SUM(commission_lines.amount), 0) as amount')
            ->get()
            ->reduce(function (array $days, object $row): array {
                $day = substr((string) $row->entry_date, 0, 10);
                $days[$day] = ($days[$day] ?? 0) + (int) round(((float) $row->amount) * 100);

                return $days;
            }, []);
    }

    private function bucketIndex(Carbon $start, string $day, int $size): int
    {
        return intdiv((int) $start->diffInDays(Carbon::parse($day)->startOfDay()), $size);
    }

    /**
     * The display-timezone calendar day of a stored UTC timestamp, per database driver. The offset is a whole number
     * of minutes from config, never user input.
     */
    private function displayDayExpression(string $column): string
    {
        $offsetMinutes = (int) Carbon::now(DisplayDate::timezone())->utcOffset() - (int) Carbon::now((string) config('app.timezone'))->utcOffset();

        return match (DB::connection()->getDriverName()) {
            'sqlite' => "date({$column}, '{$offsetMinutes} minutes')",
            'pgsql' => "DATE({$column} + INTERVAL '{$offsetMinutes} minutes')",
            default => "DATE(DATE_ADD({$column}, INTERVAL {$offsetMinutes} MINUTE))",
        };
    }
}
