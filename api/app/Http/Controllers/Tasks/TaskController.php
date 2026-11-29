<?php

namespace App\Http\Controllers\Tasks;

use App\Http\Controllers\Finance\RecordController;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Modules\Finance\Support\Values;
use App\Modules\Tasks\DayView;
use App\Modules\Tasks\TaskWriter;
use App\Support\Http\Fields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TaskController extends RecordController
{
    public function __construct(private readonly TaskWriter $tasks, private readonly DayView $days)
    {
        parent::__construct($tasks);
    }

    public function day(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $today = OccurrenceGenerator::today($userId);
        $date = $request->query('date', $today);

        if (Values::date()($date) !== null) {
            throw Fields::failure([['date', 'date']]);
        }

        return response()->json(['data' => $this->days->of($userId, $date, $today)]);
    }

    public function routines(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        return response()->json(['data' => $this->days->routines($userId, OccurrenceGenerator::today($userId))]);
    }

    public function done(Request $request, string $id): Response
    {
        $this->tasks->mark($request->user()->id, $id, $request->json()->all());

        return response()->noContent();
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->writer->delete($request->user()->id, $id, $request->headers->get('If-Match'));

        return response()->noContent();
    }
}
