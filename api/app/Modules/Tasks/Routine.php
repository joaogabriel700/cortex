<?php

namespace App\Modules\Tasks;

use Carbon\CarbonImmutable;

/** When a routine applies and its streak (decision 15). Weeks start on Monday. */
class Routine
{
    /** How far back the streak looks. */
    public const LOOKBACK_DAYS = 400;

    /** What makes a routine fall on a day. A change of these keeps the earlier values. */
    public const RULE = ['frequency', 'weekdays', 'times_per_week', 'start_on', 'ended_on'];

    /** @return list<object> earlier rules, each valid up to its "until" day, oldest first */
    public static function earlier(object $task): array
    {
        $history = $task->rule_history ?? [];

        // Decoded once per row: a streak asks for hundreds of days.
        return $task->rule_history = is_string($history) ? json_decode($history) : $history;
    }

    /** The rule that was valid on a day. */
    public static function ruleOn(object $task, string $date): object
    {
        foreach (self::earlier($task) as $rule) {
            if ($date <= $rule->until) {
                return $rule;
            }
        }

        return $task;
    }

    public static function startOf(object $task): string
    {
        return min($task->start_on, ...[$task->start_on, ...array_column(self::earlier($task), 'start_on')]);
    }

    public static function appliesOn(object $task, string $date): bool
    {
        // A deleted routine keeps its days before the deletion.
        if (isset($task->deleted_on) && $date >= $task->deleted_on) {
            return false;
        }

        $rule = self::ruleOn($task, $date);

        if ($date < $rule->start_on || ($rule->ended_on !== null && $date > $rule->ended_on)) {
            return false;
        }

        $weekday = CarbonImmutable::parse($date, 'UTC')->dayOfWeekIso; // 1 = Monday

        return match ($rule->frequency) {
            'weekdays' => $weekday <= 5,
            // Bit 0 is Monday.
            'days' => ((int) $rule->weekdays & (1 << ($weekday - 1))) !== 0,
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

            if ($date < self::startOf($task)) {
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
