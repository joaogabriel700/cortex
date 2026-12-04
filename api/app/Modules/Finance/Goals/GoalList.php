<?php

namespace App\Modules\Finance\Goals;

use App\Modules\Finance\Accounts\Balances;
use App\Modules\Finance\Investments\Performance;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use Illuminate\Support\Facades\DB;

/** Goals with how much is saved today and their progress (decision 19). */
class GoalList
{
    public function __construct(
        private readonly GoalWriter $writer,
        private readonly Balances $balances,
        private readonly Performance $performance,
        private readonly Progress $progress,
    ) {}

    /** Open goals by priority, then the bought ones. $openOnly and $limit give the goal in focus. */
    public function of(string $userId, bool $openOnly = false, ?int $limit = null): array
    {
        $today = OccurrenceGenerator::today($userId);
        $rows = DB::table('goals')->where('user_id', $userId)->whereNull('deleted_at')
            ->when($openOnly, fn ($query) => $query->whereNull('purchased_at'))
            ->orderByRaw('purchased_at IS NOT NULL')->orderBy('priority')->orderByRaw('target_date NULLS LAST')->orderBy('id')
            ->when($limit !== null, fn ($query) => $query->limit($limit))->get();
        $byAccount = $rows->contains(fn (object $row) => $row->account_id !== null)
            ? $this->balances->snapshot($userId, [$today])['balances'] : [];

        return $rows->map(function (object $row) use ($userId, $today, $byAccount) {
            $saved = match (true) {
                $row->account_id !== null => max(0, $byAccount[$row->account_id][$today] ?? 0),
                $row->investment_product_id !== null => max(0, $this->performance->at($userId, $row->investment_product_id, $today)['estimated_value_cents']),
                default => (int) $row->saved_cents,
            };

            return $this->writer->toArray($row) + [
                'target_cents' => $row->unit_price_cents === null ? null : (int) $row->unit_price_cents * (int) $row->quantity,
                'current_cents' => $saved,
                'progress' => $this->progress->of($row, $saved, $today),
            ];
        })->all();
    }
}
