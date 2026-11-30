<?php

namespace App\Modules\Finance\Cards;

use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Credit cards. Only the last 4 digits may be stored (decision 55): the full number is refused
 * here, before it can reach the database or a log. A card with history is only archived; one that
 * was never used (no purchase, payment or recurrence) can be deleted.
 */
class CardWriter extends RecordWriter
{
    protected function table(): string
    {
        return 'credit_cards';
    }

    protected function rules(?object $current): array
    {
        return [
            'name' => Values::text(80),
            'institution' => Values::text(80, nullable: true),
            'last_four' => fn (mixed $v): ?string => $v === null || (is_string($v) && preg_match('/^\d{4}$/D', $v) === 1) ? null : 'invalid',
            'currency' => fn (mixed $v): ?string => is_string($v) && preg_match('/^[A-Z]{3}$/D', $v) === 1
                && DB::table('currencies')->where('code', $v)->exists() ? null : 'currency',
            'closing_day' => Values::integer(1, 31),
            'due_day' => Values::integer(1, 31),
            'credit_limit_cents' => fn (mixed $v): ?string => $v === null ? null : Values::integer(0, 9007199254740991)($v),
            'default_payment_account_id' => Values::nullableUuid(),
            'archived_at' => Values::nullableInstant(),
        ];
    }

    protected function normalize(array $data): array
    {
        if (is_string($data['default_payment_account_id'])) {
            $data['default_payment_account_id'] = strtolower($data['default_payment_account_id']);
        }

        return parent::normalize($data);
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        $account = $data['default_payment_account_id'];

        if ($account !== null && ! DB::table('accounts')->where('user_id', $userId)->where('id', $account)->whereNull('deleted_at')->exists()) {
            throw new ProblemException('invalid_reference', 422);
        }
    }

    protected function guardDelete(object $current): void
    {
        $live = fn (string $table) => DB::table($table)->where('user_id', $current->user_id)->whereNull('deleted_at');

        if ($live('card_purchases')->where('card_id', $current->id)->exists()
            || $live('recurrences')->where('card_id', $current->id)->exists()
            || $live('transactions')->whereIn('card_invoice_id', DB::table('card_invoices')->select('id')
                ->where('user_id', $current->user_id)->where('card_id', $current->id))->exists()) {
            throw new ProblemException('card_has_history', 409);
        }
    }

    protected function writeChildren(string $userId, string $id, array $data, string $at): void
    {
        // The empty invoices left by removed purchases go with the card.
        if (isset($data['deleted_at'])) {
            DB::table('card_invoices')->where('user_id', $userId)->where('card_id', $id)->whereNull('deleted_at')
                ->update(['deleted_at' => $at, 'updated_at' => $at, 'last_device_id' => null]);
        }
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'name' => $row->name,
            'institution' => $row->institution,
            'last_four' => $row->last_four,
            'currency' => $row->currency,
            'closing_day' => (int) $row->closing_day,
            'due_day' => (int) $row->due_day,
            'credit_limit_cents' => $row->credit_limit_cents === null ? null : (int) $row->credit_limit_cents,
            'default_payment_account_id' => $row->default_payment_account_id,
            'archived_at' => Values::instant($row->archived_at),
        ];
    }
}
