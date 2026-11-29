<?php

namespace App\Modules\Finance\Goals;

use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GoalWriter extends RecordWriter
{
    private const SOURCES = ['account_id' => 'accounts', 'investment_product_id' => 'investment_products'];

    private const LINKS = ['task_ids' => ['tasks', 'task_id'], 'course_ids' => ['courses', 'course_id']];

    protected function table(): string
    {
        return 'goals';
    }

    protected function rules(?object $current): array
    {
        $cents = fn (int $min) => Values::integer($min, 9007199254740991);
        $ids = fn (mixed $v): ?string => is_array($v) && array_is_list($v) && count($v) <= 50
            && array_filter($v, fn (mixed $id) => ! is_string($id) || ! Str::isUuid($id)) === [] ? null : 'invalid';

        return [
            'name' => Values::text(120),
            // Null: a goal without money, followed only by what is linked to it.
            'unit_price_cents' => fn (mixed $v): ?string => $v === null ? null : $cents(1)($v),
            'quantity' => Values::integer(1, 9999),
            'saved_cents' => $cents(0),
            'currency' => fn (mixed $v): ?string => is_string($v) && preg_match('/^[A-Z]{3}$/D', $v) === 1
                && DB::table('currencies')->where('code', $v)->exists() ? null : 'currency',
            'priority' => Values::integer(1, 3),
            // Only web addresses: it becomes a link on the screen.
            'link' => fn (mixed $v): ?string => $v === null || (is_string($v) && mb_strlen($v) <= 500
                && preg_match('~^https?://[^\s]+$~iD', $v) === 1) ? null : 'invalid',
            'target_date' => fn (mixed $v): ?string => $v === null ? null : Values::date()($v),
            'purchased_at' => Values::nullableInstant(),
            'account_id' => Values::nullableUuid(),
            'investment_product_id' => Values::nullableUuid(),
            'task_ids' => $ids,
            'course_ids' => $ids,
        ];
    }

    protected function normalize(array $data): array
    {
        foreach (array_keys(self::SOURCES) as $field) {
            if (is_string($data[$field])) {
                $data[$field] = strtolower($data[$field]);
            }
        }

        foreach (array_keys(self::LINKS) as $field) {
            $data[$field] = array_values(array_unique(array_map(strtolower(...), $data[$field])));
            sort($data[$field]);
        }

        if ($data['purchased_at'] !== null) {
            $data['purchased_at'] = Values::instant($data['purchased_at']);
        }

        return $data;
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        if ($data['unit_price_cents'] === null
            && ($data['saved_cents'] !== 0 || $data['account_id'] !== null || $data['investment_product_id'] !== null)) {
            throw Fields::failure([['unit_price_cents', 'required']]);
        }

        foreach (self::LINKS as $field => [$table]) {
            if (DB::table($table)->where('user_id', $userId)->whereIn('id', $data[$field])->whereNull('deleted_at')->count()
                !== count($data[$field])) {
                throw new ProblemException('invalid_reference', 422);
            }
        }

        if ($data['account_id'] !== null && $data['investment_product_id'] !== null) {
            throw new ProblemException('invalid_reference', 422);
        }

        foreach (self::SOURCES as $field => $table) {
            if ($data[$field] === null) {
                continue;
            }

            if (! DB::table($table)->where('user_id', $userId)->where('id', $data[$field])
                ->where('currency', $data['currency'])->whereNull('deleted_at')->exists()) {
                throw new ProblemException('invalid_reference', 422);
            }

            // The same money must not count for two open goals.
            if ($data['purchased_at'] === null && DB::table('goals')->where('user_id', $userId)->where($field, $data[$field])
                ->where('id', '<>', $id)->whereNull('deleted_at')->whereNull('purchased_at')->exists()) {
                throw new ProblemException('goal_source_taken', 409);
            }
        }
    }

    protected function columns(array $data): array
    {
        return array_diff_key($data, self::LINKS);
    }

    protected function writeChildren(string $userId, string $id, array $data, string $at): void
    {
        $deleted = isset($data['deleted_at']);

        if (! $deleted && ! isset($data['task_ids'])) {
            return;
        }

        $mine = DB::table('goal_links')->where('user_id', $userId)->where('goal_id', $id);
        $wanted = [];

        foreach ($deleted ? [] : self::LINKS as $field => [, $column]) {
            foreach ($data[$field] as $other) {
                $wanted["{$column}:{$other}"] = [$column, $other];
            }
        }

        foreach ((clone $mine)->get() as $link) {
            $key = $link->task_id !== null ? "task_id:{$link->task_id}" : "course_id:{$link->course_id}";
            $keep = isset($wanted[$key]);
            unset($wanted[$key]);

            if ($keep === ($link->deleted_at !== null)) {
                (clone $mine)->where('id', $link->id)->update(['deleted_at' => $keep ? null : $at, 'updated_at' => $at, 'last_device_id' => null]);
            }
        }

        foreach ($wanted as [$column, $other]) {
            DB::table('goal_links')->insert([
                'id' => (string) Str::uuid7(), 'user_id' => $userId, 'goal_id' => $id, $column => $other,
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }
    }

    /** The linked records that still exist. */
    public function linked(object $row, string $field): array
    {
        [$table, $column] = self::LINKS[$field];

        return DB::table('goal_links as l')->join("{$table} as x", fn ($join) => $join->on('x.id', "l.{$column}")->on('x.user_id', 'l.user_id'))
            ->where('l.user_id', $row->user_id)->where('l.goal_id', $row->id)->whereNull('l.deleted_at')->whereNull('x.deleted_at')
            ->orderBy('x.id')->get(['x.*'])->all();
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'name' => $row->name,
            'unit_price_cents' => $row->unit_price_cents === null ? null : (int) $row->unit_price_cents,
            'quantity' => (int) $row->quantity,
            'saved_cents' => (int) $row->saved_cents,
            'currency' => $row->currency,
            'priority' => (int) $row->priority,
            'link' => $row->link,
            'target_date' => $row->target_date,
            'purchased_at' => Values::instant($row->purchased_at),
            'account_id' => $row->account_id,
            'investment_product_id' => $row->investment_product_id,
            'task_ids' => array_column($this->linked($row, 'task_ids'), 'id'),
            'course_ids' => array_column($this->linked($row, 'course_ids'), 'id'),
        ];
    }
}
