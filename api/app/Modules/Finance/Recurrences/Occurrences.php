<?php

namespace App\Modules\Finance\Recurrences;

use App\Modules\Finance\Cards\CardPurchaseWriter;
use App\Modules\Finance\Ledger\TransactionWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The occurrences with their derived status, and "confirm payment". */
class Occurrences
{
    public function __construct(
        private readonly TransactionWriter $transactions,
        private readonly CardPurchaseWriter $purchases,
    ) {}

    /** @return list<array<string, mixed>> */
    public function between(string $userId, string $from, string $to, ?string $status, ?string $recurrenceId): array
    {
        return $this->query($userId)
            ->whereBetween('o.due_on', [$from, $to])
            ->when($status !== null, fn (Builder $q) => $q->where('o.status', $status))
            ->when($recurrenceId !== null, fn (Builder $q) => $q->where('o.recurrence_id', $recurrenceId))
            ->orderBy('o.due_on')->orderBy('o.id')->get()
            ->map($this->toArray(...))->all();
    }

    /** Reschedules, changes the amount of that date, skips (skipped_at) or resumes (null). */
    public function update(string $userId, string $occurrenceId, ?string $ifMatch, array $input): array
    {
        $data = Fields::check($input, [
            'due_on' => Values::date(),
            'amount_cents' => Values::positiveCents(),
            'skipped_at' => Values::nullableInstant(),
        ]);

        if ($ifMatch === null || $ifMatch === '') {
            throw new ProblemException('precondition_required', 428);
        }

        $this->transactions->lock($userId);
        $find = fn () => $this->query($userId)->where('o.id', $occurrenceId)->first();
        $current = $find() ?? throw new ProblemException('not_found', 404);

        // The web server renames the ETag of a compressed response.
        if (preg_replace('/-(gzip|zstd|br)"$/D', '"', $ifMatch) !== '"'.$current->sync_version.'"') {
            throw new ProblemException('version_conflict', 412, ['current' => $this->toArray($current)]);
        }

        if ($current->status === 'confirmed') {
            throw new ProblemException('occurrence_already_confirmed', 409);
        }

        $now = CarbonImmutable::now('UTC');
        $after = CarbonImmutable::parse($current->updated_at)->utc()->addMicrosecond();

        DB::table('recurrence_occurrences')->where('user_id', $userId)->where('id', $current->id)->update($data + [
            // Later than the stored one and than the recurrence, so a generation never undoes it.
            'updated_at' => ($now->greaterThan($after) ? $now : $after)->format('Y-m-d H:i:s.uP'),
            'last_device_id' => null,
        ]);

        return $this->toArray($find());
    }

