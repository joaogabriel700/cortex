<?php

namespace App\Modules\Finance\Recurrences;

use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Recurring income, expense (from an account or on a card) and transfer (decision 12). Planned
 * investments are not accepted yet. Every write also writes the occurrences.
 */
class RecurrenceWriter extends RecordWriter
{
    public const KINDS = ['income', 'expense', 'transfer'];

    private const REFERENCES = ['account_id', 'counter_account_id', 'category_id', 'card_id'];

    public function __construct(private readonly OccurrenceGenerator $generator) {}

    protected function table(): string
    {
        return 'recurrences';
    }

    public function create(string $userId, array $input): array
    {
        [$row, $created] = parent::create($userId, $input);

        if ($created) {
            $today = OccurrenceGenerator::today($userId);
            // From the first day of this month: an old start date does not create a pile of late ones.
            $this->generator->ensure($row, $today, max($row->start_date, substr($today, 0, 8).'01'));
        }

        return [$row, $created];
    }

    public function update(string $userId, string $id, ?string $ifMatch, array $input): object
    {
        $row = parent::update($userId, $id, $ifMatch, $input);
        $this->generator->reconcile($row, OccurrenceGenerator::today($userId));

        return $row;
    }

    /**
     * Only a recurrence registered by mistake: nothing confirmed nor skipped. Otherwise it is
     * ended with end_date, which keeps the history.
     */
    protected function guardDelete(object $current): void
    {
        $used = DB::table('v_occurrence_status')->where('user_id', $current->user_id)
            ->where('recurrence_id', $current->id)->where('status', '<>', 'pending')->exists();

        if ($used) {
            throw new ProblemException('has_live_children', 409);
        }
    }

    /** Its pending occurrences go with it. */
    protected function writeChildren(string $userId, string $id, array $data, string $at): void
    {
        if (isset($data['deleted_at'])) {
            DB::table('recurrence_occurrences')->where('user_id', $userId)->where('recurrence_id', $id)->whereNull('deleted_at')
                ->update(['deleted_at' => $at, 'updated_at' => $at, 'last_device_id' => null]);
        }
    }

    protected function rules(?object $current): array
    {
        return [
            'kind' => Values::oneOf(self::KINDS),
            'description' => Values::freeText(200),
            'amount_cents' => Values::positiveCents(),
            'frequency' => Values::oneOf(['weekly', 'monthly', 'yearly']),
            'interval_count' => Values::integer(1, 60),
            'day_of_month' => fn (mixed $v): ?string => $v === null ? null : Values::integer(1, 31)($v),
            'start_date' => Values::date(),
            'end_date' => fn (mixed $v): ?string => $v === null ? null : Values::date()($v),
            'account_id' => Values::nullableUuid(),
            'counter_account_id' => Values::nullableUuid(),
            'category_id' => Values::nullableUuid(),
            'card_id' => Values::nullableUuid(),
            'investment_product_id' => Values::onlyNull(),
        ];
    }

    protected function normalize(array $data): array
    {
        foreach (self::REFERENCES as $field) {
            if (is_string($data[$field])) {
                $data[$field] = strtolower($data[$field]);
            }
        }

        return $data;
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        if ($current !== null && $data['kind'] !== $current->kind) {
            throw new ProblemException('identity_field_immutable', 422);
        }

        $transfer = $data['kind'] === 'transfer';
        $errors = [];

        if (($data['frequency'] === 'weekly') !== ($data['day_of_month'] === null)) {
            $errors[] = ['day_of_month', $data['frequency'] === 'weekly' ? 'prohibited' : 'required'];
        }

        if ($data['end_date'] !== null && $data['end_date'] < $data['start_date']) {
            $errors[] = ['end_date', 'out_of_range'];
        }

        // An expense comes from an account or goes on a card, never both.
        if ($data['card_id'] !== null && ($data['kind'] !== 'expense' || $data['account_id'] !== null)) {
            $errors[] = ['card_id', 'prohibited'];
        } elseif ($data['account_id'] === null && $data['card_id'] === null) {
            $errors[] = ['account_id', 'required'];
        }

        if ($transfer && $data['counter_account_id'] === null) {
            $errors[] = ['counter_account_id', 'required'];
        } elseif ($transfer && $data['counter_account_id'] === $data['account_id']) {
            $errors[] = ['counter_account_id', 'same_account'];
        } elseif (! $transfer && $data['counter_account_id'] !== null) {
            $errors[] = ['counter_account_id', 'prohibited'];
        }

        if ($transfer && $data['category_id'] !== null) {
            $errors[] = ['category_id', 'prohibited'];
        }

        if ($errors !== []) {
            throw Fields::failure($errors);
        }

        foreach (self::REFERENCES as $field) {
            if ($data[$field] === null) {
                continue;
            }

            $table = ['category_id' => 'categories', 'card_id' => 'credit_cards'][$field] ?? 'accounts';
            $query = DB::table($table)
                ->where('user_id', $userId)->where('id', $data[$field])->whereNull('deleted_at');

            // The same answer for a missing record and another user's.
            if (! $query->when($field === 'category_id', fn ($q) => $q->where('kind', $data['kind']))->exists()) {
                throw new ProblemException('invalid_reference', 422);
            }
        }
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'kind' => $row->kind,
            'description' => $row->description,
            'amount_cents' => (int) $row->amount_cents,
            'frequency' => $row->frequency,
            'interval_count' => (int) $row->interval_count,
            'day_of_month' => $row->day_of_month === null ? null : (int) $row->day_of_month,
            'start_date' => $row->start_date,
            'end_date' => $row->end_date,
            'account_id' => $row->account_id,
            'counter_account_id' => $row->counter_account_id,
            'category_id' => $row->category_id,
            'card_id' => $row->card_id,
            'investment_product_id' => $row->investment_product_id,
        ];
    }
}
