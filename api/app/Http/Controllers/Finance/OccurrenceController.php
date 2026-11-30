<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Recurrences\Occurrences;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Runs inside the tenant transaction. */
class OccurrenceController extends Controller
{
    public function __construct(private readonly Occurrences $occurrences) {}

    public function index(Request $request): JsonResponse
    {
        [$from, $to] = [$request->query('from'), $request->query('to')];
        $status = $request->query('status');
        $recurrence = $request->query('recurrence_id');
        $errors = [];

        foreach (['from' => $from, 'to' => $to] as $field => $value) {
            if (Values::date()($value) !== null) {
                $errors[] = [$field, 'date'];
            }
        }

        // At most 13 months.
        if ($errors === [] && ($to < $from
            || $to >= CarbonImmutable::parse($from, 'UTC')->addMonthsNoOverflow(13)->toDateString())) {
            $errors[] = ['to', 'out_of_range'];
        }

        if ($status !== null && ! in_array($status, ['pending', 'confirmed', 'skipped'], true)) {
            $errors[] = ['status', 'in'];
        }

        if ($recurrence !== null && ! (is_string($recurrence) && Str::isUuid($recurrence))) {
            $errors[] = ['recurrence_id', 'uuid'];
        }

        if ($errors !== []) {
            throw Fields::failure($errors);
        }

        return response()->json([
            'data' => $this->occurrences->between($request->user()->id, $from, $to, $status, $recurrence),
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $this->occurrences->update($request->user()->id, $id, $request->headers->get('If-Match'), $request->json()->all());

        return response()->json(['data' => $data], 200, ['ETag' => '"'.$data['sync_version'].'"']);
    }

    public function confirm(Request $request, string $id): JsonResponse
    {
        [$data, $created] = $this->occurrences->confirm(
            $request->user()->id, $id, $request->json()->all(), $request->query('confirm_paid') === '1',
        );

        return response()->json(['data' => $data], $created ? 201 : 200);
    }
}
