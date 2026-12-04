<?php

namespace App\Modules\Finance\Ledger;

use App\Modules\Finance\Support\ConfirmsOccurrence;
use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Income, expense, transfer, card invoice payment, contribution and redemption (one row). The
 * links to plan items are not accepted yet. The link to a recurrence is only made by "confirm payment".
 */
class TransactionWriter extends RecordWriter
{
    use ConfirmsOccurrence;

    public const KINDS = ['income', 'expense', 'transfer', 'card_payment', 'investment_in', 'investment_out'];

    private const INVESTMENT_KINDS = ['investment_in', 'investment_out'];

    protected function table(): string
    {
        return 'transactions';
    }

    protected function rules(?object $current): array
    {
        return [
            'kind' => Values::oneOf(self::KINDS),
            'occurred_on' => Values::date(),
            'amount_cents' => Values::positiveCents(),
            'description' => Values::freeText(200),
            'notes' => Values::freeText(5000, nullable: true),
            'account_id' => Values::nullableUuid(),
            'counter_account_id' => Values::nullableUuid(),
            'counter_amount_cents' => Values::positiveCents(nullable: true),
            'category_id' => Values::nullableUuid(),
            'card_invoice_id' => Values::nullableUuid(),
            'investment_product_id' => Values::nullableUuid(),
            'recurrence_occurrence_id' => $this->occurrenceRule($current),
            // Made and removed only by the fulfilment of a plan item: an edit sends back what is stored.
            'plan_item_id' => fn (mixed $v): ?string => $v === $current?->plan_item_id ? null : 'prohibited',
        ];
    }

    protected function normalize(array $data): array
    {
        foreach (['account_id', 'counter_account_id', 'category_id', 'card_invoice_id', 'investment_product_id'] as $field) {
            if (is_string($data[$field])) {
                $data[$field] = strtolower($data[$field]);
            }
        }

        return $data;
    }


    /**
     * A record that fulfils a plan item counts in its own month. Moved out of the month of the
     * plan, it would leave the item with neither the planned nor the real amount: the item opens again.
     */
    protected function change(string $userId, object $current, array $data, string $updatedAt): void
    {
        parent::change($userId, $current, $data, $updatedAt);

        if ($current->plan_item_id === null || isset($data['deleted_at'])) {
            return;
        }

        $month = DB::table('monthly_plan_items as i')->join('monthly_plans as m', fn ($join) => $join->on('m.id', 'i.plan_id')->on('m.user_id', 'i.user_id'))
            ->where('i.user_id', $userId)->where('i.id', $current->plan_item_id)->value('m.month');

        if ($month !== null && ! $this->countsIn($userId, $current->id, $month)) {
            DB::table($this->table())->where('user_id', $userId)->where('id', $current->id)->update(['plan_item_id' => null]);
        }
    }

    private function countsIn(string $userId, string $id, string $month): bool
    {
        return substr((string) DB::table('transactions')->where('user_id', $userId)->where('id', $id)->value('occurred_on'), 0, 7) === substr($month, 0, 7);
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        if ($current !== null) {
            $this->guardDelete($current); // the same limit applies to changing it

            // A confirmation keeps the kind of its recurrence, and so does what fulfils a plan item.
            if (($current->recurrence_occurrence_id !== null || $current->plan_item_id !== null) && $data['kind'] !== $current->kind) {
                throw new ProblemException('write_rejected', 409);
            }
        }

        $this->checkShape($data);

        foreach (['account_id', 'counter_account_id'] as $field) {
            // The same answer for a missing account and another user's.
            if ($data[$field] !== null && ! $this->owns('accounts', $userId, $data[$field])) {
                throw new ProblemException('invalid_reference', 422);
            }
        }

        if ($data['investment_product_id'] !== null && ! $this->owns('investment_products', $userId, $data['investment_product_id'])) {
            throw new ProblemException('invalid_reference', 422);
        }

        if ($data['card_invoice_id'] !== null && ! $this->owns('card_invoices', $userId, $data['card_invoice_id'])) {
            throw new ProblemException('invalid_reference', 422);
        }

        if ($data['category_id'] !== null
            && ! $this->owns('categories', $userId, $data['category_id'], ['kind' => $data['kind']])) {
            throw new ProblemException('invalid_reference', 422);
        }
    }

    /** Records made by stages that do not exist yet must not be changed or removed here. */
    protected function guardDelete(object $current): void
    {
        if (! in_array($current->kind, self::KINDS, true)) {
            throw new ProblemException('write_rejected', 409);
        }
    }

    /** Which fields each kind requires and forbids (financas.md §3.7). */
    private function checkShape(array $data): void
    {
        $transfer = $data['kind'] === 'transfer';
        $errors = [];

        $investment = in_array($data['kind'], self::INVESTMENT_KINDS, true);

        // A contribution or redemption may have no account: money from outside the app.
        if ($data['account_id'] === null && ! $investment) {
            $errors[] = ['account_id', 'required'];
        }

        if ($investment !== ($data['investment_product_id'] !== null)) {
            $errors[] = ['investment_product_id', $investment ? 'required' : 'prohibited'];
        }

        if ($investment && $data['category_id'] !== null) {
            $errors[] = ['category_id', 'prohibited'];
        }

        if (($data['kind'] === 'card_payment') !== ($data['card_invoice_id'] !== null)) {
            $errors[] = ['card_invoice_id', $data['card_invoice_id'] === null ? 'required' : 'prohibited'];
        }

        if ($data['kind'] === 'card_payment' && $data['category_id'] !== null) {
            $errors[] = ['category_id', 'prohibited'];
        }

        if ($transfer) {
            if ($data['counter_account_id'] === null) {
                $errors[] = ['counter_account_id', 'required'];
            } elseif ($data['counter_account_id'] === $data['account_id']) {
                $errors[] = ['counter_account_id', 'same_account'];
            }

            if ($data['category_id'] !== null) {
                $errors[] = ['category_id', 'prohibited'];
            }
        } else {
            foreach (['counter_account_id', 'counter_amount_cents'] as $field) {
                if ($data[$field] !== null) {
                    $errors[] = [$field, 'prohibited'];
                }
            }
        }

        if ($errors !== []) {
            throw Fields::failure($errors);
        }
    }

    private function owns(string $table, string $userId, string $id, array $where = []): bool
    {
        return DB::table($table)->where('user_id', $userId)->where('id', $id)
            ->whereNull('deleted_at')->where($where)->exists();
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'kind' => $row->kind,
            'occurred_on' => $row->occurred_on,
            'amount_cents' => (int) $row->amount_cents,
            'description' => $row->description,
            'notes' => $row->notes,
            'account_id' => $row->account_id,
            'counter_account_id' => $row->counter_account_id,
            'counter_amount_cents' => $row->counter_amount_cents === null ? null : (int) $row->counter_amount_cents,
            'category_id' => $row->category_id,
            'card_invoice_id' => $row->card_invoice_id,
            'investment_product_id' => $row->investment_product_id,
            'recurrence_occurrence_id' => $row->recurrence_occurrence_id,
            'plan_item_id' => $row->plan_item_id,
        ];
    }
}
