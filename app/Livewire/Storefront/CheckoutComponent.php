<?php

namespace App\Livewire\Storefront;

use App\Actions\Checkout\ResolveCheckoutCustomer;
use App\Events\Orders\OrderPlacedEvent;
use App\Exceptions\FlashSaleUnavailableException;
use App\Models\Coupon;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\SalesChannel;
use App\Models\User;
use App\Services\Accounting\EventPipeline\OrderPaymentJournalHandler;
use App\Services\Cart\CartSessionService;
use App\Services\Cart\CouponService;
use App\Services\Email\EmailRecipientResolver;
use App\Services\Escrow\EscrowLedgerService;
use App\Services\Formatting\Money;
use App\Services\Logistics\BangladeshDistricts;
use App\Services\Logistics\ShippingCalculatorService;
use App\Services\Orders\OrderSplitterService;
use App\Services\Settings\StoreConfigurationService;
use App\Services\Sms\OrderNotificationService;
use App\Services\Sms\OtpService;
use App\Services\Sms\Support\OtpMessages;
use App\Services\Sms\Support\PhoneNormalizer;
use DomainException;
use Exception;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.storefront')]
class CheckoutComponent extends Component
{
    public ?int $selectedAddressId = null;

    public bool $saveToAddressBook = false;

    public string $newAddressTitle = 'Office / Warehouse';

    public string $recipientName = '';

    public string $recipientPhone = '';

    public string $recipientEmail = '';

    public string $streetAddress = '';

    public string $city = 'Dhaka';

    public string $postalCode = '';

    public string $deliveryZone = 'inside_dhaka'; // one of ShippingCalculatorService::ZONES

    public ?int $selectedPaymentMethodId = null;

    public string $mfsSenderNumber = '';

    public string $mfsTransactionId = '';

    public string $checkoutCouponCode = '';

    /** Display only: the coupon used at Place order is read from the server-side cart (WA-CHK-01). */
    #[Locked]
    public ?array $appliedCoupon = null;

    /**
     * WA-CHK-03: one-time token for this checkout page. Two Place order requests from the same page carry the same
     * token, and only the first can claim it, so a double click or a resent request cannot place a second order.
     */
    #[Locked]
    public string $checkoutToken = '';

    public string $couponMessage = '';

    public string $couponError = '';

    public string $errorMessage = '';

    /** A shopper without an account confirms their phone with an SMS code before the order is placed. */
    public bool $awaitingPhoneCode = false;

    public string $phoneCode = '';

    public string $phoneCodeNotice = '';

    /** The phone the code was sent to is kept on the server, where the shopper cannot change it. */
    private const VERIFYING_PHONE_SESSION_KEY = 'checkout.verifying_phone';

    /** How long a claimed checkout token stays spent; covers a slow order plus any late duplicate of it. */
    private const ORDER_LOCK_SECONDS = 300;

    public static function orderLockKey(int $userId, string $checkoutToken): string
    {
        return "checkout:{$userId}:{$checkoutToken}";
    }

    public function mount(): void
    {
        $this->checkoutToken = Str::random(40);

        $cart = app(CartSessionService::class);
        if ($cart->getItemCount() === 0) {
            $this->redirectRoute('cart.index');

            return;
        }

        $user = Auth::user();
        if ($user) {
            $this->recipientName = $user->name;
            $this->recipientPhone = $user->phone ?? '';
            $this->mfsSenderNumber = $user->phone ?? '';

            $resolver = app(EmailRecipientResolver::class);
            if ($user->email && $resolver->isDeliverable($user->email)) {
                $this->recipientEmail = $user->email;
            }

            $defaultAddress = $user->addresses()->where('is_default', true)->first()
                ?? $user->addresses()->first();

            if ($defaultAddress) {
                $this->selectSavedAddress($defaultAddress->id);
            }
        }

        $defaultMethod = PaymentMethod::availableToBuyers()->where('slug', 'cod')->first()
            ?? PaymentMethod::availableToBuyers()->first();
        $this->selectedPaymentMethodId = $defaultMethod?->id;
        $this->appliedCoupon = $cart->getCoupon();
    }