    /**
     * Creates the transaction of the occurrence, or a one installment purchase when it is on a card. Omitted fields come from the occurrence and its
     * recurrence; the date is today.
     *
     * @return array{0: array<string, mixed>, 1: bool} the answer and whether it was created now
     */
    public function confirm(string $userId, string $occurrenceId, array $input, bool $confirmPaid = false): array
    {
        $this->purchases->confirmPaid = $confirmPaid;
        $rules = [
            'record_id' => fn (mixed $v): ?string => is_string($v) && Str::isUuid($v) ? null : 'uuid',
            'occurred_on' => Values::date(),
            'amount_cents' => Values::positiveCents(),
            'account_id' => fn (mixed $v): ?string => is_string($v) && Str::isUuid($v) ? null : 'uuid',
            'category_id' => Values::nullableUuid(),
            'description' => Values::freeText(200),
            'counter_amount_cents' => Values::positiveCents(),
        ];
        Fields::check($input, array_intersect_key($rules, $input + ['record_id' => null]));
        $recordId = strtolower($input['record_id']);

        $this->transactions->lock($userId);
        $find = fn () => $this->query($userId)->where('o.id', $occurrenceId)->first();
        $occurrence = $find() ?? throw new ProblemException('not_found', 404);

        if ($occurrence->status === 'confirmed' && $occurrence->record_id !== $recordId) {
            throw new ProblemException('occurrence_already_confirmed', 409);
        }

        if ($occurrence->status === 'skipped') {
            throw new ProblemException('occurrence_skipped', 409);
        }

        if ($occurrence->card_id !== null) {
            $onlyForAccounts = array_keys(array_intersect_key($input, ['account_id' => 0, 'counter_amount_cents' => 0]));

            if ($onlyForAccounts !== []) {
                throw Fields::failure(array_map(fn (string $field) => [$field, 'prohibited'], $onlyForAccounts));
            }

            [, $created] = $this->purchases->createConfirmation($userId, $occurrence->id, [
                'id' => $recordId, 'card_id' => $occurrence->card_id, 'kind' => 'purchase',
                'category_id' => array_key_exists('category_id', $input) ? $input['category_id'] : $occurrence->category_id,
                'description' => $input['description'] ?? $occurrence->description,
                // A retry without a date keeps the stored one; a first confirmation is bought on the due date.
                'purchased_on' => $input['occurred_on'] ?? $occurrence->paid_on ?? min($occurrence->due_on, OccurrenceGenerator::today($userId)),
                'total_cents' => $input['amount_cents'] ?? (int) $occurrence->amount_cents,
                'installment_count' => 1, 'first_installment_number' => 1,
                'recurrence_occurrence_id' => $occurrence->id, 'plan_item_id' => null,
            ]);

            return [$this->answer($find(), 'card_purchase', $recordId), $created];
        }

        [, $created] = $this->transactions->createConfirmation($userId, $occurrence->id, [
            'id' => $recordId,
            'kind' => $occurrence->kind,
            // A retry without a date, even on another day, keeps the stored one.
            'occurred_on' => $input['occurred_on'] ?? $occurrence->paid_on ?? OccurrenceGenerator::today($userId),
            'amount_cents' => $input['amount_cents'] ?? (int) $occurrence->amount_cents,
            'description' => $input['description'] ?? $occurrence->description,
            'notes' => null,
            'account_id' => $input['account_id'] ?? $occurrence->account_id,
            'counter_account_id' => $occurrence->counter_account_id,
            'counter_amount_cents' => $input['counter_amount_cents'] ?? null,
            'category_id' => array_key_exists('category_id', $input) ? $input['category_id'] : $occurrence->category_id,
            'card_invoice_id' => null,
            'investment_product_id' => null,
            'recurrence_occurrence_id' => $occurrence->id,
            'plan_item_id' => null,
        ]);

        return [$this->answer($find(), 'transaction', $recordId), $created];
    }

    private function answer(object $occurrence, string $type, string $recordId): array
    {
        return ['occurrence' => $this->toArray($occurrence), 'record_type' => $type, 'record_id' => $recordId];
    }

    /** One statement: status, recurrence and payment come from the same view of the database. */
    private function query(string $userId): Builder
    {
        return DB::table('v_occurrence_status as o')
            ->join('recurrences as r', fn ($join) => $join->on('r.id', 'o.recurrence_id')->on('r.user_id', 'o.user_id'))
            ->leftJoin('transactions as t', fn ($join) => $join->on('t.recurrence_occurrence_id', 'o.id')
                ->on('t.user_id', 'o.user_id')->whereNull('t.deleted_at'))
            ->leftJoin('card_purchases as p', fn ($join) => $join->on('p.recurrence_occurrence_id', 'o.id')
                ->on('p.user_id', 'o.user_id')->whereNull('p.deleted_at'))
            ->where('o.user_id', $userId)->whereNull('r.deleted_at')
            ->select('o.*', 'r.description', 'r.kind', 'r.account_id', 'r.counter_account_id', 'r.category_id', 'r.card_id',
                'p.id as purchase_id', 'p.sync_version as purchase_version', 't.sync_version as transaction_version')
            ->selectRaw('coalesce(t.id, p.id) as record_id, coalesce(t.occurred_on, p.purchased_on) as paid_on, coalesce(t.amount_cents, p.total_cents) as paid_cents');
    }

    private function toArray(object $row): array
    {
        return [
            'id' => $row->id,
            'created_at' => Values::instant($row->created_at),
            'updated_at' => Values::instant($row->updated_at),
            'deleted_at' => null,
            'sync_version' => (int) $row->sync_version,
            'last_device_id' => $row->last_device_id,
            'recurrence_id' => $row->recurrence_id,
            'scheduled_on' => $row->scheduled_on,
            'due_on' => $row->due_on,
            'amount_cents' => (int) $row->amount_cents,
            'skipped_at' => Values::instant($row->skipped_at),
            'status' => $row->status,
            'description' => $row->description,
            'kind' => $row->kind,
            'account_id' => $row->account_id,
            'card_id' => $row->card_id,
            'record' => $row->record_id === null ? null : [
                'type' => $row->purchase_id === null ? 'transaction' : 'card_purchase', 'id' => $row->record_id,
                'paid_on' => $row->paid_on, 'amount_cents' => (int) $row->paid_cents,
            ],
        ];
    }
}
