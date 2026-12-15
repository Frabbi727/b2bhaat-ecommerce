<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SubOrder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Support\MixedOrderFixture;
use Tests\TestCase;

/**
 * Parcel recall: an admin flags a dispatched parcel as recalled and settlement waits until it comes back.
 */
class ParcelRecallTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);
        $this->seed(DemoCatalogSeeder::class);
        Queue::fake();
    }

    public function test_open_recall_is_detected_from_columns(): void
    {
        $order = MixedOrderFixture::create('cod', 'unpaid');
        $parcel = $order->subOrders->first();

        $this->assertFalse($parcel->hasOpenRecall());
        $this->assertSame(0, SubOrder::withOpenRecall()->count());

        $parcel->update(['recall_requested_at' => now()]);

        $this->assertTrue($parcel->fresh()->hasOpenRecall());
        $this->assertSame(1, SubOrder::withOpenRecall()->count());

        $parcel->update(['recall_closed_at' => now()]);

        $this->assertFalse($parcel->fresh()->hasOpenRecall());
        $this->assertSame(0, SubOrder::withOpenRecall()->count());
    }
}
