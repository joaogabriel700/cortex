<?php

namespace App\Modules\Finance\Recurrences;

use Carbon\CarbonImmutable;

/** The dates of a recurrence (sync.md §7). The web app must follow the same rule. */
class Schedule
{
    /** @return list<string> dates between $from and $to, both included */
    public static function dates(
        string $frequency, int $interval, ?int $dayOfMonth, string $start, ?string $end, string $from, string $to,
    ): array {
        $first = CarbonImmutable::parse($start, 'UTC');
        $last = $end === null || $end > $to ? $to : $end;
        $dates = [];

        for ($k = 0; ; $k++) {
            if ($frequency === 'weekly') {
                $date = $first->addDays(7 * $interval * $k)->toDateString();
            } else {
                $months = $interval * $k * ($frequency === 'yearly' ? 12 : 1);
                $month = $first->startOfMonth()->addMonthsNoOverflow($months);
                // Day 31 stays day 31: only the short months use their last day.
                $date = $month->day(min($dayOfMonth, $month->daysInMonth))->toDateString();
            }

            if ($date > $last) {
                return $dates;
            }

            if ($date >= $from && $date >= $start) {
                $dates[] = $date;
            }
        }
    }
}
