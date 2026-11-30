<?php

namespace App\Modules\Finance\Goals;

use App\Modules\Tasks\Routine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Progress from what is linked to a goal (decision 19): money saved, tasks done, habits kept and
 * courses finished. The goal's percent is the average of the parts it has.
 */
class Progress
{
    public function __construct(private readonly GoalWriter $writer) {}

    /** @return array{percent: int, parts: list<array{type: string, done: int, total: int, percent: int}>} */
    public function of(object $goal, int $savedCents, string $today): array
    {
        $parts = [];
        $add = function (string $type, int $done, int $total) use (&$parts): void {
            if ($total > 0) {
                $parts[] = ['type' => $type, 'done' => $done, 'total' => $total, 'percent' => min(100, intdiv(max(0, $done) * 100, $total))];
            }
        };

        if ($goal->unit_price_cents !== null) {
            $add('money', $savedCents, (int) $goal->unit_price_cents * (int) $goal->quantity);
        }

        $tasks = collect($this->writer->linked($goal, 'task_ids'));
        $once = $tasks->where('kind', 'once')->whereNull('discarded_at');
        $add('tasks', $once->whereNotNull('completed_on')->count(), $once->count());

        [$kept, $expected] = [0, 0];
        // Habits count from the day the goal was created up to its deadline, or up to today.
        $since = CarbonImmutable::parse($goal->created_at)->setTimezone($this->timezone($goal->user_id))->toDateString();
        $until = $goal->target_date ?? $today;

        foreach ($tasks->where('kind', 'routine') as $routine) {
            [$done, $total] = $this->habit($routine, max($since, Routine::startOf($routine)), $until, $today);
            $kept += $done;
            $expected += $total;
        }

        $add('habits', $kept, $expected);

        $courses = collect($this->writer->linked($goal, 'course_ids'));
        $add('courses', $courses->where('stage', 'done')->count(), $courses->count());

        return [
            'percent' => $parts === [] ? 0 : intdiv(array_sum(array_column($parts, 'percent')), count($parts)),
            'parts' => $parts,
        ];
    }

    /** @return array{0: int, 1: int} days done and days expected in the period */
    private function habit(object $routine, string $from, string $until, string $today): array
    {
        $until = $routine->ended_on === null ? $until : min($until, $routine->ended_on);

        if ($from > $until) {
            return [0, 0];
        }

        // A very long deadline is cut, so this stays cheap.
        $first = CarbonImmutable::parse($from, 'UTC');
        $days = min((int) $first->diffInDays(CarbonImmutable::parse($until, 'UTC')) + 1, 1100);
        $done = DB::table('task_checks')->where('user_id', $routine->user_id)->where('task_id', $routine->id)
            ->whereNull('deleted_at')->whereBetween('done_on', [$from, min($until, $today)])->count();

        if ($routine->frequency === 'weekly_count') {
            return [$done, (int) ceil($days / 7) * (int) $routine->times_per_week];
        }

        $expected = 0;

        for ($i = 0; $i < $days; $i++) {
            $expected += Routine::appliesOn($routine, $first->addDays($i)->toDateString()) ? 1 : 0;
        }

        return [$done, $expected];
    }

    private function timezone(string $userId): string
    {
        return DB::table('users')->where('id', $userId)->value('timezone');
    }
}
