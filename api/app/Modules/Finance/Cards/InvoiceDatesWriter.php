<?php

namespace App\Modules\Finance\Cards;

use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The closing and due dates of one invoice, as the bank set them that month. The card keeps its
 * days and no installment moves. Invoices are only created along with purchases.
 */
class InvoiceDatesWriter extends RecordWriter
{
    /** How far the due date may be from the month the invoice is named after (weekends, holidays). */
    private const DUE_SLACK_DAYS = 10;

    /** The most days between closing and due. */
    private const MAX_GAP_DAYS = 62;

    protected function table(): string
    {
        return 'card_invoices';
    }

    protected function rules(?object $current): array
    {
        return ['closing_date' => Values::date(), 'due_date' => Values::date()];
    }

    protected function guardCreate(array $input): void
    {
        throw new LogicException('Invoices are created with their purchases.');
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        $day = fn (string $date) => CarbonImmutable::parse($date, 'UTC');
        $month = $day($current->reference_month);
        $due = $day($data['due_date']);
        $closing = $day($data['closing_date']);

        if ($due->lt($month->subDays(self::DUE_SLACK_DAYS)) || $due->gt($month->endOfMonth()->addDays(self::DUE_SLACK_DAYS))
            || $due->lt($closing)) {
            throw Fields::failure([['due_date', 'out_of_range']]);
        }

        // Invoices close in the order of their months. An empty one that was never adjusted is
        // hidden and only repeats old card days: it does not count.
        $neighbour = fn (string $operator, string $order) => DB::table('card_invoices')->where('user_id', $userId)
            ->where('card_id', $current->card_id)->whereNull('deleted_at')
            ->where(fn ($query) => $query->whereColumn('updated_at', '<>', 'created_at')
                ->orWhereExists(fn ($sub) => $sub->from('card_installments as i')->whereColumn('i.invoice_id', 'card_invoices.id')
                    ->where('i.user_id', $userId)->whereNull('i.deleted_at'))
                ->orWhereExists(fn ($sub) => $sub->from('transactions as t')->whereColumn('t.card_invoice_id', 'card_invoices.id')
                    ->where('t.user_id', $userId)->whereNull('t.deleted_at')))
            ->where('reference_month', $operator, $current->reference_month)->orderBy('reference_month', $order)->value('closing_date');
        $before = $neighbour('<', 'desc');
        $after = $neighbour('>', 'asc');

        if ($closing->diffInDays($due) > self::MAX_GAP_DAYS
            || ($before !== null && $data['closing_date'] <= $before) || ($after !== null && $data['closing_date'] >= $after)) {
            throw Fields::failure([['closing_date', 'out_of_range']]);
        }
    }

    /** Saving the same dates writes nothing: only a real adjustment may mark the invoice as adjusted. */
    protected function change(string $userId, object $current, array $data, string $updatedAt): void
    {
        if (($data['closing_date'] ?? null) === $current->closing_date && ($data['due_date'] ?? null) === $current->due_date) {
            return;
        }

        parent::change($userId, $current, $data, $updatedAt);
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'card_id' => $row->card_id,
            'reference_month' => $row->reference_month,
            'closing_date' => $row->closing_date,
            'due_date' => $row->due_date,
        ];
    }
}
