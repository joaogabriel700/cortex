<?php

namespace App\Modules\Studies;

use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use Illuminate\Support\Facades\DB;

/** Courses (decision 10). Their price enters the plan of a month through CoursePlanner. */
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
            // The month whose plan has the price, if any.
            'planned_month' => DB::table('monthly_plan_items as i')->join('monthly_plans as p', fn ($join) => $join->on('p.id', 'i.plan_id')->on('p.user_id', 'i.user_id'))
                ->where('i.user_id', $row->user_id)->where('i.course_id', $row->id)->whereNull('i.deleted_at')->value('p.month'),
        ];
    }
}
