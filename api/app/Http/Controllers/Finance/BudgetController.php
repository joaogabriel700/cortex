<?php

namespace App\Http\Controllers\Finance;

use App\Modules\Finance\Planning\BudgetWriter;
use App\Modules\Finance\Planning\MonthView;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Budgets and the planned against actual view of a month. */
class BudgetController extends RecordController
{
    public function __construct(private readonly BudgetWriter $budgets)
    {
        parent::__construct($budgets);
    }

    public function index(Request $request): JsonResponse
    {
        [$month, $currency] = $this->monthAndCurrency($request->query('month'), $request);
        $rows = DB::table('budgets')->where('user_id', $request->user()->id)->where('month', $month)
            ->where('currency', $currency)->whereNull('deleted_at')->orderBy('id')->get();

        return response()->json(['data' => $rows->map($this->writer->toArray(...))->all()]);
    }

    public function upsert(Request $request, string $id): JsonResponse
    {
        [$row, $created] = $this->budgets->put(
            $request->user()->id, $id, $request->headers->get('If-Match'),
            $request->headers->get('If-None-Match') === '*', $request->json()->all(),
        );

        return $this->record($row, $created ? 201 : 200);
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->writer->delete($request->user()->id, $id, $request->headers->get('If-Match'));

        return response()->noContent();
    }

    public function copy(Request $request): JsonResponse
    {
        $day = fn (mixed $v): ?string => Values::date()($v) ?? (str_ends_with($v, '-01') ? null : 'date');
        $data = Fields::check($request->json()->all(), [
            'from_month' => $day, 'to_month' => $day,
            'currency' => fn (mixed $v): ?string => is_string($v) && preg_match('/^[A-Z]{3}$/D', $v) === 1 ? null : 'currency',
        ]);

        return response()->json(['data' => $this->budgets->copy(
            $request->user()->id, $data['from_month'], $data['to_month'], $data['currency'],
        )]);
    }

    public function month(Request $request, MonthView $view, string $month): JsonResponse
    {
        [$first, $currency] = $this->monthAndCurrency($month, $request);

        return response()->json(['data' => $view->of($request->user()->id, $first, $currency)]);
    }

    /** @return array{0: string, 1: string} first day of "YYYY-MM" and the currency */
    private function monthAndCurrency(mixed $month, Request $request): array
    {
        $currency = $request->query('currency', 'BRL');
        $errors = [];

        if (! is_string($month) || Values::date()("{$month}-01") !== null) {
            $errors[] = ['month', 'date'];
        }

        if (! is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            $errors[] = ['currency', 'currency'];
        }

        if ($errors !== []) {
            throw Fields::failure($errors);
        }

        return ["{$month}-01", $currency];
    }
}
