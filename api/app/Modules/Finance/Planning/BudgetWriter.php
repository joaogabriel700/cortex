<?php

namespace App\Modules\Finance\Planning;

use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * The budget of a category in a month. Its id comes from user, category, month and currency
 * (sync.md §6), so there is one row for them: removing it and setting it again revives it.
 */
class BudgetWriter extends RecordWriter
{
    private const ID_NAMESPACE = 'bea5d7e4-d920-42eb-a455-3d5ac8f6abca';

    public static function id(string $userId, string $categoryId, string $month, string $currency): string
    {
        return Uuid::uuid5(self::ID_NAMESPACE, "budget|{$userId}|{$categoryId}|{$month}|{$currency}")->toString();
    }

    protected function table(): string
    {
        return 'budgets';
    }

    protected function rules(?object $current): array
    {
        return [
            'category_id' => fn (mixed $v): ?string => is_string($v) && Str::isUuid($v) ? null : 'uuid',
            'month' => fn (mixed $v): ?string => Values::date()($v) ?? (str_ends_with($v, '-01') ? null : 'date'),
            'currency' => fn (mixed $v): ?string => is_string($v) && preg_match('/^[A-Z]{3}$/D', $v) === 1
                && DB::table('currencies')->where('code', $v)->exists() ? null : 'currency',
            'amount_cents' => Values::integer(0, 9007199254740991),
        ];
    }

    /** The id was checked against the fields before. */
    protected function checkId(string $id): void {}

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        if ($current !== null) {
            foreach (['category_id', 'month', 'currency'] as $field) {
                if ($data[$field] !== $current->{$field}) {
                    throw new ProblemException('identity_field_immutable', 422);
                }
            }
        }

        if (! DB::table('categories')->where('user_id', $userId)->where('id', $data['category_id'])->whereNull('deleted_at')->exists()) {
            throw new ProblemException('invalid_reference', 422);
        }
    }

    /**
     * Creates (If-None-Match "*") or changes (If-Match) the budget.
     *
     * @return array{0: object, 1: bool} the row and whether it was created now
     */
    public function put(string $userId, string $id, ?string $ifMatch, bool $onlyNew, array $input): array
    {
        if (! $onlyNew) {
            return [$this->update($userId, $id, $ifMatch, $input), false];
        }

        $data = Fields::check($input, $this->rules(null));
        $id = strtolower($id);

        if ($id !== self::id($userId, strtolower($data['category_id']), $data['month'], $data['currency'])) {
            throw new ProblemException('invalid_deterministic_id', 422);
        }

        $data['category_id'] = strtolower($data['category_id']);
        $this->lock($userId);
        $removed = $this->find($userId, $id, withDeleted: true);

        if ($removed !== null && $removed->deleted_at !== null) {
            $this->checkReferences($userId, $id, $data, null);
            $this->change($userId, $removed, $data + ['deleted_at' => null], $this->nextInstant($removed));

            return [$this->find($userId, $id), true];
        }

        return $this->create($userId, ['id' => $id] + $data);
    }

    /** Copies what the target month does not have yet; never overwrites. @return array{created: int, skipped: int} */
    public function copy(string $userId, string $from, string $to, string $currency): array
    {
        $this->lock($userId);
        $result = ['created' => 0, 'skipped' => 0];
        $source = DB::table('budgets')->where('user_id', $userId)->where('month', $from)->where('currency', $currency)
            ->whereNull('deleted_at')->get();

        foreach ($source as $budget) {
            $id = self::id($userId, $budget->category_id, $to, $currency);
            $existing = $this->find($userId, $id, withDeleted: true);

            if ($existing !== null && $existing->deleted_at === null) {
                $result['skipped']++;

                continue;
            }

            $this->put($userId, $id, null, true, [
                'category_id' => $budget->category_id, 'month' => $to, 'currency' => $currency,
                'amount_cents' => (int) $budget->amount_cents,
            ]);
            $result['created']++;
        }

        return $result;
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'category_id' => $row->category_id,
            'month' => $row->month,
            'currency' => $row->currency,
            'amount_cents' => (int) $row->amount_cents,
        ];
    }
}
