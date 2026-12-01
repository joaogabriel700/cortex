<?php

namespace App\Modules\Finance\Planning;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The planned contributions of a month, in a block of their own, and the planned leftover
 * (financas.md §5.3.1, decision 43): contributions lower the leftover but are not expenses.
 */
class PlanSummary
{
    /** How far ahead the leftover of one month is carried into the next. */
    private const MAX_CHAIN = 24;

    private const CONTRIBUTIONS = <<<'SQL'
        WITH arg AS (SELECT ?::uuid AS u, ?::date AS m, ?::text AS c),
        items AS (
          SELECT i.investment_product_id AS product_id, i.amount_cents AS cents
            FROM arg, monthly_plans m
            JOIN v_plan_items i ON i.user_id = m.user_id AND i.plan_id = m.id
           WHERE m.user_id = arg.u AND m.month = arg.m AND m.currency = arg.c AND m.deleted_at IS NULL
             AND i.kind = 'investment_in' AND NOT i.fulfilled
          UNION ALL
          -- a contribution that fulfils an item takes its place, at the same level (general or product)
          SELECT i.investment_product_id, t.amount_cents
            FROM arg, transactions t
            JOIN monthly_plan_items i ON i.user_id = t.user_id AND i.id = t.plan_item_id
            JOIN investment_products p ON p.user_id = t.user_id AND p.id = t.investment_product_id
           WHERE t.user_id = arg.u AND p.currency = arg.c AND t.deleted_at IS NULL AND t.kind = 'investment_in'
             AND t.occurred_on >= arg.m AND t.occurred_on < (arg.m + interval '1 month')
        ), recurring AS (
          SELECT r.investment_product_id AS product_id, o.amount_cents AS cents
            FROM arg, recurrence_occurrences o
            JOIN recurrences r ON r.user_id = o.user_id AND r.id = o.recurrence_id AND r.kind = 'investment_in' AND r.deleted_at IS NULL
            JOIN investment_products p ON p.user_id = r.user_id AND p.id = r.investment_product_id
           WHERE o.user_id = arg.u AND p.currency = arg.c AND o.deleted_at IS NULL AND o.skipped_at IS NULL
             AND o.due_on >= arg.m AND o.due_on < (arg.m + interval '1 month')
        ), planned AS (
          SELECT product_id, sum(cents) AS cents FROM (SELECT * FROM items UNION ALL SELECT * FROM recurring) u GROUP BY product_id
        ), actual AS (
          SELECT t.investment_product_id AS product_id,
                 coalesce(sum(t.amount_cents) FILTER (WHERE t.kind = 'investment_in'), 0) AS contributed,
                 coalesce(sum(t.amount_cents) FILTER (WHERE t.kind = 'investment_out'), 0) AS redeemed
            FROM arg, transactions t
            JOIN investment_products p ON p.user_id = t.user_id AND p.id = t.investment_product_id
           WHERE t.user_id = arg.u AND p.currency = arg.c AND t.deleted_at IS NULL AND t.kind IN ('investment_in', 'investment_out')
             AND t.occurred_on >= arg.m AND t.occurred_on < (arg.m + interval '1 month')
           GROUP BY t.investment_product_id
        ), keys AS (
          SELECT product_id FROM planned UNION SELECT product_id FROM actual
        )
        SELECT k.product_id, n.name,
               coalesce(pl.cents, 0)::bigint AS planned_cents,
               coalesce(a.contributed, 0)::bigint AS contributed_cents,
               coalesce(a.redeemed, 0)::bigint AS redeemed_cents
          FROM keys k
          LEFT JOIN planned pl ON pl.product_id IS NOT DISTINCT FROM k.product_id
          LEFT JOIN actual a ON a.product_id = k.product_id
          LEFT JOIN investment_products n ON n.id = k.product_id AND n.user_id = (SELECT u FROM arg)
         ORDER BY k.product_id NULLS FIRST
        SQL;

