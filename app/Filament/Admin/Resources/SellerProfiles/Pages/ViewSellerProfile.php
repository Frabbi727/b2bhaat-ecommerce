<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SellerProfiles\Pages;

use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\MoneyHistoryRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\NotesRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\SellerProfileResource;
use App\Filament\Admin\Support\SellerDecisionActions;
use App\Models\SellerAdminNote;
use App\Models\SellerProfile;
use App\Models\SubOrder;
use App\Services\Accounting\SellerMoneyService;
use App\Services\Monetization\SellerTermsSummary;
use App\Services\Sellers\SellerStatusLine;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Livewire\Attributes\On;

/**
 * One approved seller on one page: what is going on now, figures for a date range, and a decision panel to act on
 * the spot. Applicants still open the Edit page, where applications are reviewed.
 *
 * @property-read SellerProfile $record
 */
class ViewSellerProfile extends ViewRecord
{
    public const RANGE_PRESETS = [
        'today' => 'Today',
        '7_days' => 'Last 7 days',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'custom' => 'Custom',
    ];

    /**
     * Dispatched when a decision on the page or a row action in a tab changes the seller.
     */
    public const UPDATED_EVENT = 'seller-details-updated';

    protected static string $resource = SellerProfileResource::class;

    protected string $view = 'filament.admin.resources.seller-profiles.view-seller-profile';

    public string $rangePreset = 'this_month';

    public ?string $from = null;

    public ?string $to = null;

    /** @var array<string, mixed>|null */
    protected ?array $cachedSummary = null;

