<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SellerProfiles\RelationManagers;

use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\Concerns\IsSellerDetailsTab;
use App\Filament\Admin\Support\SellerDecisionActions;
use App\Models\SellerAdminNote;
use App\Models\SellerProfile;
use App\Models\SellerSuspensionEvent;
use App\Models\User;
use App\Services\Formatting\DisplayDate;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Everything written about the seller, newest first: admin notes, system notes, and suspensions and restores from
 * the suspension log that happened before system notes existed. Append-only: there is no edit or delete.
 *
 * Rows are a union (fixed literals only, no user input) wrapped as a sub-select named like the notes table. Keys
 * are spread so they never collide:
 * a note keeps 3 × its id, a suspension is 3 × event id + 1 and its restore 3 × event id + 2.
 *
 * A log row is shown only when it is older than the seller's first system note of the same kind (less a minute, as
 * the service writes the log row just before the note); from then on every suspension and restore has its own
 * note, so nothing shows twice.
 */
class NotesRelationManager extends RelationManager
{
    use IsSellerDetailsTab;

    public const KIND_LABELS = [
        SellerAdminNote::KIND_NOTE => 'Note',
        SellerAdminNote::KIND_SMS_REMINDER => 'Reminder SMS',
        SellerAdminNote::KIND_SUSPENDED => 'Suspended',
        SellerAdminNote::KIND_RESTORED => 'Restored',
        SellerAdminNote::KIND_BILL_PAID => 'Bill paid',
        SellerAdminNote::KIND_PAYMENT_REJECTED => 'Payment rejected',
        SellerAdminNote::KIND_PAYOUT_PAID => 'Payout paid',
        SellerAdminNote::KIND_PAYOUT_REJECTED => 'Payout rejected',
        SellerAdminNote::KIND_GRACE_EXTENDED => 'Grace extended',
    ];

    private const SOURCE_NOTE = 'note';

    private const SOURCE_LOG = 'suspension_log';

    private const NOTE_LAG_SECONDS = 60;

    protected static string $relationship = 'adminNotes';

