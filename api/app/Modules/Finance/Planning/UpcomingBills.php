<?php

namespace App\Modules\Finance\Planning;

use App\Modules\Finance\Cards\Invoices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Bills to pay (financas.md §5.5), late ones included: pending recurrences outside cards, without
 * income, and the open part of each invoice. Card recurrences show up in their invoice.
 */
class UpcomingBills
{
    /** @return array{until: string, items: list<array<string, mixed>>, totals: list<array{currency: string, cents: int}>} */
    public function until(string $userId, string $today, int $days): array
    {
        $until = CarbonImmutable::parse($today, 'UTC')->addDays($days)->toDateString();

        $rows = DB::select('WITH '.Invoices::SETTLED."
            SELECT 'recurrence' AS source, o.id, o.due_on, o.amount_cents::bigint AS cents, a.currency, r.kind::text AS kind,
                   r.description AS title, r.account_id, r.card_id, NULL::date AS closing_date, o.sync_version
              FROM v_occurrence_status o
              JOIN recurrences r ON r.user_id = o.user_id AND r.id = o.recurrence_id AND r.deleted_at IS NULL
              JOIN accounts a ON a.user_id = r.user_id AND a.id = r.account_id
             WHERE o.user_id = ? AND o.status = 'pending' AND r.kind <> 'income' AND r.card_id IS NULL AND o.due_on <= ?
            UNION ALL
            SELECT 'card_invoice', s.id, s.due_date, s.own_open_cents, c.currency, 'card_invoice',
                   c.name, NULL, c.id, s.closing_date, s.sync_version
              FROM settled s
              JOIN credit_cards c ON c.id = s.card_id AND c.user_id = ?
             WHERE s.due_date <= ? AND s.own_open_cents > 0
             ORDER BY due_on, id",
            [...Invoices::bindings($userId, $today), $userId, $until, $userId, $until]);

        $totals = [];

        $items = array_map(function (object $row) use ($today, &$totals) {
            // A transfer moves money between the user's accounts: it is not part of what is owed.
            if ($row->kind !== 'transfer') {
                $totals[$row->currency] = ($totals[$row->currency] ?? 0) + (int) $row->cents;
            }

            return [
                'source' => $row->source, 'id' => $row->id, 'due_on' => $row->due_on,
                'amount_cents' => (int) $row->cents, 'currency' => $row->currency, 'kind' => $row->kind,
                'title' => $row->title, 'account_id' => $row->account_id, 'card_id' => $row->card_id,
                'closing_date' => $row->closing_date,
                'days_until_due' => (int) CarbonImmutable::parse($today, 'UTC')->diffInDays(CarbonImmutable::parse($row->due_on, 'UTC')),
                'sync_version' => (int) $row->sync_version,
            ];
        }, $rows);

        ksort($totals);

        return [
            'until' => $until,
            'items' => $items,
            'totals' => array_map(fn (string $currency, int $cents) => ['currency' => $currency, 'cents' => $cents], array_keys($totals), array_values($totals)),
        ];
    }
}
