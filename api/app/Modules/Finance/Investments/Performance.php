<?php

namespace App\Modules\Finance\Investments;

use Illuminate\Support\Facades\DB;

/**
 * Estimated value and yields of a product (financas.md §5.4). Nothing here is stored: the value
 * after the last balance check is an estimate with compound interest.
 */
class Performance
{
    private const VALUE = <<<'SQL'
        WITH product AS (
          SELECT opening_balance_cents, opening_date, coalesce(opening_date, '-infinity'::date) AS since
            FROM investment_products WHERE user_id = :user AND id = :product
        ), last_check AS (
          SELECT checked_on, balance_cents FROM investment_balance_checks
           WHERE user_id = :user AND product_id = :product AND deleted_at IS NULL AND checked_on <= :day
             AND checked_on >= (SELECT since FROM product)
           ORDER BY checked_on DESC LIMIT 1
        ), mv AS (
          SELECT occurred_on, CASE WHEN kind = 'investment_in' THEN amount_cents ELSE -amount_cents END AS cents
            FROM transactions
           WHERE user_id = :user AND investment_product_id = :product AND deleted_at IS NULL AND occurred_on <= :day
             AND occurred_on >= (SELECT since FROM product)
        ), opening AS (
          SELECT coalesce((SELECT opening_balance_cents FROM product WHERE opening_date <= :day), 0) AS cents
        ), principal AS (
          SELECT checked_on AS d, balance_cents::numeric AS cents FROM last_check
          UNION ALL
          SELECT opening_date, opening_balance_cents::numeric FROM product
           WHERE opening_date <= :day AND NOT EXISTS (SELECT 1 FROM last_check)
          UNION ALL
          SELECT occurred_on, cents FROM mv
           WHERE occurred_on > coalesce((SELECT checked_on FROM last_check), '-infinity'::date)
        ), rates AS (
          SELECT effective_from AS d0,
                 coalesce(lead(effective_from) OVER (ORDER BY effective_from), 'infinity'::date) AS d1, annual_rate
            FROM investment_rates WHERE user_id = :user AND product_id = :product AND deleted_at IS NULL
        ), grown AS (
          SELECT p.cents * exp(coalesce(sum(
                   ln(1 + r.annual_rate) * (least(r.d1, CAST(:day AS date)) - greatest(r.d0, p.d))::numeric / 365), 0)) AS value
            FROM (SELECT row_number() OVER () AS n, * FROM principal) p
            LEFT JOIN rates r ON r.d0 < CAST(:day AS date) AND r.d1 > p.d
           GROUP BY p.n, p.cents, p.d
        ), totals AS (
          SELECT coalesce(sum(cents) FILTER (WHERE cents > 0), 0) AS contributed,
                 coalesce(-sum(cents) FILTER (WHERE cents < 0), 0) AS redeemed
            FROM mv
        )
        SELECT round(coalesce((SELECT sum(value) FROM grown), 0))::bigint AS estimated_value_cents,
               (SELECT checked_on FROM last_check) AS last_check_on,
               (SELECT balance_cents FROM last_check) AS last_check_balance_cents,
               (SELECT cents FROM opening)::bigint AS opening_cents,
               t.contributed::bigint AS contributed_cents, t.redeemed::bigint AS redeemed_cents,
               (round(coalesce((SELECT sum(value) FROM grown), 0)) - (SELECT cents FROM opening) - t.contributed + t.redeemed)::bigint AS total_yield_cents,
               (SELECT annual_rate::text FROM investment_rates
                 WHERE user_id = :user AND product_id = :product AND deleted_at IS NULL AND effective_from <= :day
                 ORDER BY effective_from DESC LIMIT 1) AS current_annual_rate
          FROM totals t
        SQL;

    private const YIELDS = <<<'SQL'
        WITH product AS (
          SELECT opening_balance_cents, coalesce(opening_date, '-infinity'::date) AS since
            FROM investment_products WHERE user_id = :user AND id = :product
        ), checks AS (
          SELECT checked_on, balance_cents, lag(checked_on) OVER w AS prev_on,
                 coalesce(lag(balance_cents) OVER w, (SELECT opening_balance_cents FROM product)) AS prev_cents
            FROM investment_balance_checks
           WHERE user_id = :user AND product_id = :product AND deleted_at IS NULL AND checked_on >= (SELECT since FROM product)
          WINDOW w AS (ORDER BY checked_on)
        )
        SELECT c.prev_on, c.checked_on, c.prev_cents, c.balance_cents,
               coalesce(sum(t.amount_cents) FILTER (WHERE t.kind = 'investment_in'), 0)::bigint AS contributed_cents,
               coalesce(sum(t.amount_cents) FILTER (WHERE t.kind = 'investment_out'), 0)::bigint AS redeemed_cents,
               (c.balance_cents - c.prev_cents
                - coalesce(sum(t.amount_cents) FILTER (WHERE t.kind = 'investment_in'), 0)
                + coalesce(sum(t.amount_cents) FILTER (WHERE t.kind = 'investment_out'), 0))::bigint AS yield_cents
          FROM checks c
          LEFT JOIN transactions t ON t.user_id = :user AND t.investment_product_id = :product AND t.deleted_at IS NULL
           AND t.occurred_on <= c.checked_on
           AND CASE WHEN c.prev_on IS NULL THEN t.occurred_on >= (SELECT since FROM product) ELSE t.occurred_on > c.prev_on END
         GROUP BY c.prev_on, c.checked_on, c.prev_cents, c.balance_cents
         ORDER BY c.checked_on
        SQL;

    /** @return array<string, mixed> the numbers of InvestmentProductView at $day */
    public function at(string $userId, string $productId, string $day): array
    {
        $row = $this->run(self::VALUE, ['user' => $userId, 'product' => $productId, 'day' => $day])[0];
        $result = [];

        foreach ((array) $row as $key => $value) {
            $result[$key] = str_ends_with($key, '_cents') && $value !== null ? (int) $value : $value;
        }

        return $result + ['as_of' => $day];
    }

    /** @return list<array<string, mixed>> the real yield between balance checks, oldest first */
    public function yields(string $userId, string $productId): array
    {
        return array_map(fn (object $row) => [
            'previous_on' => $row->prev_on, 'checked_on' => $row->checked_on,
            'previous_cents' => (int) $row->prev_cents, 'balance_cents' => (int) $row->balance_cents,
            'contributed_cents' => (int) $row->contributed_cents, 'redeemed_cents' => (int) $row->redeemed_cents,
            'yield_cents' => (int) $row->yield_cents,
        ], $this->run(self::YIELDS, ['user' => $userId, 'product' => $productId]));
    }

    /** Named values that repeat, turned into positional bindings ("::" casts are left alone). */
    private function run(string $sql, array $values): array
    {
        $bindings = [];
        $sql = preg_replace_callback('/(?<!:):(user|product|day)\b/', function (array $match) use ($values, &$bindings) {
            $bindings[] = $values[$match[1]];

            return '?';
        }, $sql);

        return DB::select($sql, $bindings);
    }
}
