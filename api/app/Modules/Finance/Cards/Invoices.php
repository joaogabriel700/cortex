<?php

namespace App\Modules\Finance\Cards;

use App\Modules\Finance\Support\Values;
use Illuminate\Support\Facades\DB;

/**
 * Totals and status of the invoices (financas.md §5.2): payments settle the oldest debt first.
 * Each method is one statement, so the numbers of an answer come from one view of the database.
 */
class Invoices
{
    /** Every live invoice of the user, settled. Bindings: user, user, user, today, today. */
    public const SETTLED = <<<'SQL'
        items AS (
          SELECT i.invoice_id, sum(CASE WHEN p.kind = 'refund' THEN -i.amount_cents ELSE i.amount_cents END) AS cents
            FROM card_installments i
            JOIN card_purchases p ON p.user_id = i.user_id AND p.id = i.purchase_id AND p.deleted_at IS NULL
           WHERE i.user_id = ? AND i.deleted_at IS NULL
           GROUP BY i.invoice_id
        ), paid AS (
          SELECT t.card_invoice_id AS invoice_id, sum(t.amount_cents) AS cents
            FROM transactions t
           WHERE t.user_id = ? AND t.card_invoice_id IS NOT NULL AND t.deleted_at IS NULL
           GROUP BY t.card_invoice_id
        ), ledger AS (
          SELECT v.id, v.card_id, v.reference_month, v.closing_date, v.due_date,
                 v.created_at, v.updated_at, v.sync_version, v.last_device_id,
                 coalesce(items.cents, 0) AS items_cents, coalesce(paid.cents, 0) AS paid_cents,
                 sum(coalesce(items.cents, 0)) OVER w AS cum_items,
                 sum(coalesce(paid.cents, 0)) OVER w AS cum_paid,
                 sum(greatest(coalesce(items.cents, 0), 0)) OVER w AS cum_debit,
                 sum(coalesce(paid.cents, 0) + greatest(-coalesce(items.cents, 0), 0)) OVER (PARTITION BY v.card_id) AS all_credit
            FROM card_invoices v
            LEFT JOIN items ON items.invoice_id = v.id
            LEFT JOIN paid ON paid.invoice_id = v.id
           WHERE v.user_id = ? AND v.deleted_at IS NULL
          WINDOW w AS (PARTITION BY v.card_id ORDER BY v.reference_month)
        ), totals AS (
          SELECT l.*,
                 ((cum_items - items_cents) - (cum_paid - paid_cents))::bigint AS previous_balance_cents,
                 greatest(cum_debit - all_credit, 0)::bigint AS remaining_cents,
                 greatest(least(items_cents, cum_debit - all_credit), 0)::bigint AS own_open_cents
            FROM ledger l
        ), settled AS (
          SELECT t.*, CASE
                   WHEN ?::date < closing_date THEN 'open'
                   WHEN remaining_cents = 0 THEN 'paid'
                   WHEN ?::date > due_date THEN 'overdue'
                   WHEN own_open_cents < items_cents THEN 'partial'
                   ELSE 'closed'
                 END AS status
            FROM totals t
        )
        SQL;

    /** @return list<string> the bindings of SETTLED */
    public static function bindings(string $userId, string $today): array
    {
        return [$userId, $userId, $userId, $today, $today];
    }

    /** @return array<string, mixed> InvoiceSummary of the contract */
    public static function summary(object $row): array
    {
        return [
            'id' => $row->id,
            'created_at' => Values::instant($row->created_at),
            'updated_at' => Values::instant($row->updated_at),
            'deleted_at' => null,
            'sync_version' => (int) $row->sync_version,
            'last_device_id' => $row->last_device_id,
            'card_id' => $row->card_id,
            'reference_month' => $row->reference_month,
            'closing_date' => $row->closing_date,
            'due_date' => $row->due_date,
            'status' => $row->status,
            'items_cents' => (int) $row->items_cents,
            'paid_cents' => (int) $row->paid_cents,
            'previous_balance_cents' => (int) $row->previous_balance_cents,
            'remaining_cents' => (int) $row->remaining_cents,
            'own_open_cents' => (int) $row->own_open_cents,
        ];
    }

    /**
     * Live cards with their invoices, oldest first.
     *
     * @return list<array{card: object, invoices: list<array<string, mixed>>}>
     */
    public function cards(string $userId, string $today, bool $includeArchived): array
    {
        $rows = DB::select('WITH '.self::SETTLED.'
            SELECT c.*, (SELECT json_agg(s ORDER BY s.reference_month) FROM settled s WHERE s.card_id = c.id) AS invoices
              FROM credit_cards c
             WHERE c.user_id = ? AND c.deleted_at IS NULL AND (?::boolean OR c.archived_at IS NULL)
             ORDER BY c.name, c.id',
            [...self::bindings($userId, $today), $userId, $includeArchived ? 'true' : 'false']);

        return array_map(fn (object $row) => [
            'card' => $row,
            'invoices' => array_map(self::summary(...), json_decode($row->invoices ?? '[]')),
        ], $rows);
    }

    /** The summary with items and payments, or null. */
    public function detail(string $userId, string $today, string $invoiceId): ?object
    {
        return DB::selectOne('WITH '.self::SETTLED.'
            SELECT s.*,
                   (SELECT json_agg(x ORDER BY x.purchased_on, x.purchase_id, x.number) FROM (
                       SELECT p.id AS purchase_id, p.sync_version AS purchase_sync_version, p.purchased_on, p.description,
                              p.category_id, p.kind, i.number, p.installment_count, i.amount_cents,
                              p.recurrence_occurrence_id IS NOT NULL AS recurring
                         FROM card_installments i
                         JOIN card_purchases p ON p.user_id = i.user_id AND p.id = i.purchase_id AND p.deleted_at IS NULL
                        WHERE i.user_id = ? AND i.invoice_id = s.id AND i.deleted_at IS NULL) x) AS items,
                   (SELECT json_agg(t ORDER BY t.occurred_on, t.id) FROM transactions t
                     WHERE t.user_id = ? AND t.card_invoice_id = s.id AND t.deleted_at IS NULL) AS payments
              FROM settled s WHERE s.id = ?',
            [...self::bindings($userId, $today), $userId, $userId, $invoiceId]);
    }
}
