<?php

namespace App\Modules\Finance\Planning;

use Illuminate\Support\Facades\DB;

/**
 * Planned against actual of a month by main category (financas.md §5.3). Card installments count
 * in the month their invoice is due (decision 42). One statement.
 */
class MonthView
{
    private const SQL = <<<'SQL'
        WITH budget AS (
          SELECT b.category_id, c.kind::text AS kind, b.amount_cents AS cents
            FROM budgets b JOIN categories c ON c.user_id = b.user_id AND c.id = b.category_id
           WHERE b.user_id = :user1 AND b.month = :month1 AND b.currency = :currency1 AND b.deleted_at IS NULL
        ), recurring AS (
          SELECT r.category_id, r.kind::text AS kind, sum(o.amount_cents) AS cents
            FROM recurrence_occurrences o
            JOIN recurrences r ON r.user_id = o.user_id AND r.id = o.recurrence_id AND r.deleted_at IS NULL
            LEFT JOIN accounts a ON a.user_id = r.user_id AND a.id = r.account_id
            LEFT JOIN credit_cards c ON c.user_id = r.user_id AND c.id = r.card_id
           WHERE o.user_id = :user2 AND o.deleted_at IS NULL AND o.skipped_at IS NULL
             AND r.kind IN ('income', 'expense') AND coalesce(a.currency, c.currency) = :currency2
             AND o.due_on >= (CAST(:month2 AS date) - interval '3 months')
             AND o.due_on < (CAST(:month3 AS date) + interval '1 month')
             AND CASE WHEN r.card_id IS NULL THEN date_trunc('month', o.due_on::timestamp)::date
                      -- the same rule as a purchase: an adjusted closing date wins over the days of the card
                      ELSE (SELECT CASE
                              WHEN EXISTS (SELECT 1 FROM card_invoices v
                                            WHERE v.user_id = o.user_id AND v.card_id = c.id AND v.deleted_at IS NULL
                                              AND v.updated_at <> v.created_at AND v.reference_month = m.base
                                              AND o.due_on >= v.closing_date)
                                THEN CAST(m.base + interval '1 month' AS date)
                              WHEN EXISTS (SELECT 1 FROM card_invoices v
                                            WHERE v.user_id = o.user_id AND v.card_id = c.id AND v.deleted_at IS NULL
                                              AND v.updated_at <> v.created_at
                                              AND v.reference_month = CAST(m.base - interval '1 month' AS date)
                                              AND o.due_on < v.closing_date)
                                THEN CAST(m.base - interval '1 month' AS date)
                              ELSE m.base END
                              FROM (SELECT card_reference_month(c.closing_day, c.due_day, o.due_on) AS base) m)
                      END = CAST(:month4 AS date)
             AND NOT EXISTS (SELECT 1 FROM card_purchases p
                              WHERE p.user_id = o.user_id AND p.recurrence_occurrence_id = o.id AND p.deleted_at IS NULL)
           GROUP BY r.category_id, r.kind
        ), plan_items AS (
          SELECT i.category_id, i.kind::text AS kind, sum(i.amount_cents) AS cents
            FROM monthly_plans m
            JOIN v_plan_items i ON i.user_id = m.user_id AND i.plan_id = m.id
           WHERE m.user_id = :user3 AND m.month = :month5 AND m.currency = :currency3 AND m.deleted_at IS NULL
             AND i.kind IN ('income', 'expense') AND NOT i.fulfilled
           GROUP BY i.category_id, i.kind
        ), fulfilled_by_account AS (
          SELECT t.category_id, t.kind::text AS kind, sum(t.amount_cents) AS cents
            FROM transactions t
            JOIN accounts a ON a.user_id = t.user_id AND a.id = t.account_id AND a.currency = :currency4
           WHERE t.user_id = :user4 AND t.deleted_at IS NULL AND t.plan_item_id IS NOT NULL
             AND t.kind IN ('income', 'expense')
             AND t.occurred_on >= CAST(:month6 AS date) AND t.occurred_on < (CAST(:month7 AS date) + interval '1 month')
           GROUP BY t.category_id, t.kind
        ), installments AS (
          SELECT p.category_id, 'expense'::text AS kind,
                 greatest(sum(CASE WHEN p.kind = 'refund' THEN -i.amount_cents ELSE i.amount_cents END), 0) AS cents
            FROM card_invoices f
            JOIN card_installments i ON i.user_id = f.user_id AND i.invoice_id = f.id AND i.deleted_at IS NULL
            JOIN card_purchases p ON p.user_id = i.user_id AND p.id = i.purchase_id AND p.deleted_at IS NULL
            JOIN credit_cards k ON k.user_id = f.user_id AND k.id = f.card_id AND k.currency = :currency5
           WHERE f.user_id = :user5 AND f.reference_month = :month8 AND f.deleted_at IS NULL
           GROUP BY p.category_id
        ), committed AS (
          SELECT category_id, kind, sum(cents) AS cents
            FROM (SELECT * FROM recurring UNION ALL SELECT * FROM plan_items
                  UNION ALL SELECT * FROM installments UNION ALL SELECT * FROM fulfilled_by_account) u
           GROUP BY category_id, kind
        ), actual AS (
          SELECT category_id, kind, sum(amount_cents) AS cents FROM v_category_entries
           WHERE user_id = :user6 AND month = :month9 AND currency = :currency6
           GROUP BY category_id, kind
        ), keys AS (
          SELECT category_id, kind FROM budget
          UNION SELECT category_id, kind FROM committed
          UNION SELECT category_id, kind FROM actual
        ), leaf AS (
          SELECT k.category_id, coalesce(c.parent_id, c.id) AS root_id, c.parent_id IS NULL AS is_root, k.kind,
                 coalesce(b.cents, 0) AS budget_cents, coalesce(r.cents, 0) AS committed_cents, coalesce(x.cents, 0) AS actual_cents
            FROM keys k
            LEFT JOIN categories c ON c.user_id = :user7 AND c.id = k.category_id
            LEFT JOIN budget b ON b.category_id = k.category_id
            LEFT JOIN committed r ON r.category_id IS NOT DISTINCT FROM k.category_id AND r.kind = k.kind
            LEFT JOIN actual x ON x.category_id IS NOT DISTINCT FROM k.category_id AND x.kind = k.kind
        )
        SELECT root_id, kind,
               greatest(
                 coalesce(sum(budget_cents) FILTER (WHERE is_root), 0),
                 coalesce(sum(committed_cents) FILTER (WHERE is_root IS NOT FALSE), 0)
                   + coalesce(sum(greatest(budget_cents, committed_cents)) FILTER (WHERE is_root IS FALSE), 0)
               )::bigint AS planned_cents,
               sum(actual_cents)::bigint AS actual_cents
          FROM leaf GROUP BY root_id, kind ORDER BY kind, root_id
        SQL;

