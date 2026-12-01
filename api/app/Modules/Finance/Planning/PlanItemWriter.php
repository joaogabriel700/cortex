<?php

namespace App\Modules\Finance\Planning;

use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/** A one-off estimate of a month: income, expense or a planned contribution (decision 43). */
class PlanItemWriter extends RecordWriter
{
    protected function table(): string
    {
        return 'monthly_plan_items';
    }

    protected function rules(?object $current): array
    {
        $uuid = Values::nullableUuid();

        return [
            'plan_id' => fn (mixed $v): ?string => $v === null ? 'required' : $uuid($v),
            'kind' => Values::oneOf(['income', 'expense', 'investment_in']),
            'description' => Values::text(200),
            'amount_cents' => Values::positiveCents(),
            'category_id' => $uuid,
            'investment_product_id' => $uuid,
            'sort_order' => Values::int32(),
        ];
    }

    protected function normalize(array $data): array
    {
        foreach (['plan_id', 'category_id', 'investment_product_id'] as $field) {
            if (is_string($data[$field])) {
                $data[$field] = strtolower($data[$field]);
            }
        }

        return $data;
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        if ($data['category_id'] !== null && $data['kind'] === 'investment_in') {
            throw Fields::failure([['category_id', 'prohibited']]);
        }

        if ($data['investment_product_id'] !== null && $data['kind'] !== 'investment_in') {
            throw Fields::failure([['investment_product_id', 'prohibited']]);
        }

        if ($current !== null && $data['plan_id'] !== $current->plan_id) {
            throw new ProblemException('identity_field_immutable', 422);
        }

        $own = fn (string $table, string $recordId) => DB::table($table)->where('user_id', $userId)
            ->where('id', $recordId)->whereNull('deleted_at');
        $plan = $own('monthly_plans', $data['plan_id'])->first();

        if ($plan === null
            || ($data['category_id'] !== null && ! $own('categories', $data['category_id'])->where('kind', $data['kind'])->exists())
            || ($data['investment_product_id'] !== null
                && ! $own('investment_products', $data['investment_product_id'])->where('currency', $plan->currency)->exists())) {
            throw new ProblemException('invalid_reference', 422);
        }
    }

    /** A fulfilled item has a record pointing at it: that goes first. */
    protected function guardDelete(object $current): void
    {
        if (DB::table('v_plan_items')->where('user_id', $current->user_id)->where('id', $current->id)->where('fulfilled', true)->exists()) {
            throw new ProblemException('has_live_children', 409);
        }
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'plan_id' => $row->plan_id,
            'kind' => $row->kind,
            'description' => $row->description,
            'amount_cents' => (int) $row->amount_cents,
            'category_id' => $row->category_id,
            'investment_product_id' => $row->investment_product_id,
            'sort_order' => (int) $row->sort_order,
        ];
    }
}
