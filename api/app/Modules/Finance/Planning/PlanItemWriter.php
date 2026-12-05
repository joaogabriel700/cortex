<?php

namespace App\Modules\Finance\Planning;

use App\Modules\Finance\Support\DatabaseErrors;
use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** A one-off estimate of a month: income, expense or a planned contribution (decision 43). */
class PlanItemWriter extends RecordWriter
{
    protected function table(): string
    {
        return 'monthly_plan_items';
    }

    /** course_id is optional in the request: the plan screen does not send it and keeps it. */
    public function create(string $userId, array $input): array
    {
        return parent::create($userId, $input + ['course_id' => null]);
    }

    public function update(string $userId, string $id, ?string $ifMatch, array $input): object
    {
        $current = $this->find($userId, $id);

        return parent::update($userId, $id, $ifMatch, $input + ['course_id' => $current?->course_id]);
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
            'course_id' => $uuid,
        ];
    }

    protected function normalize(array $data): array
    {
        foreach (['plan_id', 'category_id', 'investment_product_id', 'course_id'] as $field) {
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

        if ($data['course_id'] !== null) {
            if ($data['kind'] !== 'expense' || ! $own('courses', $data['course_id'])->where('currency', $plan->currency)->exists()) {
                throw new ProblemException('invalid_reference', 422);
            }

            // One live item per course: planning it again would count its price twice.
            if (DB::table('monthly_plan_items')->where('user_id', $userId)->where('course_id', $data['course_id'])
                ->whereNull('deleted_at')->where('id', '<>', $id)->exists()) {
                throw new ProblemException('course_already_planned', 409);
            }
        }
    }

    /** A fulfilled item has a record pointing at it: that goes first. */
    protected function guardDelete(object $current): void
    {
        if (DB::table('v_plan_items')->where('user_id', $current->user_id)->where('id', $current->id)->where('fulfilled', true)->exists()) {
            throw new ProblemException('has_live_children', 409);
        }
    }

    private const RECORDS = ['transaction' => 'transactions', 'card_purchase' => 'card_purchases'];

    /**
     * Records of the month of the plan that could fulfil the item: same kind and currency, and
     * not tied to a plan item or a recurrence yet.
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(string $userId, string $itemId): array
    {
        [$item, $plan] = $this->item($userId, $itemId);
        $next = CarbonImmutable::parse($plan->month, 'UTC')->addMonthNoOverflow()->toDateString();
        $found = DB::select(<<<'SQL'
            SELECT 'transaction' AS record_type, t.id, t.occurred_on AS date, t.description, t.amount_cents, t.sync_version
              FROM transactions t
              LEFT JOIN accounts a ON a.user_id = t.user_id AND a.id = t.account_id
              LEFT JOIN investment_products i ON i.user_id = t.user_id AND i.id = t.investment_product_id
             WHERE t.user_id = ? AND t.deleted_at IS NULL AND t.plan_item_id IS NULL AND t.recurrence_occurrence_id IS NULL
               AND t.kind = ? AND t.occurred_on >= ? AND t.occurred_on < ? AND coalesce(a.currency, i.currency) = ?
               AND (?::uuid IS NULL OR t.investment_product_id = ?::uuid)
            UNION ALL
            SELECT 'card_purchase', p.id, p.purchased_on, p.description, p.total_cents, p.sync_version
              FROM card_purchases p
              JOIN credit_cards c ON c.user_id = p.user_id AND c.id = p.card_id
             WHERE p.user_id = ? AND ? = 'expense' AND p.kind = 'purchase' AND p.deleted_at IS NULL
               AND p.plan_item_id IS NULL AND p.recurrence_occurrence_id IS NULL AND c.currency = ?
               AND ((p.purchased_on >= ? AND p.purchased_on < ?) OR EXISTS (
                    SELECT 1 FROM card_installments n JOIN card_invoices v ON v.user_id = n.user_id AND v.id = n.invoice_id
                     WHERE n.user_id = p.user_id AND n.purchase_id = p.id AND n.deleted_at IS NULL AND v.reference_month = ?))
             ORDER BY date DESC, id LIMIT 100
            SQL, [
            $userId, $item->kind, $plan->month, $next, $plan->currency, $item->investment_product_id, $item->investment_product_id,
            $userId, $item->kind, $plan->currency, $plan->month, $next, $plan->month,
        ]);

        return array_map(fn (object $row) => [
            'record_type' => $row->record_type, 'record_id' => $row->id, 'date' => $row->date, 'description' => $row->description,
            'amount_cents' => (int) $row->amount_cents, 'record_sync_version' => (int) $row->sync_version,
        ], $found);
    }

    /**
     * Ties a record to the item (decision 17). The link lives on the record; from then on the
     * item leaves the planned amounts and the record takes its place, so nothing counts twice.
     */
    public function link(string $userId, string $itemId, string $type, string $recordId, int $version): void
    {
        $this->lock($userId);
        [$item, $plan] = $this->item($userId, $itemId);
        $table = self::RECORDS[$type];
        $record = DB::table($table)->where('user_id', $userId)->where('id', $recordId)->whereNull('deleted_at')->first()
            ?? throw new ProblemException('invalid_reference', 422);

        // A retry of the same request writes nothing.
        if ($record->plan_item_id === $item->id) {
            return;
        }

        if ((int) $record->sync_version !== $version) {
            throw new ProblemException('version_conflict', 412);
        }

        if ($item->fulfilled) {
            throw new ProblemException('link_plan_item_twice', 409);
        }

        if ($record->plan_item_id !== null || $record->recurrence_occurrence_id !== null) {
            throw new ProblemException('record_already_linked', 409);
        }

        $sameKind = $type === 'transaction' ? $record->kind === $item->kind : $item->kind === 'expense' && $record->kind === 'purchase';

        if (! $sameKind) {
            throw new ProblemException('link_plan_kind', 422);
        }

        [$source, $sourceId] = match (true) {
            $type === 'card_purchase' => ['credit_cards', $record->card_id],
            $record->account_id !== null => ['accounts', $record->account_id],
            default => ['investment_products', $record->investment_product_id],
        };

        if (DB::table($source)->where('user_id', $userId)->where('id', $sourceId)->value('currency') !== $plan->currency) {
            throw new ProblemException('link_plan_currency', 422);
        }

        if ($item->investment_product_id !== null && $record->investment_product_id !== $item->investment_product_id) {
            throw new ProblemException('link_plan_product', 422);
        }

        $this->tie($userId, $table, $record, $item->id);
    }

    /** Without a link there is nothing to do. */
    public function unlink(string $userId, string $itemId): void
    {
        $this->lock($userId);
        [$item] = $this->item($userId, $itemId);

        foreach (self::RECORDS as $table) {
            $record = DB::table($table)->where('user_id', $userId)->where('plan_item_id', $item->id)->whereNull('deleted_at')->first();

            if ($record !== null) {
                $this->tie($userId, $table, $record, null);
            }
        }
    }

    /** @return array{0: object, 1: object} the live item, with "fulfilled", and its plan */
    private function item(string $userId, string $itemId): array
    {
        $item = DB::table('v_plan_items')->where('user_id', $userId)->where('id', $itemId)->first()
            ?? throw new ProblemException('not_found', 404);

        return [$item, DB::table('monthly_plans')->where('user_id', $userId)->where('id', $item->plan_id)->first()];
    }

    private function tie(string $userId, string $table, object $record, ?string $itemId): void
    {
        try {
            DB::table($table)->where('user_id', $userId)->where('id', $record->id)
                ->update(['plan_item_id' => $itemId, 'updated_at' => $this->nextInstant($record), 'last_device_id' => null]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            DB::statement('SET CONSTRAINTS ALL DEFERRED');
        } catch (QueryException $e) {
            throw DatabaseErrors::toProblem($e);
        }
    }

    /** @return array<string, array{type: string, id: string}> what fulfils each item, by item id */
    public function fulfilments(string $userId, array $itemIds): array
    {
        $found = [];

        foreach (self::RECORDS as $type => $table) {
            foreach (DB::table($table)->where('user_id', $userId)->whereIn('plan_item_id', $itemIds)->whereNull('deleted_at')
                ->get(['id', 'plan_item_id']) as $row) {
                $found[$row->plan_item_id] = ['type' => $type, 'id' => $row->id];
            }
        }

        return $found;
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'course_id' => $row->course_id ?? null,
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