    /**
     * The decisions here move money and suspend stores, so only admins may open the page.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function canAccess(array $parameters = []): bool
    {
        return in_array(auth()->user()?->role?->slug, ['super_admin', 'admin'], true) && parent::canAccess($parameters);
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);

        if (! $this->getRecord()->isApproved()) {
            $this->redirect(EditSellerProfile::getUrl(['record' => $this->getRecord()]));
        }
    }

    protected function authorizeAccess(): void
    {
        abort_unless(static::canAccess(['record' => $this->getRecord()]), 403);

        parent::authorizeAccess();
    }

    public function getTitle(): string|Htmlable
    {
        return $this->getRecord()->store_name;
    }

    public function getSubheading(): ?string
    {
        $profile = $this->getRecord();
        $parts = ['Joined '.($profile->approved_at ?? $profile->created_at)?->timezone(config('app.display_timezone'))->format('j M Y')];

        $plan = $profile->user?->activeSellerSubscription?->plan?->name;
        $parts[] = $plan ? 'Plan: '.$plan : 'No plan';

        if ($profile->user) {
            $terms = app(SellerTermsSummary::class)->forSeller($profile->user);
            $parts[] = sprintf(
                'Commission %s retail, %s wholesale%s',
                SellerTermsSummary::formatRate($terms['retail_rate']),
                SellerTermsSummary::formatRate($terms['wholesale_rate']),
                $terms['custom_rate'] ? ' (custom rate)' : '',
            );
        }

        return implode(' · ', $parts);
    }

    /**
     * Tabs from later work are relation managers; there is no infolist or form on this page.
     */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getRelationManagersContentComponent(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->color('gray'),
            Action::make('changeCommissionRate')
                ->label('Change commission rate')
                ->icon(Heroicon::OutlinedReceiptPercent)
                ->color('gray')
                ->modalHeading('Change commission rate')
                ->modalDescription('Used when the seller has no plan. A plan or custom subscription rate takes priority.')
                ->modalSubmitActionLabel('Save rate')
                ->fillForm(fn (SellerProfile $record): array => ['commission_rate_percentage' => (float) $record->commission_rate_percentage])
                ->schema([
                    TextInput::make('commission_rate_percentage')
                        ->label('Marketplace commission')
                        ->suffix('%')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(50)
                        ->required(),
                ])
                ->action(function (SellerProfile $record, array $data): void {
                    $record->update(['commission_rate_percentage' => $data['commission_rate_percentage']]);

                    Notification::make()->title('Commission rate saved')->success()->send();
                }),
        ];
    }

    public function checkSubmittedPaymentAction(): Action
    {
        return $this->afterDecision(SellerDecisionActions::checkSubmittedPayment())
            ->label('Check payment proof')
            ->badge(fn (SellerProfile $record): int => SellerDecisionActions::submittedPayments($record)->count())
            ->button();
    }

    public function markBillPaidAction(): Action
    {
        return $this->afterDecision(SellerDecisionActions::markBillPaid())
            ->visible(fn (SellerProfile $record): bool => SellerDecisionActions::unpaidBillOptions($record) !== [])
            ->button();
    }

    public function extendGraceAction(): Action
    {
        return $this->afterDecision(SellerDecisionActions::extendGrace())->label('Extend grace')->button();
    }

    public function payOutAction(): Action
    {
        return $this->afterDecision(SellerDecisionActions::payOut())->label('Pay out')->button();
    }

    public function rejectPayoutAction(): Action
    {
        return $this->afterDecision(SellerDecisionActions::rejectPayout())->label('Reject payout')->button();
    }

    public function sendReminderAction(): Action
    {
        return $this->afterDecision(SellerDecisionActions::sendReminder())->label('Send reminder SMS')->button();
    }

    public function suspendAction(): Action
    {
        return $this->afterDecision(SellerDecisionActions::suspend())->label('Suspend seller')->button();
    }

    public function restoreAction(): Action
    {
        return $this->afterDecision(SellerDecisionActions::restore())->label('Restore seller')->button();
    }

    public function addNoteAction(): Action
    {
        return $this->afterDecision(SellerDecisionActions::addNote())->button();
    }

    /**
     * The services change the seller through their own copies of the records, so after a decision or a tab's row
     * action the page reads the seller and the balances again: status badge, status line and the panel's actions
     * show the new state in the same response.
     */
    #[On(self::UPDATED_EVENT)]
    public function refreshSellerDetails(): void
    {
        $this->getRecord()->refresh();
        $this->cachedSummary = null;
    }

    /**
     * Refreshes the page after the decision and tells the tabs to re-render.
     */
    private function afterDecision(Action $action): Action
    {
        return $action->after(function (): void {
            $this->refreshSellerDetails();
            $this->dispatch(self::UPDATED_EVENT);
        });
    }

    /**
     * Balances as of now, all time; read once per request.
     *
     * @return array<string, mixed>
     */
    public function getSummary(): array
    {
        return $this->cachedSummary ??= app(SellerMoneyService::class)->summary((int) $this->getRecord()->user_id);
    }

    /**
     * @return array{tone: 'calm'|'attention'|'danger', sentences: list<string>}
     */
    public function getStatusLine(): array
    {
        return SellerStatusLine::for($this->getRecord(), $this->getSummary());
    }

    /**
     * @return array{orders_count: int, orders_value: float, commission_net: float, commission_owed: float, commission_received: float, paid_to_them: float}
     */
    public function getPeriodFigures(): array
    {
        [$from, $to] = $this->resolvedRange();

        return app(SellerMoneyService::class)->periodFigures((int) $this->getRecord()->user_id, $from, $to);
    }

    /**
     * How this seller uses self-delivery, for the admin's judgement (no automatic penalties).
     *
     * @return array{delivered: int, open: int, auto_closed: int, refusals: int, refusals_approved: int, not_received: int, waiting: int, recent_refusals: int}
     */
    public function getSelfDeliveryRecord(): array
    {
        $parcels = SubOrder::where('seller_id', $this->getRecord()->user_id)->where('is_self_delivered', true);
        $withStatus = fn (array $slugs) => (clone $parcels)->whereHas('fulfillmentStatus', fn ($status) => $status->whereIn('slug', $slugs));
        $refusals = (clone $parcels)->where('delivery_request_type', SubOrder::REQUEST_SELLER_BUYER_REFUSED);

        return [
            'delivered' => $withStatus(['delivered'])->count(),
            'open' => $withStatus(SubOrder::OPEN_SELF_DELIVERY_STATUSES)->count(),
            'auto_closed' => (clone $parcels)->where('delivery_confirmed_by', SubOrder::CONFIRMED_BY_AUTO)->count(),
            'refusals' => (clone $refusals)->count(),
            'refusals_approved' => (clone $refusals)->where('delivery_request_decision', SubOrder::DECISION_APPROVED)->count(),
            'recent_refusals' => (clone $refusals)->where('delivery_request_at', '>=', now()->subDays(30))->count(),
            'not_received' => (clone $parcels)->where('delivery_request_type', SubOrder::REQUEST_BUYER_NOT_RECEIVED)->count(),
            'waiting' => (clone $parcels)->whereNotNull('delivery_request_type')->whereNull('delivery_request_decision')->count(),
        ];
    }

    /**
     * The chosen range as inclusive Y-m-d dates in the display timezone. Custom dates that are not real calendar
     * dates fall back to this month; reversed dates are swapped.
     *
     * @return array{0: string, 1: string}
     */
    public function resolvedRange(): array
    {
        $today = Carbon::now((string) config('app.display_timezone'))->startOfDay();

        return match ($this->rangePreset) {
            'today' => [$today->toDateString(), $today->toDateString()],
            '7_days' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString()],
            'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'custom' => $this->customRange() ?? [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()],
            default => [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()],
        };
    }

    public function rangeLabel(): string
    {
        [$from, $to] = $this->resolvedRange();

        $start = Carbon::parse($from);
        $end = Carbon::parse($to);

        return $from === $to ? $start->format('j M Y') : $start->format('j M').' – '.$end->format('j M Y');
    }

    /**
     * @return Collection<int, SellerAdminNote>
     */
    public function getLatestNotes(): Collection
    {
        return $this->getRecord()->adminNotes()->with('author:id,name')->limit(3)->get();
    }

    /**
     * The tab key of the Notes tab, for the decision panel's "All notes" link.
     */
    public function notesTabKey(): ?string
    {
        $key = array_search(NotesRelationManager::class, $this->getRelationManagers(), true);

        return $key === false ? null : (string) $key;
    }

    /**
     * The tab key of the Money history tab, for links that open the seller details page on that tab.
     */
    public static function moneyHistoryTabKey(): ?string
    {
        $key = array_search(MoneyHistoryRelationManager::class, SellerProfileResource::getRelations(), true);

        return $key === false ? null : (string) $key;
    }

    public function graceEndsOn(): ?string
    {
        if ($this->getRecord()->monetization_status !== 'grace_period') {
            return null;
        }

        $endsAt = $this->getRecord()->user?->activeSellerSubscription?->grace_period_ends_at;

        return $endsAt?->timezone(config('app.display_timezone'))->format('j M Y');
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function customRange(): ?array
    {
        $from = $this->parseDate($this->from);
        $to = $this->parseDate($this->to);

        if ($from === null || $to === null) {
            return null;
        }

        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    private function parseDate(?string $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year) ? $value : null;
    }
}
