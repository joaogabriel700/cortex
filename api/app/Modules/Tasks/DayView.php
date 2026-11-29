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
            // Interviews show up with the tasks of their day.
            'interviews' => Interviews::between($userId, $date, $date),
            'week' => array_map(function (int $i) use ($monday, $once, $routines, $done, $today) {
                $day = $monday->addDays($i)->toDateString();
                $items = [...$this->onceOf($once, $day, $today), ...$this->routinesOf($routines, $done, $day, $today)];

                return ['date' => $day, 'done' => count(array_filter($items, fn (array $x) => $x['done'])), 'total' => count($items)];
            }, range(0, 6)),
            // Routines with fixed days only: "X times a week" has no day it must happen.
            'history' => array_map(function (int $back) use ($last, $routines, $done) {
                $day = $last->subDays($back)->toDateString();
                $due = $routines->filter(fn (object $r) => $r->frequency !== 'weekly_count' && Routine::appliesOn($r, $day));

                return ['date' => $day, 'done' => $due->filter(fn (object $r) => isset($done[$r->id][$day]))->count(), 'total' => $due->count()];
            }, range(self::HISTORY_DAYS - 1, 0)),
        ];
    }

    /** Every routine, ended ones too, to manage them. */
    public function routines(string $userId, string $today): array
    {
        [$tasks, $done] = $this->load($userId, $today, $today);

        return $tasks->where('kind', 'routine')->map(fn (object $r) => $this->writer->toArray($r)
            + ['streak' => Routine::streak($r, $done[$r->id] ?? [], $today)])->values()->all();
    }

    private function load(string $userId, string $today, string $date): array
    {
        $tasks = DB::table('tasks')->where('user_id', $userId)->whereNull('deleted_at')->orderBy('created_at')->orderBy('id')->get();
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
            || ($date === $today && $t->due_on < $today && $t->completed_on === null))
            ->map(fn (object $t) => $this->writer->toArray($t) + [
                'done' => $t->completed_on !== null,
                'late' => $t->due_on < min($date, $today) && $t->completed_on === null,
                // Seen on a past day: it was not done then and moved on.
                'moved' => $date < $today && $t->completed_on !== $date,
            ])->sortBy([['done', 'asc'], ['due_on', 'asc']])->values()->all();
    }

    private function routinesOf(Collection $routines, array $done, string $date, string $today): array
    {
        return $routines->filter(fn (object $r) => Routine::appliesOn($r, $date))->map(function (object $r) use ($done, $date, $today) {
            $mine = $done[$r->id] ?? [];

            return $this->writer->toArray($r) + [
                'done' => isset($mine[$date]),
                'week_done' => Routine::doneInWeek($mine, $date),
                'streak' => Routine::streak($r, $mine, $today),
            ];
        })->values()->all();
    }
}
