<?php

namespace App\Http\Controllers\Finance;

use App\Modules\Finance\Cards\CardPurchaseWriter;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CardPurchaseController extends RecordController
{
    public function __construct(CardPurchaseWriter $writer)
    {
        parent::__construct($writer);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $row = $this->writer->find($request->user()->id, $id) ?? throw new ProblemException('not_found', 404);

        return $this->record($row);
    }

    public function store(Request $request): JsonResponse
    {
        $this->confirmation($request);

        return parent::store($request);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->confirmation($request);

        return parent::update($request, $id);
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->confirmation($request);
        $this->writer->delete($request->user()->id, $id, $request->headers->get('If-Match'));

        return response()->noContent();
    }

    /** Anticipates installments; "count" null means all that are still ahead. */
    public function anticipate(Request $request, string $id): JsonResponse
    {
        $this->confirmation($request);
        $data = Fields::check($request->json()->all(), [
            'count' => fn (mixed $v): ?string => $v === null || (is_int($v) && $v >= 1 && $v <= 120) ? null : 'out_of_range',
        ]);
        $userId = $request->user()->id;

        return $this->record($this->writer->anticipate(
            $userId, $id, $request->headers->get('If-Match'), $data['count'], OccurrenceGenerator::today($userId),
        ));
    }

    /** ?confirm_paid=1: sent only after the person saw which paid invoices would change. */
    private function confirmation(Request $request): void
    {
        $this->writer->confirmPaid = $request->query('confirm_paid') === '1';
    }
}
