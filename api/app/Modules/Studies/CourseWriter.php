<?php

namespace App\Modules\Studies;

use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use Illuminate\Support\Facades\DB;

/** Courses (decision 10). Their price does not enter the financial plan yet. */
class CourseWriter extends RecordWriter
{
    protected function table(): string
    {
        return 'courses';
    }

    protected function rules(?object $current): array
    {
        return [
            'name' => Values::text(160),
            'area' => Values::text(40, nullable: true),
            'platform' => Values::text(80, nullable: true),
            // Only web addresses: it becomes a link on the screen.
            'link' => fn (mixed $v): ?string => $v === null || (is_string($v) && mb_strlen($v) <= 500
                && preg_match('~^https?://[^\s]+$~iD', $v) === 1) ? null : 'invalid',
            'price_cents' => fn (mixed $v): ?string => $v === null ? null : Values::integer(0, 9007199254740991)($v),
            'currency' => fn (mixed $v): ?string => is_string($v) && preg_match('/^[A-Z]{3}$/D', $v) === 1
                && DB::table('currencies')->where('code', $v)->exists() ? null : 'currency',
            'priority' => Values::integer(1, 3),
            'stage' => Values::oneOf(['wishlist', 'in_progress', 'paused', 'done']),
        ];
    }

    protected function writeChildren(string $userId, string $id, array $data, string $at): void
    {
        if (isset($data['deleted_at'])) {
            DB::table('concept_links')->where('user_id', $userId)->where('course_id', $id)->whereNull('deleted_at')
                ->update(['deleted_at' => $at, 'updated_at' => $at, 'last_device_id' => null]);
        }
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'name' => $row->name, 'area' => $row->area, 'platform' => $row->platform, 'link' => $row->link,
            'price_cents' => $row->price_cents === null ? null : (int) $row->price_cents,
            'currency' => $row->currency, 'priority' => (int) $row->priority, 'stage' => $row->stage,
        ];
    }
}
