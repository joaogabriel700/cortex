<?php

namespace App\Modules\Finance\Investments;

use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use Illuminate\Support\Facades\DB;

/** Investment products (decision 8). They are archived, not deleted. */
class ProductWriter extends RecordWriter
{
    public const TYPES = ['fixed_income', 'treasury', 'fund', 'stock', 'savings_box', 'pension', 'crypto', 'other'];

    protected function table(): string
    {
        return 'investment_products';
    }

    protected function rules(?object $current): array
    {
        $cents = fn (int $min) => fn (mixed $v): ?string => Values::integer($min, 9007199254740991)($v);

        return [
            'name' => Values::text(80),
            'institution' => Values::text(80, nullable: true),
            'type' => Values::oneOf(self::TYPES),
            'currency' => fn (mixed $v): ?string => is_string($v) && preg_match('/^[A-Z]{3}$/D', $v) === 1
                && DB::table('currencies')->where('code', $v)->exists() ? null : 'currency',
            'opening_balance_cents' => $cents(0),
            'opening_date' => fn (mixed $v): ?string => $v === null ? null : Values::date()($v),
            'goal_amount_cents' => fn (mixed $v): ?string => $v === null ? null : $cents(1)($v),
            'goal_target_date' => fn (mixed $v): ?string => $v === null ? null : Values::date()($v),
            'archived_at' => Values::nullableInstant(),
        ];
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        $errors = [];

        if ($data['opening_balance_cents'] > 0 && $data['opening_date'] === null) {
            $errors[] = ['opening_date', 'required'];
        }

        if ($data['goal_target_date'] !== null && $data['goal_amount_cents'] === null) {
            $errors[] = ['goal_amount_cents', 'required'];
        }

        if ($errors !== []) {
            throw Fields::failure($errors);
        }
    }

    public function toArray(object $row): array
    {
        $cents = fn (mixed $v) => $v === null ? null : (int) $v;

        return $this->syncColumns($row) + [
            'name' => $row->name,
            'institution' => $row->institution,
            'type' => $row->type,
            'currency' => $row->currency,
            'opening_balance_cents' => (int) $row->opening_balance_cents,
            'opening_date' => $row->opening_date,
            'goal_amount_cents' => $cents($row->goal_amount_cents),
            'goal_target_date' => $row->goal_target_date,
            'archived_at' => Values::instant($row->archived_at),
        ];
    }
}
