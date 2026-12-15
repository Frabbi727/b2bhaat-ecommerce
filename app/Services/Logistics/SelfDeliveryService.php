<?php

namespace App\Services\Logistics;

use App\Models\FulfillmentStatus;
use App\Models\SellerInvoice;
use App\Models\SellerWallet;
use App\Models\SubOrder;
use App\Services\Settings\StoreConfigurationService;
use App\Services\Sms\OrderNotificationService;
use DomainException;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

class SelfDeliveryService
{
    public const MAX_HANDOVER_ATTEMPTS = 5;

    public const MAX_CODE_RESENDS = 3;

    public function __construct(
        protected CourierStatusService $courierStatusService
    ) {}

    /**
     * Dispatch package via factory direct fleet and issue a secure 6-digit handover OTP.
     */
    public function dispatchSelfDelivery(
        SubOrder $subOrder,
        string $hubLocation = 'Factory Dispatch Bay',
        ?string $driverContact = null,
        ?string $dispatchNote = null
    ): string {
        if ($subOrder->order?->paymentMethod?->slug === 'cod' && ($reason = $this->cashSelfDeliveryBlockReason($subOrder->seller_id))) {
            throw new DomainException($reason);
        }

        $statusSlug = FulfillmentStatus::where('slug', 'in_transit')->exists() ? 'in_transit' : 'shipped';

        $handoverCode = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        $trackingNumber = 'FD-'.strtoupper(Str::random(8));

        $description = $dispatchNote ?: 'Package is out for direct factory fleet delivery. Secure 6-digit handover verification code issued to recipient.';
        if ($driverContact) {
            $description .= " Fleet driver/rep contact: {$driverContact}.";
        }

        // Same status rules and lock as every other parcel move (ORD-2)
        $this->courierStatusService->handOver(
            $subOrder,
            $statusSlug,
            [
                'is_self_delivered' => true,
                'handover_code' => $handoverCode,
                'courier_name' => 'Factory Direct Fleet',
                'tracking_number' => $trackingNumber,
            ],
            'Dispatched via Factory Direct Fleet',
            $description,
            $hubLocation,
        );

        DB::afterCommit(fn () => $this->textHandoverCode($subOrder));

        return $handoverCode;
    }

    /**
     * Why a seller may not deliver a cash-on-delivery parcel themselves right now, or null when they may. A seller who
     * owes the platform keeps the buyer's cash, so the debt would grow: an unpaid commission bill (even with a payment
     * waiting for the admin's check) or a balance below the limit blocks it until paid. Courier stays available.
     */
    public function cashSelfDeliveryBlockReason(int $sellerId): ?string
    {
        $hasUnpaidBill = SellerInvoice::where('seller_id', $sellerId)
            ->where('invoice_type', SellerInvoice::TYPE_COD_COMMISSION_DEFICIT)
            ->where('status', SellerInvoice::STATUS_UNPAID)
            ->exists();
        if ($hasUnpaidBill) {
            return 'You have an unpaid commission bill. Pay it under Billing to deliver cash-on-delivery orders yourself; until then, ship them by courier.';
        }

        $maxOwed = app(StoreConfigurationService::class)->getSelfDeliveryMaxOwed();
        $balance = (float) (SellerWallet::where('seller_id', $sellerId)->value('available_balance') ?? 0);
        if ($maxOwed > 0 && $balance < -$maxOwed) {
            return 'You owe the platform BDT '.number_format(-$balance, 2).', more than the BDT '.number_format($maxOwed, 2).' limit. Pay it under Billing to deliver cash-on-delivery orders yourself; until then, ship them by courier.';
        }

        return null;
    }

    /**
     * Send the buyer their handover code again (lost SMS). Limited so the buyer's phone can't be flooded.
     *
     * @throws Exception when the parcel is not waiting for a handover or the limit is reached
     */
    public function resendHandoverCode(SubOrder $subOrder): void
    {
        if (! $subOrder->is_self_delivered || ! filled($subOrder->handover_code) || $subOrder->fulfillmentStatus?->slug === 'delivered') {
            throw new Exception('This parcel is not waiting for a delivery code.');
        }

        $limiterKey = 'handover-code-resend:'.$subOrder->id;
        if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_CODE_RESENDS)) {
            throw new Exception('The code was already sent '.self::MAX_CODE_RESENDS.' times in the last hour. Ask the buyer to open their tracking link, or try again later.');
        }

        RateLimiter::hit($limiterKey, 3600);

        if (! app(OrderNotificationService::class)->sendHandoverCode($subOrder->fresh() ?? $subOrder)) {
            throw new Exception('No valid phone number on this order, so the code could not be sent by SMS.');
        }
    }

    private function textHandoverCode(SubOrder $subOrder): void
    {
        try {
            app(OrderNotificationService::class)->sendHandoverCode($subOrder->fresh() ?? $subOrder);
        } catch (Throwable $exception) {
            Log::warning('Handover code SMS not sent: '.$exception->getMessage(), ['sub_order_id' => $subOrder->id]);
        }
    }

    /**
     * The code as the buyer shared it, reduced to its digits: a copy from the tracking page brings spaces and line
     * breaks, a code read out may be split "473 333", and a Bangla keyboard types ০-৯.
     */
    public static function normalizeHandoverCode(string $inputCode): string
    {
        $westernDigits = strtr($inputCode, array_combine(
            ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
        ));

        return (string) preg_replace('/\D/', '', $westernDigits);
    }

    /**
     * Verify customer handover code upon physical receipt and mark delivered.
     *
     * @throws Exception
     */
    public function verifyAndConfirmHandover(SubOrder $subOrder, string $inputCode): void
    {
        if (! $subOrder->is_self_delivered) {
            throw new Exception('This package is not marked for Factory Direct self-delivery.');
        }

        if (! $subOrder->isOpenSelfDelivery()) {
            throw new Exception('This parcel is no longer waiting for delivery.');
        }

        // Brute-force guard: 5 wrong codes lock this consignment for an hour (final review C1)
        $limiterKey = 'handover-code:'.$subOrder->id;
        if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_HANDOVER_ATTEMPTS)) {
            throw new Exception('Too many wrong handover codes for this consignment. Try again later or contact support.');
        }

        if (! is_string($subOrder->handover_code) || ! hash_equals($subOrder->handover_code, self::normalizeHandoverCode($inputCode))) {
            RateLimiter::hit($limiterKey, 3600);

            throw new Exception('Invalid Handover Code. Please ask the recipient for the 6-digit verification code shown on their tracking page.');
        }

        RateLimiter::clear($limiterKey);

        // One unit: if settlement fails, the parcel must not look received
        DB::transaction(function () use ($subOrder): void {
            // The buyer gave the code: that settles any waiting request as delivered too
            $subOrder->update(array_merge([
                'handover_confirmed_at' => now(),
                'delivery_confirmed_by' => SubOrder::CONFIRMED_BY_CODE,
            ], $subOrder->hasWaitingDeliveryRequest() ? [
                'delivery_request_decision' => SubOrder::DECISION_CLOSED_BY_BUYER,
                'delivery_request_decided_at' => now(),
            ] : []));

            $this->courierStatusService->updateStatus(
                subOrder: $subOrder,
                statusSlug: 'delivered',
                hubLocation: 'Customer Destination',
                title: 'Delivered via Factory Fleet (Code Verified)',
                description: 'Package successfully delivered and confirmed using buyer 6-digit handover verification code.'
            );
        });
    }
}
