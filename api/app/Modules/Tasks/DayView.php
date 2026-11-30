<?php

namespace App\Modules\Tasks;

use App\Modules\Career\Interviews;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The list of a day (decision 14): its routines, its tasks and, today, the late ones (16). */
class DayView
{
    private const HISTORY_DAYS = 35;

    private const DISCARDED_SHOWN = 50;

    public function __construct(private readonly TaskWriter $writer) {}

    public function of(string $userId, string $date, string $today): array
    {
        [$tasks, $done] = $this->load($userId, $today, $date);
        $once = $tasks->where('kind', 'once')->whereNull('discarded_at');
        $routines = $tasks->where('kind', 'routine');
        $monday = CarbonImmutable::parse(Routine::monday($date), 'UTC');
        $last = CarbonImmutable::parse($today, 'UTC');

        return [
            'date' => $date,
            'today' => $today,
            'routines' => $this->routinesOf($routines, $done, $date, $today),
            'tasks' => $this->onceOf($once, $date, $today),
            // The latest discarded ones, to bring one back.
            'discarded' => $tasks->where('kind', 'once')->whereNotNull('discarded_at')->sortByDesc('discarded_at')
                ->take(self::DISCARDED_SHOWN)->map($this->writer->toArray(...))->values()->all(),
            // Interviews show up with the tasks of their day.
            'interviews' => Interviews::between($userId, $date, $date),
            'week' => array_map(function (int $i) use ($monday, $once, $routines, $done, $today) {
                $day = $monday->addDays($i)->toDateString();
                $items = [...$this->onceOf($once, $day, $today), ...$this->routinesOf($routines, $done, $day, $today)];

                return ['date' => $day, 'done' => count(array_filter($items, fn (array $x) => $x['done'])), 'total' => count($items)];
            }, range(0, 6)),
            // Routines with fixed days only: "X times a week" has no day it must happen. What was
            // done on a day always counts, whatever the rule says now.
            'history' => array_map(function (int $back) use ($last, $routines, $done) {
                $day = $last->subDays($back)->toDateString();
                $due = $routines->filter(fn (object $r) => Routine::ruleOn($r, $day)->frequency !== 'weekly_count'
                    && self::shows($r, $day, $done[$r->id] ?? []));

                return ['date' => $day, 'done' => $due->filter(fn (object $r) => isset($done[$r->id][$day]))->count(), 'total' => $due->count()];
            }, range(self::HISTORY_DAYS - 1, 0)),
        ];
    }

    /**
     * What the calendar shows between two days: one time tasks of those days, the ones without a
     * time still to schedule, routines with the days they were done, and interviews.
     */
    public function calendar(string $userId, string $from, string $to, string $today): array
    {
        [$tasks, $done] = $this->load($userId, $today, $from);
        $once = $tasks->where('kind', 'once')->whereNull('discarded_at');

        return [
            'today' => $today,
            'tasks' => $once->filter(fn (object $t) => $t->due_on !== null && $t->due_on >= $from && $t->due_on <= $to)
                ->map($this->writer->toArray(...))->values()->all(),
            'unscheduled' => $once->filter(fn (object $t) => $t->completed_on === null
                && ($t->due_on === null || ($t->due_on <= $today && $t->start_time === null)))
                ->map($this->writer->toArray(...))->values()->all(),
            'routines' => $tasks->where('kind', 'routine')->map(function (object $r) use ($done, $from, $to) {
                $mine = $done[$r->id] ?? [];
                $days = array_values(array_filter(array_keys($mine), fn (string $day) => $day >= $from && $day <= $to));
                sort($days);
                $first = CarbonImmutable::parse($from, 'UTC');
                $range = array_map(fn (int $i) => $first->addDays($i)->toDateString(), range(0, (int) $first->diffInDays(CarbonImmutable::parse($to, 'UTC'))));

                return $this->writer->toArray($r) + [
                    'done_dates' => $days,
                    // The days it shows on, by the rule valid on each one.
                    'days' => array_values(array_filter($range, fn (string $day) => isset($mine[$day])
                        || (Routine::ruleOn($r, $day)->frequency !== 'weekly_count' && Routine::appliesOn($r, $day)))),
                ];
            })->filter(fn (array $r) => $r['deleted_at'] === null || $r['days'] !== [])->values()->all(),
            'interviews' => Interviews::between($userId, $from, $to),
        ];
    }

    /** Every routine, ended ones too, to manage them. */
    public function routines(string $userId, string $today): array
    {
        [$tasks, $done] = $this->load($userId, $today, $today);

        return $tasks->where('kind', 'routine')->whereNull('deleted_at')->map(fn (object $r) => $this->writer->toArray($r)
            + ['streak' => Routine::streak($r, $done[$r->id] ?? [], $today)])->values()->all();
    }

    private function load(string $userId, string $today, string $date): array
    {
        // Deleted routines come too: the days before the deletion are history.
        $tasks = DB::table('tasks')->where('user_id', $userId)
            ->where(fn ($query) => $query->whereNull('deleted_at')->orWhere('kind', 'routine'))
            ->orderBy('created_at')->orderBy('id')->get();
        $zone = DB::table('users')->where('id', $userId)->value('timezone');

        foreach ($tasks as $task) {
            if ($task->deleted_at !== null) {
                // Deleted before the history was kept: it only shows where it was done.
                $task->deleted_on = $task->keep_history
                    ? CarbonImmutable::parse($task->deleted_at)->setTimezone($zone)->toDateString() : '0000-01-01';
            }
        }
        $since = CarbonImmutable::parse(min($today, $date), 'UTC')->subDays(Routine::LOOKBACK_DAYS + 7)->toDateString();
        $done = [];

        foreach (DB::table('task_checks')->where('user_id', $userId)->whereNull('deleted_at')->where('done_on', '>=', $since)
            ->get(['task_id', 'done_on']) as $check) {
            $done[$check->task_id][$check->done_on] = true;
        }

        return [$tasks, $done];
    }

    private function onceOf(Collection $once, string $date, string $today): array
    {
        return $once->filter(fn (object $t) => $t->due_on === $date || $t->completed_on === $date
            // Pending ones move to today until done, rescheduled or discarded.
            || ($date === $today && $t->due_on !== null && $t->due_on < $today && $t->completed_on === null))
            ->map(fn (object $t) => $this->writer->toArray($t) + [
                'done' => $t->completed_on !== null,
                'late' => $t->due_on !== null && $t->due_on < min($date, $today) && $t->completed_on === null,
                // Seen on a past day: it was not done then and moved on.
                'moved' => $date < $today && $t->completed_on !== $date,
            ])->sortBy([['done', 'asc'], ['due_on', 'asc']])->values()->all();
    }

    /** A routine shows on the days of its rule, and on any day it was done. */
    private static function shows(object $routine, string $date, array $done): bool
    {
        return isset($done[$date]) || Routine::appliesOn($routine, $date);
    }

    private function routinesOf(Collection $routines, array $done, string $date, string $today): array
    {
        return $routines->filter(fn (object $r) => self::shows($r, $date, $done[$r->id] ?? []))->map(function (object $r) use ($done, $date, $today) {
            $mine = $done[$r->id] ?? [];

            return $this->writer->toArray($r) + [
                'done' => isset($mine[$date]),
                'week_done' => Routine::doneInWeek($mine, $date),
                'streak' => Routine::streak($r, $mine, $today),
            ];
        })->values()->all();
    }
}
