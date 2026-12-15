<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Logistics\SelfDeliveryResolutionService;
use Illuminate\Console\Command;

/**
 * Self-delivered parcels the seller never confirmed with the code: ask the buyer whether it arrived, then count the
 * silent ones as delivered (charging the seller the commission). Parcels with a request waiting for admin are skipped.
 */
class CloseSilentSelfDeliveriesCommand extends Command
{
    protected $signature = 'orders:close-silent-self-deliveries';

    protected $description = 'Remind buyers about unconfirmed self-delivered parcels and close the ones past their deadline as delivered';

    public function handle(SelfDeliveryResolutionService $resolution): int
    {
        $result = $resolution->run();

        $this->info("Reminded {$result['reminded']}, closed {$result['closed']}, failed {$result['failed']}.");

        return self::SUCCESS;
    }
}
