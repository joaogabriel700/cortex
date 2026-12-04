<?php

namespace App\Modules\Career;

use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;

/** Selection processes (decision 21). The resume is only a name and a link: no file is stored. */
class ApplicationWriter extends RecordWriter
{
    public const STAGES = ['applied', 'test', 'interview', 'offer', 'closed'];

    private const FIELDS = [
        'company', 'role', 'stage', 'link', 'applied_on', 'interview_on', 'interview_time', 'salary', 'contacts',
        'resume_name', 'resume_link', 'notes',
    ];

    public const MAX_MORE = 10;

    protected function table(): string
    {
        return 'job_applications';
    }

    /** more_interviews is optional in the request: an app saved before it keeps them. */
    public function create(string $userId, array $input): array
    {
        return parent::create($userId, $input + ['more_interviews' => []]);
    }

    public function update(string $userId, string $id, ?string $ifMatch, array $input): object
    {
        $current = $this->find($userId, $id);

        return parent::update($userId, $id, $ifMatch, $input + ['more_interviews' => $current === null ? [] : self::more($current->more_interviews)]);
    }

    protected function columns(array $data): array
    {
        if (array_key_exists('more_interviews', $data)) {
            $data['more_interviews'] = json_encode($data['more_interviews'], JSON_UNESCAPED_UNICODE);
        }

        return $data;
    }

    protected function rules(?object $current): array
    {
        $date = fn (mixed $v): ?string => $v === null ? null : Values::date()($v);
        $link = fn (mixed $v): ?string => $v === null || (is_string($v) && mb_strlen($v) <= 500
            && preg_match('~^https?://[^\s]+$~iD', $v) === 1) ? null : 'invalid';

        return [
            'company' => Values::text(160),
            'role' => Values::text(160, nullable: true),
            'stage' => Values::oneOf(self::STAGES),
            'link' => $link,
            'applied_on' => $date,
            'interview_on' => $date,
            'interview_time' => fn (mixed $v): ?string => $v === null || (is_string($v)
                && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $v) === 1) ? null : 'invalid',
            'salary' => Values::text(80, nullable: true),
            'contacts' => Values::text(1000, nullable: true),
            'resume_name' => Values::text(160, nullable: true),
            'resume_link' => $link,
            'notes' => Values::text(5000, nullable: true),
            'more_interviews' => fn (mixed $v): ?string => is_array($v) && array_is_list($v) && count($v) <= self::MAX_MORE
                && array_filter($v, fn (mixed $item) => ! is_array($item) || array_keys($item) !== ['on', 'time'] || $date($item['on']) !== null || $item['on'] === null
                    || ($item['time'] !== null && (! is_string($item['time']) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $item['time']) !== 1))) === []
                ? null : 'invalid',
        ];
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        if (($data['interview_time'] !== null || $data['more_interviews'] !== []) && $data['interview_on'] === null) {
            throw Fields::failure([['interview_on', 'required']]);
        }
    }

    protected function normalize(array $data): array
    {
        // In date order, without repeats.
        $more = array_values(array_unique(array_map(fn (array $item) => ['on' => $item['on'], 'time' => $item['time']], $data['more_interviews']), SORT_REGULAR));
        usort($more, fn (array $a, array $b) => [$a['on'], $a['time'] ?? '99'] <=> [$b['on'], $b['time'] ?? '99']);

        return ['more_interviews' => $more] + $data;
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + array_intersect_key((array) $row, array_flip(self::FIELDS))
            + ['more_interviews' => self::more($row->more_interviews ?? '[]')];
    }

    /** The database keeps the keys in its own order. */
    private static function more(string $json): array
    {
        return array_map(fn (array $item) => ['on' => $item['on'], 'time' => $item['time']], json_decode($json, true));
    }
}
