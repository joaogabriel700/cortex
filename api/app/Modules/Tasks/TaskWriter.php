<?php

namespace App\Modules\Tasks;

use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TaskWriter extends RecordWriter
{
    protected function table(): string
    {
        return 'tasks';
    }

    protected function rules(?object $current): array
    {
        $date = fn (mixed $v): ?string => $v === null ? null : Values::date()($v);
        $optional = fn (\Closure $rule) => fn (mixed $v): ?string => $v === null ? null : $rule($v);

        return [
            'title' => Values::text(200),
            'area' => Values::text(40, nullable: true),
            'kind' => Values::oneOf(['once', 'routine']),
            'due_on' => $date,
            'completed_on' => $date,
            'discarded_at' => Values::nullableInstant(),
            'frequency' => $optional(Values::oneOf(['daily', 'weekdays', 'days', 'weekly_count'])),
            'weekdays' => $optional(Values::integer(1, 127)),
            'times_per_week' => $optional(Values::integer(1, 7)),
            'start_on' => $date,
            'ended_on' => $date,
        ];
    }

    protected function normalize(array $data): array
    {
        if ($data['discarded_at'] !== null) {
            $data['discarded_at'] = Values::instant($data['discarded_at']);
        }

        return $data;
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        if ($current !== null && $data['kind'] !== $current->kind) {
            throw new ProblemException('identity_field_immutable', 422);
        }

        $once = $data['kind'] === 'once';
        $required = $once ? ['due_on'] : ['frequency', 'start_on'];
        $forbidden = $once ? ['frequency', 'weekdays', 'times_per_week', 'start_on', 'ended_on'] : ['due_on', 'completed_on', 'discarded_at'];

        if (! $once) {
            foreach (['weekdays' => 'days', 'times_per_week' => 'weekly_count'] as $field => $frequency) {
                if ($data['frequency'] === $frequency) {
                    $required[] = $field;
                } else {
                    $forbidden[] = $field;
                }
            }
        }

        $errors = [
            ...array_map(fn (string $f) => [$f, 'required'], array_values(array_filter($required, fn (string $f) => $data[$f] === null))),
            ...array_map(fn (string $f) => [$f, 'prohibited'], array_values(array_filter($forbidden, fn (string $f) => $data[$f] !== null))),
        ];

        if ($errors === [] && $data['ended_on'] !== null && $data['ended_on'] < $data['start_on']) {
            $errors[] = ['ended_on', 'out_of_range'];
        }

        if ($errors !== []) {
            throw Fields::failure($errors);
        }
    }

    /**
     * Marks or unmarks a day. Setting the same state again changes nothing. For a one time task
     * the day is when it was done; for a routine it must be a day it applies to.
     */
    public function mark(string $userId, string $id, array $input): void
    {
        $data = Fields::check($input, ['done' => Values::boolean(), 'date' => Values::date()]);
        $this->lock($userId);
        $task = Str::isUuid($id) ? $this->find($userId, $id) : null;
        $task ?? throw new ProblemException('not_found', 404);

        if ($data['date'] > OccurrenceGenerator::today($userId)) {
            throw Fields::failure([['date', 'out_of_range']]);
        }

        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.uP');

        if ($task->kind === 'once') {
            if ($task->discarded_at !== null) {
                throw new ProblemException('write_rejected', 409);
            }

            $completed = $data['done'] ? ($task->completed_on ?? $data['date']) : null;

            if ($completed !== $task->completed_on) {
                $this->change($userId, $task, ['completed_on' => $completed], $this->nextInstant($task));
            }

            return;
        }

        if ($data['done'] && ! Routine::appliesOn($task, $data['date'])) {
            throw Fields::failure([['date', 'out_of_range']]);
        }

        $check = DB::table('task_checks')->where('user_id', $userId)->where('task_id', $task->id)->where('done_on', $data['date']);
        $row = (clone $check)->first();

        if ($row === null) {
            if ($data['done']) {
                DB::table('task_checks')->insert(['id' => (string) Str::uuid7(), 'user_id' => $userId, 'task_id' => $task->id,
                    'done_on' => $data['date'], 'created_at' => $now, 'updated_at' => $now]);
            }
        } elseif ($data['done'] === ($row->deleted_at !== null)) {
            $check->update(['deleted_at' => $data['done'] ? null : $now, 'updated_at' => $now, 'last_device_id' => null]);
        }

        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    }

    public function toArray(object $row): array
    {
        $int = fn (mixed $v) => $v === null ? null : (int) $v;

        return $this->syncColumns($row) + [
            'title' => $row->title,
            'area' => $row->area,
            'kind' => $row->kind,
            'due_on' => $row->due_on,
            'completed_on' => $row->completed_on,
            'discarded_at' => Values::instant($row->discarded_at),
            'frequency' => $row->frequency,
            'weekdays' => $int($row->weekdays),
            'times_per_week' => $int($row->times_per_week),
            'start_on' => $row->start_on,
            'ended_on' => $row->ended_on,
        ];
    }
}
