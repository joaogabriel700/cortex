<?php

namespace App\Modules\Studies;

use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Concepts (decision 20) and their spaced review. The review dates are set by the server:
 * a concept being studied or mastered is reviewed after longer and longer gaps.
 */
class ConceptWriter extends RecordWriter
{
    /** Days until the next review at each step. */
    public const INTERVALS = [1, 3, 7, 14, 30, 60, 120];

    private const LINKS = ['course_ids', 'related_ids'];

    protected function table(): string
    {
        return 'concepts';
    }

    public function create(string $userId, array $input): array
    {
        [$row, $created] = parent::create($userId, $input);

        return [$created ? $this->schedule($userId, $row) : $row, $created];
    }

    public function update(string $userId, string $id, ?string $ifMatch, array $input): object
    {
        return $this->schedule($userId, parent::update($userId, $id, $ifMatch, $input));
    }

    /** Remembered: the next gap. Forgot: back to one day. Once a day: a repeat changes nothing. */
    public function review(string $userId, string $id, array $input): object
    {
        $data = Fields::check($input, ['remembered' => Values::boolean()]);
        $this->lock($userId);
        $row = Str::isUuid($id) ? $this->find($userId, $id) : null;
        $row ?? throw new ProblemException('not_found', 404);

        if ($row->level === 'want') {
            throw new ProblemException('write_rejected', 409);
        }

        $today = OccurrenceGenerator::today($userId);

        if ($row->last_reviewed_on === $today) {
            return $row;
        }

        // The step is the gap just set: 1 day after forgetting, then 3, 7, 14...
        $step = $data['remembered'] ? min((int) $row->review_step + 1, count(self::INTERVALS) - 1) : 0;
        $this->change($userId, $row, [
            'review_step' => $step, 'last_reviewed_on' => $today, 'review_on' => $this->after($today, self::INTERVALS[$step]),
        ], $this->nextInstant($row));

        return $this->find($userId, $row->id);
    }

    /** "Want to learn" is not reviewed; starting to study schedules the first review. */
    private function schedule(string $userId, object $row): object
    {
        $want = $row->level === 'want';

        if ($want === ($row->review_on === null)) {
            return $row;
        }

        $this->change($userId, $row, $want
            ? ['review_on' => null, 'review_step' => 0]
            : ['review_on' => $this->after(OccurrenceGenerator::today($userId), self::INTERVALS[0]), 'review_step' => 0],
            $this->nextInstant($row));

        return $this->find($userId, $row->id);
    }

    private function after(string $date, int $days): string
    {
        return CarbonImmutable::parse($date, 'UTC')->addDays($days)->toDateString();
    }

    protected function rules(?object $current): array
    {
        $texts = fn (int $items, int $length): Closure => function (mixed $v) use ($items, $length): ?string {
            if (! is_array($v) || ! array_is_list($v) || count($v) > $items) {
                return 'invalid';
            }

            foreach ($v as $item) {
                if (Values::text($length)($item) !== null) {
                    return 'invalid';
                }
            }

            return null;
        };
        $ids = fn (mixed $v): ?string => is_array($v) && array_is_list($v) && count($v) <= 50
            && array_filter($v, fn (mixed $id) => ! is_string($id) || ! Str::isUuid($id)) === [] ? null : 'invalid';

        return [
            'title' => Values::text(160),
            'note' => Values::freeText(20000),
            'sources' => $texts(20, 500),
            'tags' => $texts(20, 40),
            'cards' => function (mixed $v): ?string {
                if (! is_array($v) || ! array_is_list($v) || count($v) > 30) {
                    return 'invalid';
                }

                foreach ($v as $card) {
                    if (! is_array($card) || array_diff(array_keys($card), ['question', 'answer']) !== []
                        || Values::text(500)($card['question'] ?? null) !== null || Values::text(2000)($card['answer'] ?? null) !== null) {
                        return 'invalid';
                    }
                }

                return null;
            },
            'level' => Values::oneOf(['want', 'studying', 'mastered']),
            'course_ids' => $ids,
            'related_ids' => $ids,
        ];
    }

