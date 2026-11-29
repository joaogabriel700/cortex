<?php

namespace App\Modules\Finance\Recurrences;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Writes the occurrences of a recurrence, 12 months ahead. Needs the tenant transaction of the
 * user with the user's writes locked. Generated rows carry the updated_at of the recurrence,
 * so a later edit of an occurrence always wins.
 */
class OccurrenceGenerator
{
    /** Namespace of the deterministic ids (sync.md §6). */
    public const ID_NAMESPACE = 'bea5d7e4-d920-42eb-a455-3d5ac8f6abca';

    public static function id(string $recurrenceId, string $date): string
    {
        return Uuid::uuid5(self::ID_NAMESPACE, "occurrence|{$recurrenceId}|{$date}")->toString();
    }

    /** "Today" is the user's day, not the server's. */
    public static function today(string $userId): string
    {
        $timezone = DB::table('users')->where('id', $userId)->value('timezone');

        return CarbonImmutable::now($timezone)->toDateString();
    }

    /** Creates the missing dates from $from on. Existing and deleted rows are left alone. */
    public function ensure(object $recurrence, string $today, string $from): void
    {
        $rows = array_map(fn (string $date) => $this->row($recurrence, $date), $this->dates($recurrence, $today, $from));

        if ($rows !== []) {
            DB::table('recurrence_occurrences')->insertOrIgnore($rows);
        }
    }

    /**
     * After a change of the recurrence: only occurrences from today on that are pending follow it.
     * Confirmed, skipped and past ones stay as they are.
     */
    public function reconcile(object $recurrence, string $today): void
    {
        $wanted = $this->dates($recurrence, $today, max($today, $recurrence->start_date));

        $pending = DB::table('v_occurrence_status')
            ->where('user_id', $recurrence->user_id)->where('recurrence_id', $recurrence->id)
            ->where('scheduled_on', '>=', $today)->where('status', 'pending')
            ->where('updated_at', '<', $recurrence->updated_at)
            ->pluck('scheduled_on', 'id')->all();

        $removed = array_keys(array_diff($pending, $wanted));

        if ($removed !== []) {
            $this->mine($recurrence)->whereIn('id', $removed)
                ->update(['deleted_at' => $recurrence->updated_at, 'updated_at' => $recurrence->updated_at, 'last_device_id' => null]);
        }

        foreach ($wanted as $date) {
            $values = [
                'due_on' => $date, 'amount_cents' => $recurrence->amount_cents,
                'updated_at' => $recurrence->updated_at, 'last_device_id' => null,
            ];

            // A pending date takes the new values; one removed by an earlier change comes back.
            $this->mine($recurrence)->where('scheduled_on', $date)
                ->where(fn ($query) => $query->whereIn('id', array_keys($pending))->orWhereNotNull('deleted_at'))
                ->update($values + ['deleted_at' => null]);
        }

        $this->ensure($recurrence, $today, max($today, $recurrence->start_date));
    }

    private function mine(object $recurrence)
    {
        return DB::table('recurrence_occurrences')
            ->where('user_id', $recurrence->user_id)->where('recurrence_id', $recurrence->id);
    }

    /** @return list<string> */
    private function dates(object $recurrence, string $today, string $from): array
    {
        return Schedule::dates(
            $recurrence->frequency, (int) $recurrence->interval_count,
            $recurrence->day_of_month === null ? null : (int) $recurrence->day_of_month,
            $recurrence->start_date, $recurrence->end_date, $from,
            CarbonImmutable::parse($today, 'UTC')->addMonthsNoOverflow(12)->toDateString(),
        );
    }

    private function row(object $recurrence, string $date): array
    {
        return [
            'id' => self::id($recurrence->id, $date), 'user_id' => $recurrence->user_id,
            'recurrence_id' => $recurrence->id, 'scheduled_on' => $date, 'due_on' => $date,
            'amount_cents' => $recurrence->amount_cents,
            'created_at' => $recurrence->updated_at, 'updated_at' => $recurrence->updated_at,
        ];
    }
}
