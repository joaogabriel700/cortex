<?php

namespace App\Modules\Tasks;

use Carbon\CarbonImmutable;

/** When a routine applies and its streak (decision 15). Weeks start on Monday. */
class Routine
{
    /** How far back the streak looks. */
    public const LOOKBACK_DAYS = 400;

    public static function appliesOn(object $task, string $date): bool
    {
        if ($date < $task->start_on || ($task->ended_on !== null && $date > $task->ended_on)) {
            return false;
        }

        $weekday = CarbonImmutable::parse($date, 'UTC')->dayOfWeekIso; // 1 = Monday

        return match ($task->frequency) {
            'weekdays' => $weekday <= 5,
            // Bit 0 is Monday.
            'days' => ((int) $task->weekdays & (1 << ($weekday - 1))) !== 0,
            default => true,
        };
    }

    public static function monday(string $date): string
    {
        $day = CarbonImmutable::parse($date, 'UTC');

        return $day->subDays($day->dayOfWeekIso - 1)->toDateString();
    }

    /** @param  array<string, true>  $done  the days it was done */
    public static function doneInWeek(array $done, string $date): int
    {
        $from = CarbonImmutable::parse(self::monday($date), 'UTC');

        return count(array_filter(range(0, 6), fn (int $i) => isset($done[$from->addDays($i)->toDateString()])));
    }

    /**
     * Days in a row on which it applied and was done; for "X times a week", weeks in a row that
     * reached the target. What is still open today (or this week) does not break it.
     *
     * @param  array<string, true>  $done
     */
    public static function streak(object $task, array $done, string $today): int
    {
        $day = CarbonImmutable::parse($today, 'UTC');
        $streak = 0;

        if ($task->frequency === 'weekly_count') {
            for ($week = 0; $week * 7 <= self::LOOKBACK_DAYS; $week++) {
                $date = $day->subWeeks($week)->toDateString();

                if (self::doneInWeek($done, $date) >= (int) $task->times_per_week) {
                    $streak++;
                } elseif ($week > 0) {
                    break;
                }
            }

            return $streak;
        }

        for ($back = 0; $back <= self::LOOKBACK_DAYS; $back++) {
            $date = $day->subDays($back)->toDateString();

            if ($date < $task->start_on) {
                break;
            }

            if (isset($done[$date])) {
                $streak++;
            } elseif ($back > 0 && self::appliesOn($task, $date)) {
                break;
            }
        }

        return $streak;
    }
}
