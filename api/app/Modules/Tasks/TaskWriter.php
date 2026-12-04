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
    /** Optional in the request, so an app saved before the board keeps working. */
    private const OPTIONAL = ['board_stage', 'start_time', 'duration_minutes', 'priority', 'checklist'];

    public const MAX_STEPS = 20;

    protected function table(): string
    {
        return 'tasks';
    }

    protected function columns(array $data): array
    {
        // A deletion made from now on keeps the past of a routine as it was on screen.
        if (array_key_exists('checklist', $data)) {
            $data['checklist'] = json_encode($data['checklist'] ?? [], JSON_UNESCAPED_UNICODE);
        }

        return isset($data['deleted_at']) ? $data + ['keep_history' => true] : $data;
    }

    public function create(string $userId, array $input): array
    {
        return parent::create($userId, $input + array_fill_keys(self::OPTIONAL, null));
    }

    public function update(string $userId, string $id, ?string $ifMatch, array $input): object
    {
        $current = $this->find($userId, $id);

        // What was not sent stays as it is; leaving the date also leaves the time.
        foreach (self::OPTIONAL as $field) {
            $input += [$field => $current?->{$field} === null ? null : match ($field) {
                'duration_minutes', 'priority' => (int) $current->{$field},
                'checklist' => self::steps($current->{$field}),
                default => $current->{$field},
            }];
        }

        $before = $this->find($userId, $id);
        $row = parent::update($userId, $id, $ifMatch, $input);

        return $before?->kind === 'routine' ? $this->keepEarlierRule($userId, $before, $row) : $row;
    }

    /** When the rule changes, the one that was valid up to yesterday is kept for those days. */
    private function keepEarlierRule(string $userId, object $before, object $row): object
    {
        $rule = fn (object $task) => array_map(fn (string $field) => (string) $task->{$field}, Routine::RULE);
        $yesterday = CarbonImmutable::parse(OccurrenceGenerator::today($userId), 'UTC')->subDay()->toDateString();
        $history = json_decode($before->rule_history);
        $kept = $history === [] ? '' : end($history)->until;

        // Nothing to keep: same rule, no past yet, or yesterday already has its rule.
        if ($rule($before) === $rule($row) || $before->start_on > $yesterday || $kept >= $yesterday) {
            return $row;
        }

        $history[] = ['until' => $yesterday] + array_intersect_key((array) $before, array_flip(Routine::RULE));
        $this->change($userId, $row, ['rule_history' => json_encode($history)], $this->nextInstant($row));

        return $this->find($userId, $row->id);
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
            'board_stage' => $optional(Values::oneOf(['doing'])),
            'start_time' => fn (mixed $v): ?string => $v === null || (is_string($v)
                && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $v) === 1) ? null : 'invalid',
            'duration_minutes' => $optional(Values::integer(5, 1440)),
            'priority' => $optional(Values::integer(1, 3)),
            // Steps of the task: a title and whether it is done, nothing else.
            'checklist' => fn (mixed $v): ?string => $v === null || (is_array($v) && array_is_list($v) && count($v) <= self::MAX_STEPS
                && array_filter($v, fn (mixed $step) => ! is_array($step) || array_keys($step) !== ['title', 'done']
                    || ! is_string($step['title']) || trim($step['title']) === '' || mb_strlen($step['title']) > 200 || ! is_bool($step['done'])) === [])
                ? null : 'invalid',
        ];
    }

    protected function normalize(array $data): array
    {
        $data['checklist'] = array_map(fn (array $step) => ['title' => trim($step['title']), 'done' => $step['done']], $data['checklist'] ?? []);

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
        // A one time task may have no date: it waits in the inbox of the board.
        $required = $once ? [] : ['frequency', 'start_on'];
        $forbidden = $once ? ['frequency', 'weekdays', 'times_per_week', 'start_on', 'ended_on'] : ['due_on', 'completed_on', 'discarded_at', 'board_stage'];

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

        if ($once && $data['start_time'] !== null && $data['due_on'] === null) {
            $errors[] = ['due_on', 'required'];
        }

        if ($data['duration_minutes'] !== null && $data['start_time'] === null) {
            $errors[] = ['start_time', 'required'];
        }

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
            'board_stage' => $row->board_stage,
            'start_time' => $row->start_time,
            'duration_minutes' => $int($row->duration_minutes),
            'priority' => $int($row->priority),
            'checklist' => self::steps($row->checklist ?? '[]'),
        ];
    }

    /** The database keeps the keys in its own order: title first again. */
    private static function steps(string $json): array
    {
        return array_map(fn (array $step) => ['title' => $step['title'], 'done' => $step['done']], json_decode($json, true));
    }
}
