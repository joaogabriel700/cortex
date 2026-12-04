<?php

namespace App\Modules\Ideas;

use App\Modules\Finance\Goals\GoalWriter;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Modules\Studies\ConceptWriter;
use App\Modules\Tasks\TaskWriter;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The inbox of ideas (decision 17), and turning one into a task or a goal. */
class IdeaWriter extends RecordWriter
{
    public function __construct(private readonly TaskWriter $tasks, private readonly GoalWriter $goals, private readonly ConceptWriter $concepts) {}

    protected function table(): string
    {
        return 'ideas';
    }

    protected function rules(?object $current): array
    {
        return ['content' => Values::text(2000)];
    }

    /**
     * Creates the task (for today), the goal (without money) or the concept to study from the first line, and keeps the
     * idea marked. A repeat with the same record_id returns the same result.
     */
    public function convert(string $userId, string $id, array $input): object
    {
        $data = Fields::check($input, [
            'target' => Values::oneOf(['task', 'goal', 'concept']),
            'record_id' => fn (mixed $v): ?string => is_string($v) && Str::isUuid($v, 7) ? null : 'uuid',
        ]);
        $this->lock($userId);
        $idea = Str::isUuid($id) ? $this->find($userId, $id) : null;
        $idea ?? throw new ProblemException('not_found', 404);
        $recordId = strtolower($data['record_id']);

        if ($idea->converted_to !== null) {
            return $idea->converted_to === $data['target'] && $idea->converted_id === $recordId
                ? $idea : throw new ProblemException('write_rejected', 409);
        }

        $title = trim(strtok(trim($idea->content), "\r\n"));

        if ($data['target'] === 'task') {
            $this->tasks->create($userId, [
                'id' => $recordId, 'title' => mb_substr($title, 0, 200), 'area' => null, 'kind' => 'once',
                'due_on' => OccurrenceGenerator::today($userId), 'completed_on' => null, 'discarded_at' => null,
                'frequency' => null, 'weekdays' => null, 'times_per_week' => null, 'start_on' => null, 'ended_on' => null,
            ]);
        } elseif ($data['target'] === 'concept') {
            // The first line is the title; the whole idea stays as the note.
            $this->concepts->create($userId, [
                'id' => $recordId, 'title' => mb_substr($title, 0, 160), 'note' => trim($idea->content), 'sources' => [], 'tags' => [],
                'cards' => [], 'level' => 'want', 'course_ids' => [], 'related_ids' => [],
            ]);
        } else {
            $this->goals->create($userId, [
                'id' => $recordId, 'name' => mb_substr($title, 0, 120), 'unit_price_cents' => null, 'quantity' => 1,
                'saved_cents' => 0, 'currency' => DB::table('users')->where('id', $userId)->value('default_currency'),
                'priority' => 2, 'link' => null, 'target_date' => null, 'purchased_at' => null, 'account_id' => null,
                'investment_product_id' => null, 'task_ids' => [], 'course_ids' => [],
            ]);
        }

        $this->change($userId, $idea, ['converted_to' => $data['target'], 'converted_id' => $recordId], $this->nextInstant($idea));

        return $this->find($userId, $idea->id);
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'content' => $row->content, 'converted_to' => $row->converted_to, 'converted_id' => $row->converted_id,
        ];
    }
}