    public function applyCheckoutCoupon(): void
    {
        $this->couponError = '';
        $this->couponMessage = '';

        $code = trim($this->checkoutCouponCode);
        if ($code === '') {
            $this->couponError = 'Please enter a coupon code.';

            return;
        }

        $cart = app(CartSessionService::class);
        $result = $cart->applyCoupon($code, Auth::id());

        if ($result['valid']) {
            $this->couponMessage = $result['message'];
            $this->checkoutCouponCode = '';
            $this->appliedCoupon = $result['coupon'] ? [
                'id' => $result['coupon']->id,
                'code' => $result['coupon']->code,
                'name' => $result['coupon']->name,
                'discount' => $result['discount'],
            ] : null;
        } else {
            $this->couponError = $result['message'] ?? 'Invalid coupon code.';
            $this->appliedCoupon = null;
        }
    }

    public function removeCheckoutCoupon(): void
    {
        $cart = app(CartSessionService::class);
        $cart->removeCoupon();
        $this->appliedCoupon = null;
        $this->couponMessage = '';
        $this->couponError = '';
    }

    public function selectSavedAddress(?int $addressId): void
    {
        $this->selectedAddressId = $addressId;

        if ($addressId && Auth::check()) {
            $addr = Auth::user()->addresses()->find($addressId);
            if ($addr) {
                $this->recipientName = $addr->recipient_name;
                $this->recipientPhone = $addr->recipient_phone;
                $this->streetAddress = $addr->street_address;
                $this->city = BangladeshDistricts::normalize($addr->city) ?? $addr->city;
                $this->postalCode = (string) $addr->postal_code;
                $this->deliveryZone = BangladeshDistricts::defaultZoneFor($this->city);
            }
        }
    }

    public function getShippingFee(): float
    {
        $cart = app(CartSessionService::class);
        $items = $cart->getItems();

        $calc = app(ShippingCalculatorService::class)->calculateShipping($items, $this->deliveryZone);

        return (float) $calc['total_shipping'];
    }

    public function getShippingBreakdown(): array
    {
        $cart = app(CartSessionService::class);
        $items = $cart->getItems();

        return app(ShippingCalculatorService::class)->calculateShipping($items, $this->deliveryZone);
    }

    public function updatedDeliveryZone(): void
    {
        if ($this->deliveryZone === 'inside_dhaka' && $this->city !== 'Dhaka') {
            $this->city = 'Dhaka';
        }
    }

    /**
     * Choosing a district pre-selects the delivery area it belongs to, so nobody outside Dhaka keeps the Dhaka rate.
     */
    public function updatedCity(): void
    {
        $district = BangladeshDistricts::normalize($this->city);
        if ($district === null) {
            return;
        }

        $this->city = $district;
        $this->deliveryZone = BangladeshDistricts::defaultZoneFor($district);
    }

