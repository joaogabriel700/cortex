<?php

namespace App\Modules\Attachments;

use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/** The description of a stored file. The bytes are checked and stored by the controller. */
class AttachmentWriter extends RecordWriter
{
    public const MAX_PER_OWNER = 20;

    protected function table(): string
    {
        return 'attachments';
    }

    protected function rules(?object $current): array
    {
        return [
            'application_id' => Values::nullableUuid(),
            'concept_id' => Values::nullableUuid(),
            'file_name' => Values::text(160),
            'media_type' => Values::oneOf(array_keys(FileCheck::EXTENSIONS)),
            'size_bytes' => Values::integer(1, FileCheck::MAX_BYTES),
            'sha256' => fn (mixed $v): ?string => is_string($v) && preg_match('/^[0-9a-f]{64}$/D', $v) === 1 ? null : 'invalid',
            'storage_key' => fn (mixed $v): ?string => is_string($v) && preg_match('~^[0-9a-f-]{36}/[0-9a-f-]{36}$~D', $v) === 1 ? null : 'invalid',
        ];
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        $owner = self::owner($data);

        if ($owner === null || ! DB::table($owner[0])->where('user_id', $userId)->where('id', $owner[2])->whereNull('deleted_at')->exists()) {
            throw new ProblemException('invalid_reference', 422);
        }

        if ($current === null && DB::table('attachments')->where('user_id', $userId)->where($owner[1], $owner[2])->whereNull('deleted_at')->count() >= self::MAX_PER_OWNER) {
            throw new ProblemException('too_many_attachments', 422);
        }
    }

    /** @return array{0: string, 1: string, 2: string}|null table, column and id of the owner */
    public static function owner(array $data): ?array
    {
        return match (true) {
            ($data['application_id'] ?? null) !== null && ($data['concept_id'] ?? null) === null => ['job_applications', 'application_id', strtolower($data['application_id'])],
            ($data['concept_id'] ?? null) !== null && ($data['application_id'] ?? null) === null => ['concepts', 'concept_id', strtolower($data['concept_id'])],
            default => null,
        };
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'application_id' => $row->application_id, 'concept_id' => $row->concept_id, 'file_name' => $row->file_name,
            'media_type' => $row->media_type, 'size_bytes' => (int) $row->size_bytes, 'sha256' => $row->sha256,
        ];
    }
}
