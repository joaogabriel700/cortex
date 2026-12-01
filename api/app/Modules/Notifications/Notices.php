<?php

namespace App\Modules\Notifications;

use App\Modules\Career\Interviews;
use App\Modules\Finance\Planning\UpcomingBills;
use App\Modules\Tasks\DayView;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What deserves attention now. Derived from the records on every read: nothing is stored, so a paid
 * bill or a finished task simply stops showing. No amounts: the text may reach a locked screen.
 */
class Notices
{
    public const TYPES = ['bills', 'tasks', 'habits', 'reviews', 'interviews'];

    private const BILL_DAYS = 3;

    private const INTERVIEW_DAYS = 2;

    public function __construct(private readonly UpcomingBills $bills, private readonly DayView $day) {}

    /** @return array<string, bool> */
    public static function preferences(string $userId): array
    {
        $row = DB::table('notification_preferences')->where('user_id', $userId)->whereNull('deleted_at')->first();

        return array_combine(self::TYPES, array_map(fn (string $type) => $row === null || (bool) $row->{$type}, self::TYPES));
    }

    /** @return list<array{key: string, type: string, title: string, kind: ?string, date: string, late: bool}> */
    public function of(string $userId, string $today): array
    {
        $on = self::preferences($userId);
        $later = fn (int $days) => CarbonImmutable::parse($today, 'UTC')->addDays($days)->toDateString();
        $items = [];
        // The key carries the date: what stays pending is announced again only when it changes.
        $add = function (string $type, string $id, string $title, string $date, bool $late, ?string $kind = null) use (&$items) {
            $items[] = ['key' => "{$type}:{$id}:{$date}", 'type' => $type, 'title' => $title, 'kind' => $kind, 'date' => $date, 'late' => $late];
        };

        if ($on['bills']) {
            foreach ($this->bills->until($userId, $today, self::BILL_DAYS)['items'] as $bill) {
                $add('bills', $bill['id'], (string) $bill['title'], $bill['due_on'], $bill['due_on'] < $today, $bill['kind']);
            }
        }

        if ($on['tasks'] || $on['habits']) {
            $day = $this->day->of($userId, $today, $today);

            foreach ($on['tasks'] ? $day['tasks'] : [] as $task) {
                if (! $task['done']) {
                    $add('tasks', $task['id'], $task['title'], $today, $task['late']);
                }
            }

            foreach ($on['habits'] ? $day['routines'] : [] as $routine) {
                $weekMet = $routine['frequency'] === 'weekly_count' && $routine['week_done'] >= $routine['times_per_week'];

                if (! $routine['done'] && ! $weekMet && $routine['deleted_at'] === null) {
                    $add('habits', $routine['id'], $routine['title'], $today, false);
                }
            }
        }

        if ($on['reviews']) {
            foreach (DB::table('concepts')->where('user_id', $userId)->whereNull('deleted_at')->where('review_on', '<=', $today)
                ->orderBy('review_on')->orderBy('title')->get(['id', 'title', 'review_on']) as $concept) {
                $add('reviews', $concept->id, $concept->title, $concept->review_on, $concept->review_on < $today);
            }
        }

        if ($on['interviews']) {
            foreach (Interviews::between($userId, $today, $later(self::INTERVIEW_DAYS)) as $interview) {
                $add('interviews', $interview->id, $interview->company, $interview->interview_on, false);
            }
        }

        return $items;
    }
}
