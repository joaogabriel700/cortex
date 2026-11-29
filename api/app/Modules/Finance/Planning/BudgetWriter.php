<?php

namespace App\Modules\Finance\Planning;

use App\Modules\Finance\Support\IdentityWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The budget of a category in a month: one for each user, category, month and currency. */
class BudgetWriter extends IdentityWriter
{
    public static function id(string $userId, string $categoryId, string $month, string $currency): string
    {
        return self::uuid5("budget|{$userId}|{$categoryId}|{$month}|{$currency}");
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

    protected function identity(): array
    {
        return ['category_id', 'month', 'currency'];
    }

    protected function identityName(string $userId, array $data): string
    {
        return "budget|{$userId}|{$data['category_id']}|{$data['month']}|{$data['currency']}";
    }

    protected function normalize(array $data): array
    {
        $data['category_id'] = strtolower($data['category_id']);

        return $data;
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        $this->checkIdentity($data, $current);

        if (! DB::table('categories')->where('user_id', $userId)->where('id', $data['category_id'])->whereNull('deleted_at')->exists()) {
            throw new ProblemException('invalid_reference', 422);
        }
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