    public function placeOrder(): void
    {
        // Pressing Enter in the code box submits the form: treat it as confirming the code
        if ($this->awaitingPhoneCode && ! Auth::check()) {
            $this->confirmPhoneCode();

            return;
        }

        $this->errorMessage = '';

        $this->validate([
            'recipientName' => 'required|string|min:3|max:255',
            'recipientPhone' => ['required', 'string', 'regex:/^(\+?8801|01)\d{7,9}$/'],
            'recipientEmail' => 'nullable|email|max:255',
            'streetAddress' => 'required|string|min:5',
            'city' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                if (BangladeshDistricts::normalize((string) $value) === null) {
                    $fail('Please choose your district from the list.');
                }
            }],
            'postalCode' => 'nullable|string|max:20',
            'deliveryZone' => ['required', Rule::in(ShippingCalculatorService::ZONES), function (string $attribute, mixed $value, \Closure $fail): void {
                $district = BangladeshDistricts::normalize($this->city);
                if ($district !== null && ! BangladeshDistricts::allowsZone($district, (string) $value)) {
                    $fail("This delivery area is not available for {$district}. Please choose \"Outside Dhaka\".");
                }
            }],
            'selectedPaymentMethodId' => ['required', Rule::exists('payment_methods', 'id')->where('is_active', true), function (string $attribute, mixed $value, \Closure $fail): void {
                if (! PaymentMethod::availableToBuyers()->whereKey($value)->exists()) {
                    $fail('This payment method is not available right now. Please choose another one.');
                }
            }],
        ], [
            'recipientPhone.regex' => 'Enter an 11-digit Bangladeshi mobile number, for example 01712345678.',
            'recipientName.min' => 'Enter the full name of the person receiving the parcel.',
            'recipientEmail.email' => 'Please enter a valid email address.',
            'streetAddress.min' => 'Add your house, road and area so the courier can find you.',
        ]);

        $this->city = (string) BangladeshDistricts::normalize($this->city);

        $paymentMethod = PaymentMethod::find($this->selectedPaymentMethodId);

        if ($paymentMethod && in_array($paymentMethod->slug, ['bkash', 'nagad'])) {
            $this->validate([
                'mfsSenderNumber' => ['required', 'string', 'regex:/^(\+?8801|01)\d{7,9}$/'],
                'mfsTransactionId' => 'required|string|min:6|max:40',
            ], [
                'mfsSenderNumber.required' => "Enter the {$paymentMethod->name} number you paid from.",
                'mfsSenderNumber.regex' => 'Enter an 11-digit mobile number, for example 01712345678.',
                'mfsTransactionId.required' => "Enter the transaction ID from your {$paymentMethod->name} confirmation SMS.",
            ]);

            // PAY-3: one TrxID pays for one order.
            if (Order::trxIdAlreadyUsed($paymentMethod->slug, $this->mfsTransactionId)) {
                $this->addError('mfsTransactionId', self::trxIdUsedMessage($paymentMethod->name));

                return;
            }
        }

        $cart = app(CartSessionService::class);
        $items = $cart->getItems();
        // WA-CHK-01: only the coupon stored in the server-side cart counts. It is read before anything below re-checks
        // (and could silently drop) it, and is checked again under a row lock when the order is written.
        $storedCouponId = $cart->storedCouponId();

        if (empty($items)) {
            $this->errorMessage = 'Your cart is empty.';

            return;
        }

        $priceChanges = $cart->refreshPricesWithChanges();
        if ($priceChanges !== []) {
            $this->errorMessage = self::priceChangeMessage($priceChanges);

            return;
        }
        $items = $cart->getItems();

        $config = app(StoreConfigurationService::class);

        // 1. Guest checkout policy safeguard
        if (! Auth::check() && ! $config->isGuestCheckoutAllowed()) {
            $this->errorMessage = 'Please sign in or create an account to place your order.';

            return;
        }

        // Wholesale MOQ is checked on each product lot (all variations together) — PRA-025
        $unavailableTitles = $cart->unavailableItemTitles();
        if ($unavailableTitles !== []) {
            $this->errorMessage = implode(', ', $unavailableTitles).' is no longer available. Please remove it from your cart to continue.';

            return;
        }

        $moqViolation = $cart->wholesaleMoqViolations()[0] ?? null;
        if ($moqViolation) {
            $this->errorMessage = "Wholesale minimum order quantity for {$moqViolation['title']} is {$moqViolation['moq']} (all variations together). Your cart has {$moqViolation['quantity']}.";

            return;
        }

        // 2. Minimum order amount safeguards
        $subtotal = $cart->getSubtotal();
        $isWholesale = collect($items)->contains(fn ($i) => ($i['sales_channel_id'] ?? null) === SalesChannel::where('slug', SalesChannel::WHOLESALE)->value('id'));
        $channel = $isWholesale ? 'wholesale' : 'retail';
        $minBasket = $config->getMinOrderAmount($channel);

        if ($subtotal < $minBasket) {
            $this->errorMessage = "Minimum order amount for {$channel} orders is ৳".number_format($minBasket, 0);

            return;
        }

        // 3. Cash on Delivery (COD) maximum order limit safeguard
        $shippingFee = $this->getShippingFee();
        $discountAmount = $cart->getDiscountAmount();
        $grandTotal = max(0.00, round($subtotal + $shippingFee - $discountAmount, 2));

        if ($paymentMethod && $paymentMethod->slug === 'cod' && $grandTotal > $config->getCodMaxLimit()) {
            $this->errorMessage = 'Cash on Delivery is only available for orders up to ৳'.number_format($config->getCodMaxLimit(), 0);

            return;
        }

        // 4. A shopper without an account confirms their phone by SMS code before anything is reserved
        if (! Auth::check()) {
            $this->sendPhoneCode();

            return;
        }

        // A page loaded before this token existed gets one now
        if ($this->checkoutToken === '') {
            $this->checkoutToken = Str::random(40);
        }

        $orderLock = Cache::lock(self::orderLockKey((int) Auth::id(), $this->checkoutToken), self::ORDER_LOCK_SECONDS);
        if (! $orderLock->get()) {
            $this->errorMessage = 'Your order is already being placed. Please wait a moment. If nothing happens within a minute, reload the page.';

            return;
        }
        $orderPlaced = false;

        try {
            $customer = Auth::user();

            $shippingFee = $this->getShippingFee();

            $cleanEmail = trim(strtolower($this->recipientEmail));

            $shippingAddressPayload = [
                'recipient_name' => $this->recipientName,
                'recipient_phone' => $this->recipientPhone,
                'recipient_email' => $cleanEmail !== '' ? $cleanEmail : null,
                'street_address' => $this->streetAddress,
                'city' => $this->city,
                'postal_code' => $this->postalCode,
                'delivery_zone' => $this->deliveryZone,
            ];

            if (Auth::check() && $cleanEmail !== '') {
                $authUser = Auth::user();
                $resolver = app(EmailRecipientResolver::class);
                if (! $resolver->isDeliverable($authUser->email)) {
                    if (! User::where('email', $cleanEmail)->where('id', '!=', $authUser->id)->exists()) {
                        $authUser->update(['email' => $cleanEmail]);
                    }
                }
            }

            if ($paymentMethod && in_array($paymentMethod->slug, ['bkash', 'nagad'])) {
                $shippingAddressPayload['mfs_gateway'] = $paymentMethod->slug;
                $shippingAddressPayload['mfs_sender_number'] = $this->mfsSenderNumber;
                $shippingAddressPayload['mfs_transaction_id'] = $this->mfsTransactionId;
            }

            $orderPayload = [
                'payment_method_id' => $this->selectedPaymentMethodId,
                'shipping_amount' => $shippingFee,
                'coupon_id' => null,
                'coupon_code' => null,
                'discount_amount' => 0.00,
                'shipping_address' => $shippingAddressPayload,
                'items' => array_values(array_map(function ($item) {
                    return [
                        'product_id' => $item['product_id'],
                        'variation_id' => $item['variation_id'],
                        'sales_channel_id' => $item['sales_channel_id'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'flash_sale_product_id' => $item['flash_sale_product_id'] ?? null,
                        'original_unit_price' => $item['original_unit_price'] ?? null,
                        'mix_match_offer_id' => $item['mix_match_offer_id'] ?? null,
                        'mix_match_percent' => $item['mix_match_percent'] ?? null,
                        'mix_match_tiers' => $item['mix_match_tiers'] ?? null,
                        'is_quoted' => (bool) ($item['is_quoted'] ?? false),
                        'rfq_id' => $item['rfq_id'] ?? null,
                    ];
                }, $items)),
            ];

            // ORD-3: the order, its payment status, the coupon use and the saved address commit together or not at all.
            $order = DB::transaction(function () use ($customer, $orderPayload, $paymentMethod, $storedCouponId, $subtotal, $cart): Order {
                // Lock, validate and price the same coupon row that is then redeemed, so its limits hold under concurrency
                $couponQuote = null;
                if ($storedCouponId !== null) {
                    try {
                        $couponQuote = app(CouponService::class)->lockForOrder($storedCouponId, $customer->id, $subtotal);
                    } catch (DomainException $e) {
                        $cart->removeCoupon();
                        $this->appliedCoupon = null;

                        throw $e;
                    }

                    $orderPayload['coupon_id'] = $couponQuote['coupon']->id;
                    $orderPayload['coupon_code'] = $couponQuote['coupon']->code;
                    $orderPayload['discount_amount'] = $couponQuote['discount'];
                }

                $splitter = app(OrderSplitterService::class);
                $order = $splitter->createAndSplitOrder($customer, $orderPayload);

                $escrowService = app(EscrowLedgerService::class);

                if ($paymentMethod && in_array($paymentMethod->slug, ['bkash', 'nagad'], true)) {
                    // Manual MFS: the TrxID is checked by an admin before anything is paid, held or shipped (PRA-006).
                    $order->update([
                        'payment_status_id' => PaymentStatus::where('slug', 'awaiting_verification')->firstOrFail()->id,
                        'order_status_id' => OrderStatus::where('slug', 'confirmed')->firstOrFail()->id,
                    ]);
                } elseif ($paymentMethod && $paymentMethod->slug === 'mock_gateway') {
                    $paidStatus = PaymentStatus::where('slug', 'paid')->firstOrFail();
                    $confirmedStatus = OrderStatus::where('slug', 'confirmed')->firstOrFail();

                    $order->update([
                        'payment_status_id' => $paidStatus->id,
                        'order_status_id' => $confirmedStatus->id,
                    ]);

                    foreach ($order->subOrders as $subOrder) {
                        $escrowService->holdInEscrow($subOrder);
                    }

                    // ACC-2: book the money exactly as a verified payment does
                    app(OrderPaymentJournalHandler::class)->recordPrepaidPayment($order);
                } elseif ($paymentMethod && $paymentMethod->slug === 'cod') {
                    $confirmedStatus = OrderStatus::where('slug', 'confirmed')->firstOrFail();
                    $order->update([
                        'order_status_id' => $confirmedStatus->id,
                    ]);
                }

                // ORD-3: the use is counted on the coupon row locked above, in the order's transaction
                if ($couponQuote !== null) {
                    try {
                        app(CouponService::class)->recordUsage($couponQuote['coupon'], $customer->id, $order->id, $couponQuote['discount']);
                    } catch (DomainException $e) {
                        $cart->removeCoupon();
                        $this->appliedCoupon = null;

                        throw $e;
                    }
                }

                // Save address to address book if requested by customer
                if ($this->saveToAddressBook && Auth::check()) {
                    CustomerAddress::create([
                        'user_id' => $customer->id,
                        'address_title' => $this->newAddressTitle ?: 'Consignment Address',
                        'recipient_name' => $this->recipientName,
                        'recipient_phone' => $this->recipientPhone,
                        'street_address' => $this->streetAddress,
                        'city' => $this->city,
                        'postal_code' => $this->postalCode,
                        'is_default' => $customer->addresses()->count() === 0,
                    ]);
                }

                return $order;
            });

            // Send transactional Order Confirmation SMS with tokenized invoice & tracking
            try {
                app(OrderNotificationService::class)->sendOrderConfirmation($order);
                // Mobile-wallet orders reach the seller only after the payment check (PaymentVerificationService::markVerified)
                if ($order->paymentStatus?->slug !== 'awaiting_verification') {
                    app(OrderNotificationService::class)->notifySellersOfNewOrder($order);
                }
            } catch (\Throwable $e) {
                Log::warning('Order SMS dispatch failure: '.$e->getMessage());
            }

            // Trigger OrderPlacedEvent for asynchronous email notification dispatching
            try {
                event(new OrderPlacedEvent($order));
            } catch (\Throwable $e) {
                Log::warning('Order email event dispatch failure: '.$e->getMessage());
            }

            $cart->clear();
            $orderPlaced = true;

            $this->redirectRoute('tracking.show', [
                'order' => $order->order_number,
                'phone' => $this->recipientPhone,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Two orders with the same TrxID at the same moment: the second one is refused (PAY-3).
            if (! str_contains($e->getMessage(), 'mfs_')) {
                throw $e;
            }
            $this->addError('mfsTransactionId', self::trxIdUsedMessage($paymentMethod?->name ?? 'bKash/Nagad'));
        } catch (FlashSaleUnavailableException $e) {
            $this->errorMessage = $e->getMessage();
            if ($e->saleEnded) {
                $cart->refreshPrices();
            }
        } catch (Exception $e) {
            $this->errorMessage = $e->getMessage();
        } finally {
            // A failed attempt gives the token back so the buyer can fix the problem and try again; a placed order keeps it spent
            if (! $orderPlaced) {
                $orderLock->release();
            }
        }
    }

    public function resendPhoneCode(): void
    {
        $this->sendPhoneCode();
    }

    public function changePhoneNumber(): void
    {
        $this->resetPhoneCodeStep();
    }

    /**
     * Check the SMS code, sign the shopper in to the account for that phone (made if new), then place the order.
     */
    public function confirmPhoneCode(): void
    {
        $this->errorMessage = '';
        $this->phoneCodeNotice = '';

        $this->validate(['phoneCode' => 'required|string|min:4|max:8'], ['phoneCode.required' => 'Enter the code we sent by SMS.']);

        $phone = (string) session(self::VERIFYING_PHONE_SESSION_KEY, '');
        if ($phone === '' || ! PhoneNormalizer::isValid($this->recipientPhone) || PhoneNormalizer::normalize($this->recipientPhone) !== $phone) {
            $this->resetPhoneCodeStep();
            $this->errorMessage = 'The phone number changed. Please press Place order again to get a code for the new number.';

            return;
        }

        $result = app(OtpService::class)->verify($phone, trim($this->phoneCode), 'checkout');
        if (! $result['success']) {
            $this->addError('phoneCode', OtpMessages::verifyFailure($result));

            return;
        }

        try {
            $customer = app(ResolveCheckoutCustomer::class)->forConfirmedPhone(trim($this->recipientName), $phone);
        } catch (DomainException $exception) {
            $this->resetPhoneCodeStep();
            $this->errorMessage = $exception->getMessage();

            return;
        }

        Auth::login($customer, true);
        if (request()->hasSession()) {
            request()->session()->regenerate();
        }

        $this->resetPhoneCodeStep();
        $this->placeOrder();
    }

    private function sendPhoneCode(): void
    {
        $phone = PhoneNormalizer::normalize($this->recipientPhone);

        try {
            app(ResolveCheckoutCustomer::class)->ensureMayConfirmByPhone($phone);
        } catch (DomainException $exception) {
            $this->errorMessage = $exception->getMessage();

            return;
        }

        $result = app(OtpService::class)->sendOtp($phone, 'checkout');
        if (! $result['success']) {
            $this->errorMessage = OtpMessages::sendFailure($result);

            return;
        }

        session()->put(self::VERIFYING_PHONE_SESSION_KEY, $phone);
        $this->awaitingPhoneCode = true;
        $this->phoneCode = '';
        $this->resetErrorBag('phoneCode');
        $this->phoneCodeNotice = "We sent a code by SMS to {$this->recipientPhone}. Enter it to place your order.";
    }

    private function resetPhoneCodeStep(): void
    {
        session()->forget(self::VERIFYING_PHONE_SESSION_KEY);
        $this->awaitingPhoneCode = false;
        $this->phoneCode = '';
        $this->phoneCodeNotice = '';
        $this->resetErrorBag('phoneCode');
    }

    /**
     * Roadmap 5.3: name each product with its old and new unit price. The reason stays neutral: a sale may have
     * ended, the seller may have changed the price, or the quantity moved the line into another price band.
     *
     * @param  list<array{title: string, old_price: float, new_price: float}>  $changes
     */
    public static function priceChangeMessage(array $changes): string
    {
        $described = implode(', ', array_map(
            fn (array $change): string => $change['title'].' '.Money::taka($change['old_price']).' → '.Money::taka($change['new_price']),
            $changes,
        ));

        return (count($changes) === 1 ? 'A price changed since you added it: ' : 'Some prices changed since you added them: ')
            .$described.'. Prices can change when a sale ends or the seller updates them. Please check your order and place it again.';
    }

    private static function trxIdUsedMessage(string $gatewayName): string
    {
        return "This TrxID has already been used for another order. Check the transaction ID in your {$gatewayName} confirmation SMS.";
    }

    public function render()
    {
        $cart = app(CartSessionService::class);
        $items = $cart->getItems();
        $subtotal = $cart->getSubtotal();
        $appliedCoupon = $cart->getCoupon();
        $discountAmount = $cart->getDiscountAmount();
        // 4.4: one product lookup for the selected zone and the other zones' prices
        $allZoneQuotes = app(ShippingCalculatorService::class)->calculateAllZones($items);
        $shippingBreakdown = $allZoneQuotes[$this->deliveryZone] ?? app(ShippingCalculatorService::class)->calculateShipping($items, $this->deliveryZone);
        $shippingFee = (float) $shippingBreakdown['total_shipping'];
        $grandTotal = max(0.00, round($subtotal + $shippingFee - $discountAmount, 2));
        $paymentMethods = PaymentMethod::availableToBuyers()->get();
        $zoneQuotes = array_map(fn (array $quote): float => (float) $quote['total_shipping'], $allZoneQuotes);
        $selectedMethod = PaymentMethod::find($this->selectedPaymentMethodId);
        $savedAddresses = Auth::check() ? Auth::user()->addresses()->latest()->get() : collect();

        return view('livewire.storefront.checkout-component', [
            'items' => $items,
            'subtotal' => $subtotal,
            'appliedCoupon' => $appliedCoupon,
            'discountAmount' => $discountAmount,
            'shippingFee' => $shippingFee,
            'shippingBreakdown' => $shippingBreakdown,
            'grandTotal' => $grandTotal,
            'paymentMethods' => $paymentMethods,
            'zoneQuotes' => $zoneQuotes,
            'selectedMethod' => $selectedMethod,
            'receivingNumber' => $selectedMethod ? PaymentMethod::receivingNumberFor($selectedMethod->slug) : null,
            'districts' => BangladeshDistricts::ALL,
            'guestCheckoutBlocked' => ! Auth::check() && ! app(StoreConfigurationService::class)->isGuestCheckoutAllowed(),
            'savedAddresses' => $savedAddresses,
        ]);
    }
}
