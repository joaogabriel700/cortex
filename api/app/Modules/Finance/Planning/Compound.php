<?php

namespace App\Modules\Finance\Planning;

use App\Modules\Finance\Accounts\Balances;
use App\Modules\Finance\Goals\GoalList;
use App\Modules\Finance\Investments\Performance;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Compound interest (decision 13) in whole cents. The monthly rate is fixed point (SCALE) from
 * the yearly one, computed once by PostgreSQL numeric; every month is integer arithmetic with
 * half up rounding, so the same input always gives the same cents.
 */
class Compound
{
    public const SCALE = 1_000_000_000;

    public const MAX_MONTHS = 600;

    /** Largest balance a simulation may reach (a quadrillion in money); beyond it the answer is 422. */
    public const MAX_BALANCE = 100_000_000_000_000_000;

    /** Months of real history used for the monthly contribution of a goal. */
    private const HISTORY = 3;

    public function __construct(private readonly GoalList $goals, private readonly Balances $balances, private readonly Performance $performance) {}

    /** Yearly rate in basis points (1050 = 10.50% a year) to the monthly rate times SCALE. */
    public static function monthlyRate(int $yearlyBasisPoints): int
    {
        return (int) DB::selectOne('SELECT round((power(1 + ?::numeric / 10000, 1::numeric / 12) - 1) * ?)::bigint AS r',
            [$yearlyBasisPoints, self::SCALE])->r;
    }

    /** One month: interest on the balance, then the contribution. */
    public static function step(int $balance, int $rate, int $monthly): int
    {
        $whole = intdiv($balance, self::SCALE);
        $rest = $balance % self::SCALE;

        // Checked before multiplying: PHP would turn an overflow into an inexact float.
        if ($rate > 0 && $whole > intdiv(self::MAX_BALANCE, $rate)) {
            throw new ProblemException('simulation_too_large', 422);
        }

        $next = $balance + $whole * $rate + intdiv($rest * $rate + intdiv(self::SCALE, 2), self::SCALE) + $monthly;

        return $next <= self::MAX_BALANCE ? $next : throw new ProblemException('simulation_too_large', 422);
    }

    /** @return array<string, mixed> */
    public function simulate(int $initial, int $monthly, int $yearlyBasisPoints, int $months, ?int $target): array
    {
        $rate = self::monthlyRate($yearlyBasisPoints);
        [$balance, $points, $reached] = [$initial, [], $target !== null && $initial >= $target ? 0 : null];
        $final = $initial;

        for ($month = 1; $month <= self::MAX_MONTHS && ($month <= $months || ($target !== null && $reached === null)); $month++) {
            $balance = self::step($balance, $rate, $monthly);

            if ($month <= $months) {
                $final = $balance;

                if ($month % 12 === 0 || $month === $months) {
                    $points[] = ['month' => $month, 'balance_cents' => $balance, 'contributed_cents' => $initial + $monthly * $month];
                }
            }

            if ($target !== null && $reached === null && $balance >= $target) {
                $reached = $month;
            }
        }

        $contributed = $initial + $monthly * $months;

        return [
            'final_cents' => $final, 'contributed_cents' => $contributed, 'interest_cents' => $final - $contributed,
            'months_to_target' => $reached, 'points' => $points,
        ];
    }

    /** How long a goal takes at the pace of the last months, with what is saved today. */
    public function goal(string $userId, string $goalId, int $yearlyBasisPoints, ?int $monthly): array
    {
        $goal = collect($this->goals->of($userId))->firstWhere('id', strtolower($goalId)) ?? throw new ProblemException('not_found', 404);

        if ($goal['target_cents'] === null) {
            throw new ProblemException('goal_without_money', 422);
        }

        $today = OccurrenceGenerator::today($userId);
        $since = CarbonImmutable::parse($today, 'UTC')->subMonthsNoOverflow(self::HISTORY)->toDateString();
        $source = 'manual';
        $real = null;

        if ($goal['account_id'] !== null) {
            $snapshot = $this->balances->snapshot($userId, [$since, $today])['balances'][$goal['account_id']] ?? [];
            $real = intdiv(($snapshot[$today] ?? 0) - ($snapshot[$since] ?? 0), self::HISTORY);
            $source = 'account';
        } elseif ($goal['investment_product_id'] !== null) {
            $value = fn (string $day) => $this->performance->at($userId, $goal['investment_product_id'], $day)['estimated_value_cents'];
            $real = intdiv($value($today) - $value($since), self::HISTORY);
            $source = 'investment';
        }

        $pace = $monthly ?? max(0, $real ?? 0);
        $result = $this->simulate($goal['current_cents'], $pace, $yearlyBasisPoints, 1, $goal['target_cents']);
        $months = $result['months_to_target'];

        return [
            'goal_id' => $goal['id'], 'saved_cents' => $goal['current_cents'], 'target_cents' => $goal['target_cents'],
            'real_monthly_cents' => $real, 'monthly_cents' => $pace, 'source' => $source, 'months_to_target' => $months,
            'reach_month' => $months === null ? null : CarbonImmutable::parse($today, 'UTC')->startOfMonth()->addMonthsNoOverflow($months)->toDateString(),
        ];
    }
}
