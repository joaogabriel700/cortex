<?php

namespace App\Http\Controllers\Finance;

use App\Modules\Finance\Investments\BalanceCheckWriter;
use App\Modules\Finance\Investments\RateWriter;
use App\Modules\Finance\Support\IdentityWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Rates and balance checks of investments. */
class IdentityController
{
    public function putRate(Request $request, RateWriter $writer, string $id): JsonResponse
    {
        return $this->put($request, $writer, $id);
    }

    public function deleteRate(Request $request, RateWriter $writer, string $id): Response
    {
        return $this->delete($request, $writer, $id);
    }

    public function putCheck(Request $request, BalanceCheckWriter $writer, string $id): JsonResponse
    {
        return $this->put($request, $writer, $id);
    }

    public function deleteCheck(Request $request, BalanceCheckWriter $writer, string $id): Response
    {
        return $this->delete($request, $writer, $id);
    }

    private function put(Request $request, IdentityWriter $writer, string $id): JsonResponse
    {
        [$row, $created] = $writer->put(
            $request->user()->id, $id, $request->headers->get('If-Match'),
            $request->headers->get('If-None-Match') === '*', $request->json()->all(),
        );

        return response()->json(['data' => $writer->toArray($row)], $created ? 201 : 200, ['ETag' => $writer->etag($row)]);
    }

    private function delete(Request $request, IdentityWriter $writer, string $id): Response
    {
        $writer->delete($request->user()->id, $id, $request->headers->get('If-Match'));

        return response()->noContent();
    }
}