    protected function normalize(array $data): array
    {
        foreach (self::LINKS as $field) {
            $data[$field] = array_values(array_unique(array_map(strtolower(...), $data[$field])));
            sort($data[$field]);
        }

        // The same key order the database gives back, so a repeated request compares equal.
        $data['cards'] = array_map(fn (array $card) => ['question' => $card['question'], 'answer' => $card['answer']], $data['cards']);

        return $data;
    }

    protected function columns(array $data): array
    {
        foreach (['sources', 'tags', 'cards'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = json_encode($data[$field], JSON_UNESCAPED_UNICODE);
            }
        }

        return array_diff_key($data, array_flip(self::LINKS));
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        foreach (['course_ids' => 'courses', 'related_ids' => 'concepts'] as $field => $table) {
            // The same answer for a missing record and another user's.
            $found = DB::table($table)->where('user_id', $userId)->whereIn('id', $data[$field])->whereNull('deleted_at')->count();

            if ($found !== count($data[$field]) || in_array($id, $data[$field], true)) {
                throw new ProblemException('invalid_reference', 422);
            }
        }
    }

    protected function writeChildren(string $userId, string $id, array $data, string $at): void
    {
        $deleted = isset($data['deleted_at']);

        if (! $deleted && ! isset($data['course_ids'])) {
            return;
        }

        $gone = ['deleted_at' => $at, 'updated_at' => $at, 'last_device_id' => null];
        // A link between two concepts belongs to both, so it is one row seen from either side.
        $mine = DB::table('concept_links')->where('user_id', $userId)
            ->where(fn ($query) => $query->where('concept_id', $id)->orWhere('related_id', $id))->get();
        $wanted = $deleted ? [] : [
            ...array_map(fn (string $other) => "course:{$other}", $data['course_ids']),
            ...array_map(fn (string $other) => "related:{$other}", $data['related_ids']),
        ];
        $kept = [];

        foreach ($mine as $link) {
            $key = $link->course_id !== null ? "course:{$link->course_id}"
                : 'related:'.($link->concept_id === $id ? $link->related_id : $link->concept_id);
            $keep = in_array($key, $wanted, true) && ! isset($kept[$key]);

            if ($keep) {
                $kept[$key] = true;
            }

            if ($keep === ($link->deleted_at !== null)) {
                DB::table('concept_links')->where('user_id', $userId)->where('id', $link->id)
                    ->update($keep ? ['deleted_at' => null, 'updated_at' => $at] : $gone);
            }
        }

        foreach (array_diff($wanted, array_keys($kept)) as $key) {
            [$type, $other] = explode(':', $key);
            DB::table('concept_links')->insert([
                'id' => (string) Str::uuid7(), 'user_id' => $userId, 'concept_id' => $id,
                $type === 'course' ? 'course_id' : 'related_id' => $other, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
    }

    public function toArray(object $row): array
    {
        $links = DB::table('concept_links')->where('user_id', $row->user_id)->whereNull('deleted_at')
            ->where(fn ($query) => $query->where('concept_id', $row->id)->orWhere('related_id', $row->id))->get();
        $courses = $links->whereNotNull('course_id')->pluck('course_id')->all();
        $related = $links->whereNotNull('related_id')
            ->map(fn (object $link) => $link->concept_id === $row->id ? $link->related_id : $link->concept_id)->unique()->all();
        sort($courses);
        sort($related);

        return $this->syncColumns($row) + [
            'title' => $row->title, 'note' => $row->note,
            'sources' => json_decode($row->sources, true), 'tags' => json_decode($row->tags, true),
            'cards' => array_map(fn (array $c) => ['question' => $c['question'], 'answer' => $c['answer']], json_decode($row->cards, true)),
            'level' => $row->level, 'course_ids' => array_values($courses), 'related_ids' => array_values($related),
            'review_on' => $row->review_on, 'last_reviewed_on' => $row->last_reviewed_on,
        ];
    }
}
