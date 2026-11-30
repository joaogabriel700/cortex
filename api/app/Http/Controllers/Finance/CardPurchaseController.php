<?php

namespace App\Http\Controllers\Finance;

use App\Modules\Finance\Cards\CardPurchaseWriter;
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

    /** ?confirm_paid=1: sent only after the person saw which paid invoices would change. */
    private function confirmation(Request $request): void
    {
        $this->writer->confirmPaid = $request->query('confirm_paid') === '1';
    }
}
