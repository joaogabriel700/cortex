<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Planning\Compound;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The compound interest simulator: free, or for a goal. Writes nothing. */
class SimulationController extends Controller
{
    private const MAX_CENTS = 100_000_000_000_000;

    public function compound(Request $request, Compound $compound): JsonResponse
    {
        $cents = Values::integer(0, self::MAX_CENTS);
        $data = Fields::check($request->json()->all(), [
            'initial_cents' => $cents,
            'monthly_cents' => $cents,
            'annual_rate_bp' => Values::integer(0, 10_000),
            'months' => Values::integer(1, Compound::MAX_MONTHS),
            'target_cents' => fn (mixed $v): ?string => $v === null ? null : $cents($v),
        ]);

        return response()->json(['data' => $compound->simulate(
            $data['initial_cents'], $data['monthly_cents'], $data['annual_rate_bp'], $data['months'], $data['target_cents'],
        )]);
    }

    public function goal(Request $request, Compound $compound, string $id): JsonResponse
    {
        $number = fn (string $name) => is_string($request->query($name)) && preg_match('/^\d{1,15}$/D', $request->query($name)) === 1
            ? (int) $request->query($name) : null;
        $rate = $number('annual_rate_bp') ?? 0;
        $monthly = $number('monthly_cents');

        if ($rate > 10_000 || ($request->query('monthly_cents') !== null && $monthly === null)) {
            throw Fields::failure([['annual_rate_bp', 'out_of_range']]);
        }

        return response()->json(['data' => $compound->goal($request->user()->id, $id, $rate, $monthly)]);
    }
}
