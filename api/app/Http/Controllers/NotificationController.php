<?php

namespace App\Http\Controllers;

use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Modules\Finance\Support\Values;
use App\Modules\Notifications\Notices;
use App\Support\Http\Fields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Runs inside the tenant transaction. */
class NotificationController extends Controller
{
    public function index(Request $request, Notices $notices): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        $today = OccurrenceGenerator::today($userId);

        return response()->json(['data' => [
            'today' => $today,
            'preferences' => Notices::preferences($userId),
            'items' => $notices->of($userId, $today),
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $userId = $request->user()->getAuthIdentifier();
        $data = Fields::check($request->json()->all(), array_fill_keys(Notices::TYPES, Values::boolean()));

        DB::table('notification_preferences')->upsert(
            [['id' => $userId, 'user_id' => $userId] + $data],
            ['id'],
            Notices::TYPES,
        );

        return response()->json(['data' => Notices::preferences($userId)]);
    }
}