    /**
     * @param  string  $month  first day of the month
     * @return array{totals: array<string, mixed>, categories: list<array<string, mixed>>}
     */
    public function of(string $userId, string $month, string $currency): array
    {
        $bindings = [];

        foreach (['user' => [$userId, 7], 'month' => [$month, 9], 'currency' => [$currency, 6]] as $name => [$value, $times]) {
            for ($i = 1; $i <= $times; $i++) {
                $bindings[$name.$i] = $value;
            }
        }

        $categories = array_map(fn (object $row) => [
            'root_id' => $row->root_id, 'kind' => $row->kind,
            'planned_cents' => (int) $row->planned_cents, 'actual_cents' => (int) $row->actual_cents,
        ], DB::select(self::SQL, $bindings));

        $sum = fn (string $kind, string $column) => array_sum(array_column(
            array_filter($categories, fn (array $row) => $row['kind'] === $kind), $column,
        ));

        return [
            'totals' => [
                'month' => $month, 'currency' => $currency,
                'income_planned_cents' => $sum('income', 'planned_cents'), 'income_actual_cents' => $sum('income', 'actual_cents'),
                'expense_planned_cents' => $sum('expense', 'planned_cents'), 'expense_actual_cents' => $sum('expense', 'actual_cents'),
            ],
            'categories' => $categories,
        ];
    }
}
