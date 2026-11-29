<?php

namespace App\Modules\Finance\Goals;

use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

class GoalWriter extends RecordWriter
{
    private const SOURCES = ['account_id' => 'accounts', 'investment_product_id' => 'investment_products'];

    protected function table(): string
    {
        return 'goals';
    }

    protected function rules(?object $current): array
    {
        $cents = fn (int $min) => Values::integer($min, 9007199254740991);

        return [
            'name' => Values::text(120),
            'unit_price_cents' => $cents(1),
            'quantity' => Values::integer(1, 9999),
            'saved_cents' => $cents(0),
            'currency' => fn (mixed $v): ?string => is_string($v) && preg_match('/^[A-Z]{3}$/D', $v) === 1
                && DB::table('currencies')->where('code', $v)->exists() ? null : 'currency',
            'priority' => Values::integer(1, 3),
            // Only web addresses: it becomes a link on the screen.
            'link' => fn (mixed $v): ?string => $v === null || (is_string($v) && mb_strlen($v) <= 500
                && preg_match('~^https?://[^\s]+$~iD', $v) === 1) ? null : 'invalid',
            'target_date' => fn (mixed $v): ?string => $v === null ? null : Values::date()($v),
            'purchased_at' => Values::nullableInstant(),
            'account_id' => Values::nullableUuid(),
            'investment_product_id' => Values::nullableUuid(),
        ];
    }

    protected function normalize(array $data): array
    {
        foreach (array_keys(self::SOURCES) as $field) {
            if (is_string($data[$field])) {
                $data[$field] = strtolower($data[$field]);
            }
        }

        if ($data['purchased_at'] !== null) {
            $data['purchased_at'] = Values::instant($data['purchased_at']);
        }

        return $data;
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        if ($data['account_id'] !== null && $data['investment_product_id'] !== null) {
            throw new ProblemException('invalid_reference', 422);
        }

        foreach (self::SOURCES as $field => $table) {
            if ($data[$field] === null) {
                continue;
            }

            if (! DB::table($table)->where('user_id', $userId)->where('id', $data[$field])
                ->where('currency', $data['currency'])->whereNull('deleted_at')->exists()) {
                throw new ProblemException('invalid_reference', 422);
            }

            // The same money must not count for two open goals.
            if ($data['purchased_at'] === null && DB::table('goals')->where('user_id', $userId)->where($field, $data[$field])
                ->where('id', '<>', $id)->whereNull('deleted_at')->whereNull('purchased_at')->exists()) {
                throw new ProblemException('goal_source_taken', 409);
            }
        }
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'name' => $row->name,
            'unit_price_cents' => (int) $row->unit_price_cents,
            'quantity' => (int) $row->quantity,
            'saved_cents' => (int) $row->saved_cents,
            'currency' => $row->currency,
            'priority' => (int) $row->priority,
            'link' => $row->link,
            'target_date' => $row->target_date,
            'purchased_at' => Values::instant($row->purchased_at),
            'account_id' => $row->account_id,
            'investment_product_id' => $row->investment_product_id,
        ];
    }
}
