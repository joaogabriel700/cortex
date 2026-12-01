<?php

namespace App\Http\Controllers\Finance;

use App\Modules\Finance\Planning\MonthlyPlanWriter;
use App\Modules\Finance\Planning\PlanItemWriter;
use App\Modules\Finance\Planning\PlanSummary;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** The plan of a month and its items. */
class PlanController extends RecordController
{
    public function __construct(PlanItemWriter $items, private readonly MonthlyPlanWriter $plans)
    {
        parent::__construct($items);
    }

    /** Never creates: without a stored row the plan is null. */
    public function show(Request $request, PlanSummary $summary, string $month): JsonResponse
    {
        [$first, $currency] = $this->address($request, $month);
        $userId = $request->user()->id;
        $plan = $this->plans->find($userId, MonthlyPlanWriter::id($userId, $first, $currency));
        $items = $plan === null ? [] : DB::table('v_plan_items')->where('user_id', $userId)->where('plan_id', $plan->id)
            ->orderBy('sort_order')->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (object $row) => $this->writer->toArray($row) + ['fulfilled' => (bool) $row->fulfilled])->all();

        return response()->json(['data' => [
            'plan' => $plan === null ? null : $this->plans->toArray($plan),
            'items' => $items,
            'summary' => $summary->of($userId, $first, $currency, OccurrenceGenerator::today($userId)),
        ]]);
    }

    public function put(Request $request, string $month): JsonResponse
    {
        [$first, $currency] = $this->address($request, $month);
        $userId = $request->user()->id;
        $id = MonthlyPlanWriter::id($userId, $first, $currency);
        $body = $request->json()->all();

        if (($body['id'] ?? null) !== $id || array_key_exists('month', $body) || array_key_exists('currency', $body)) {
            throw Fields::failure([['id', 'invalid']]);
        }

        unset($body['id']);
        [$row, $created] = $this->plans->put(
            $userId, $id, $request->headers->get('If-Match'),
            $request->headers->get('If-None-Match') === '*', ['month' => $first, 'currency' => $currency] + $body,
        );

        return response()->json(['data' => $this->plans->toArray($row)], $created ? 201 : 200, ['ETag' => $this->plans->etag($row)]);
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->writer->delete($request->user()->id, $id, $request->headers->get('If-Match'));

        return response()->noContent();
    }

    /** @return array{0: string, 1: string} first day of "YYYY-MM" and the currency */
    private function address(Request $request, string $month): array
    {
        $currency = $request->query('currency', 'BRL');

        if (Values::date()("{$month}-01") !== null) {
            throw Fields::failure([['month', 'date']]);
        }

        if (! is_string($currency) || ! DB::table('currencies')->where('code', $currency)->exists()) {
            throw Fields::failure([['currency', 'currency']]);
        }

        return ["{$month}-01", $currency];
    }
}