    /** Card debt around the start of the month, and the opening balance when it can be known. */
    private const MONEY = <<<'SQL'
        WITH arg AS (SELECT ?::uuid AS u, ?::date AS m, ?::text AS c, ?::date AS today),
        invoices AS (
          SELECT f.card_id, f.reference_month, f.due_date,
            coalesce((SELECT sum(CASE WHEN p.kind = 'refund' THEN -n.amount_cents ELSE n.amount_cents END)
                        FROM card_installments n
                        JOIN card_purchases p ON p.user_id = n.user_id AND p.id = n.purchase_id AND p.deleted_at IS NULL
                       WHERE n.user_id = f.user_id AND n.invoice_id = f.id AND n.deleted_at IS NULL), 0) AS items,
            coalesce((SELECT sum(t.amount_cents) FROM transactions t
                       WHERE t.user_id = f.user_id AND t.card_invoice_id = f.id AND t.deleted_at IS NULL AND t.occurred_on < arg.m), 0) AS paid_before,
            coalesce((SELECT sum(t.amount_cents) FROM transactions t
                       WHERE t.user_id = f.user_id AND t.card_invoice_id = f.id AND t.deleted_at IS NULL AND t.occurred_on <= arg.today), 0) AS paid_today
            FROM arg, card_invoices f
            JOIN credit_cards k ON k.user_id = f.user_id AND k.id = f.card_id
           WHERE f.user_id = arg.u AND k.currency = arg.c AND f.deleted_at IS NULL
        ), cards AS (
          SELECT card_id,
            coalesce(sum(items) FILTER (WHERE reference_month < arg.m), 0) AS items_before,
            coalesce(sum(items) FILTER (WHERE reference_month = arg.m), 0) AS items_month,
            coalesce(sum(items) FILTER (WHERE due_date < arg.today), 0) AS items_overdue,
            sum(paid_before) AS paid_before, sum(paid_today) AS paid_today
            FROM invoices, arg GROUP BY card_id
        ), debt AS (
          SELECT coalesce(sum(greatest(items_before - paid_before, 0)), 0) AS carried,
                 coalesce(sum(greatest(least(items_month, paid_before - items_before), 0)), 0) AS prepaid,
                 coalesce(sum(greatest(items_overdue - paid_today, 0)), 0) AS overdue_open
            FROM cards
        ), accounts_before AS (
          SELECT coalesce(sum(a.opening_balance_cents + coalesce((
                   SELECT sum(e.signed_cents) FROM v_account_entries e
                    WHERE e.user_id = a.user_id AND e.account_id = a.id
                      AND e.occurred_on >= a.opening_date AND e.occurred_on < (SELECT m FROM arg)), 0)), 0) AS cents
            FROM arg, accounts a
           WHERE a.user_id = arg.u AND a.currency = arg.c AND a.include_in_total AND a.deleted_at IS NULL AND a.opening_date <= arg.m
        )
        SELECT (CASE WHEN arg.m <= date_trunc('month', arg.today::timestamp)::date THEN d.carried ELSE 0 END)::bigint AS carried,
               d.prepaid::bigint AS prepaid, d.overdue_open::bigint AS overdue_open, f.cents::bigint AS accounts_cents,
               (SELECT p.opening_available_cents FROM monthly_plans p
                 WHERE p.user_id = arg.u AND p.month = arg.m AND p.currency = arg.c AND p.deleted_at IS NULL)::bigint AS informed
          FROM arg, debt d, accounts_before f
        SQL;

    public function __construct(private readonly MonthView $month) {}

    /**
     * @param  string  $month  first day of the month
     * @return array<string, mixed> opening and leftover are null too far ahead
     */
    public function of(string $userId, string $month, string $currency, string $today, int $depth = 0): array
    {
        $totals = $this->month->of($userId, $month, $currency)['totals'];
        $rows = array_map(fn (object $row) => [
            'product_id' => $row->product_id, 'name' => $row->name, 'planned_cents' => (int) $row->planned_cents,
            'contributed_cents' => (int) $row->contributed_cents, 'redeemed_cents' => (int) $row->redeemed_cents,
        ], DB::select(self::CONTRIBUTIONS, [$userId, $month, $currency]));
        $general = $detailed = 0;

        foreach ($rows as $row) {
            $row['product_id'] === null ? $general += $row['planned_cents'] : $detailed += $row['planned_cents'];
        }

        // The general amount is an envelope: detailing it by product does not count twice.
        $planned = max($general, $detailed);
        $money = DB::selectOne(self::MONEY, [$userId, $month, $currency, $today]);
        $start = CarbonImmutable::parse($month, 'UTC');
        $future = $month > substr($today, 0, 8).'01';
        $prepaid = (int) $money->prepaid;

        if ($money->informed !== null) {
            [$opening, $source] = [(int) $money->informed, 'informed'];
        } elseif (! $future) {
            [$opening, $source] = [(int) $money->accounts_cents, 'accounts'];
        } else {
            $source = 'previous_month';
            $opening = $depth >= self::MAX_CHAIN ? null
                : $this->of($userId, $start->subMonthNoOverflow()->toDateString(), $currency, $today, $depth + 1)['planned_leftover_cents'];
            // The leftover carried over never discounted what was paid ahead.
            $prepaid = 0;
        }

        return [
            'opening_available_cents' => $opening, 'opening_source' => $source,
            'income_planned_cents' => $totals['income_planned_cents'], 'expense_planned_cents' => $totals['expense_planned_cents'],
            'investment_planned_cents' => $planned,
            'investment_actual_cents' => array_sum(array_column($rows, 'contributed_cents')),
            'redemption_actual_cents' => array_sum(array_column($rows, 'redeemed_cents')),
            'card_carried_cents' => (int) $money->carried, 'card_prepaid_cents' => $prepaid,
            'card_overdue_open_cents' => (int) $money->overdue_open,
            'planned_leftover_cents' => $opening === null ? null
                : $opening + $totals['income_planned_cents'] - $totals['expense_planned_cents'] - $planned - (int) $money->carried + $prepaid,
            'investments' => $rows,
        ];
    }
}