    protected static ?string $title = 'Notes';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->noteRows())
            ->modelLabel('note')
            ->pluralModelLabel('notes')
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('created_at')
                    ->label('When')
                    ->formatStateUsing(fn (SellerAdminNote $record): string => DisplayDate::at($record->created_at))
                    ->sortable(),
                TextColumn::make('kind')
                    ->label('Kind')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::KIND_LABELS[$state] ?? 'Note')
                    ->color(fn (?string $state): string => match ($state) {
                        SellerAdminNote::KIND_SUSPENDED, SellerAdminNote::KIND_PAYMENT_REJECTED, SellerAdminNote::KIND_PAYOUT_REJECTED => 'danger',
                        SellerAdminNote::KIND_RESTORED, SellerAdminNote::KIND_BILL_PAID, SellerAdminNote::KIND_PAYOUT_PAID => 'success',
                        SellerAdminNote::KIND_SMS_REMINDER, SellerAdminNote::KIND_GRACE_EXTENDED => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('body')
                    ->label('What was written')
                    ->wrap(),
                TextColumn::make('author')
                    ->label('By')
                    ->state(fn (SellerAdminNote $record): string => self::authorOf($record)),
            ])
            ->filters([
                SelectFilter::make('author_id')
                    ->label('Author')
                    ->options(fn (): array => $this->authorOptions())
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'system' => $query->whereNull($query->qualifyColumn('author_id')),
                        default => $query->where($query->qualifyColumn('author_id'), (int) $data['value']),
                    }),
                SelectFilter::make('kind')
                    ->label('Kind')
                    ->options(self::KIND_LABELS)
                    ->query(fn (Builder $query, array $data): Builder => array_key_exists((string) ($data['value'] ?? ''), self::KIND_LABELS)
                        ? $query->where($query->qualifyColumn('kind'), $data['value'])
                        : $query),
            ])
            ->filtersFormColumns(2)
            ->headerActions([
                SellerDecisionActions::addNote()
                    ->record(fn (): Model => $this->getOwnerRecord())
                    ->after(fn () => $this->announceSellerDetailsUpdated()),
            ]);
    }

    /**
     * @return Builder<SellerAdminNote>
     */
    private function noteRows(): Builder
    {
        $sellerId = $this->sellerId();
        $cutoffs = $this->logCutoffs($sellerId);

        $notes = DB::table('seller_admin_notes')
            ->where('seller_id', $sellerId)
            ->selectRaw("id * 3 as id, seller_id, author_id, kind, body, created_at, '".self::SOURCE_NOTE."' as source, NULL as trigger_type");

        $suspended = DB::table('seller_suspension_events as events')
            ->where('events.seller_id', $sellerId)
            ->when($cutoffs[SellerAdminNote::KIND_SUSPENDED] ?? null, fn (QueryBuilder $query, string $cutoff): QueryBuilder => $query->where('events.suspended_at', '<', $cutoff))
            ->selectRaw("events.id * 3 + 1 as id, events.seller_id, events.action_by_user_id as author_id, '".SellerAdminNote::KIND_SUSPENDED."' as kind, COALESCE(events.reason, 'No reason recorded') as body, events.suspended_at as created_at, '".self::SOURCE_LOG."' as source, events.trigger_type");

        $restored = DB::table('seller_suspension_events as events')
            ->where('events.seller_id', $sellerId)
            ->whereNotNull('events.restored_at')
            ->when($cutoffs[SellerAdminNote::KIND_RESTORED] ?? null, fn (QueryBuilder $query, string $cutoff): QueryBuilder => $query->where('events.restored_at', '<', $cutoff))
            ->selectRaw("events.id * 3 + 2 as id, events.seller_id, NULL as author_id, '".SellerAdminNote::KIND_RESTORED."' as kind, 'Restored (from the suspension log)' as body, events.restored_at as created_at, '".self::SOURCE_LOG."' as source, events.trigger_type");

        $notesModel = new SellerAdminNote;

        return $notesModel->newQuery()
            ->fromSub($notes->unionAll($suspended)->unionAll($restored), $notesModel->getTable())
            ->with('author:id,name');
    }

    /**
     * Per kind (suspended / restored), the moment from which the seller's notes cover that kind: the earliest such
     * note less a minute, because the service writes the log row a moment before the note. Log rows before the
     * cutoff are shown; with no note of that kind yet, every log row is shown.
     *
     * @return array<string, string> kind => UTC timestamp (Y-m-d H:i:s)
     */
    private function logCutoffs(int $sellerId): array
    {
        return DB::table('seller_admin_notes')
            ->where('seller_id', $sellerId)
            ->whereIn('kind', [SellerAdminNote::KIND_SUSPENDED, SellerAdminNote::KIND_RESTORED])
            ->groupBy('kind')
            ->selectRaw('kind, MIN(created_at) as first_at')
            ->pluck('first_at', 'kind')
            ->map(fn (mixed $firstAt): string => Carbon::parse((string) $firstAt, (string) config('app.timezone'))->subSeconds(self::NOTE_LAG_SECONDS)->toDateTimeString())
            ->all();
    }

    private static function authorOf(SellerAdminNote $record): string
    {
        if ($record->author) {
            return $record->author->name;
        }

        $fromLog = $record->getAttribute('source') === self::SOURCE_LOG;

        return match (true) {
            ! $fromLog => 'System',
            $record->getAttribute('trigger_type') === SellerSuspensionEvent::TRIGGER_AUTOMATED_BILLING => 'System',
            default => 'Not recorded',
        };
    }

    /**
     * People who wrote on this seller, plus "System".
     *
     * @return array<int|string, string>
     */
    private function authorOptions(): array
    {
        $sellerId = $this->sellerId();

        $authorIds = DB::table('seller_admin_notes')->where('seller_id', $sellerId)->whereNotNull('author_id')->distinct()->pluck('author_id')
            ->merge(DB::table('seller_suspension_events')->where('seller_id', $sellerId)->whereNotNull('action_by_user_id')->distinct()->pluck('action_by_user_id'))
            ->unique()
            ->all();

        return User::query()->whereKey($authorIds)->orderBy('name')->pluck('name', 'id')->all() + ['system' => 'System'];
    }

    private function sellerId(): int
    {
        /** @var SellerProfile $profile */
        $profile = $this->getOwnerRecord();

        return (int) $profile->user_id;
    }
}
