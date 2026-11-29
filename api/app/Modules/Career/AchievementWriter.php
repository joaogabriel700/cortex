<?php

namespace App\Modules\Career;

use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;

/** Achievements at work (decision 22), the base to update a resume. */
class AchievementWriter extends RecordWriter
{
    protected function table(): string
    {
        return 'achievements';
    }

    protected function rules(?object $current): array
    {
        return [
            'happened_on' => Values::date(),
            'title' => Values::text(160),
            'context' => Values::text(2000, nullable: true),
            'action' => Values::text(2000, nullable: true),
            'result' => Values::text(2000, nullable: true),
            'tags' => fn (mixed $v): ?string => is_array($v) && array_is_list($v) && count($v) <= 20
                && array_filter($v, fn (mixed $tag) => Values::text(40)($tag) !== null) === [] ? null : 'invalid',
        ];
    }

    protected function columns(array $data): array
    {
        if (array_key_exists('tags', $data)) {
            $data['tags'] = json_encode($data['tags'], JSON_UNESCAPED_UNICODE);
        }

        return $data;
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'happened_on' => $row->happened_on, 'title' => $row->title, 'context' => $row->context,
            'action' => $row->action, 'result' => $row->result, 'tags' => json_decode($row->tags, true),
        ];
    }
}
