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

    protected function table(): string
    {
        return 'job_applications';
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
        ];
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        if ($data['interview_time'] !== null && $data['interview_on'] === null) {
            throw Fields::failure([['interview_on', 'required']]);
        }
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + array_intersect_key((array) $row, array_flip(self::FIELDS));
    }
}
