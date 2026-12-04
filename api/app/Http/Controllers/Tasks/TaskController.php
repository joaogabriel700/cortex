<?php

namespace App\Http\Controllers\Tasks;

use App\Http\Controllers\Finance\RecordController;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Modules\Finance\Support\Values;
use App\Modules\Tasks\DayView;
use App\Modules\Tasks\TaskWriter;
use App\Support\Http\Fields;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

    /** Every task and routine that was not discarded, to link them to a goal. */
    public function index(Request $request): JsonResponse
    {
        $rows = DB::table('tasks')->where('user_id', $request->user()->id)->whereNull('deleted_at')->whereNull('discarded_at')
            ->orderByDesc('created_at')->orderBy('id')->get();
        // The goals each task counts for, to show on its card.
        $goals = DB::table('goal_links as l')->join('goals as g', fn ($join) => $join->on('g.id', 'l.goal_id')->on('g.user_id', 'l.user_id'))
            ->where('l.user_id', $request->user()->id)->whereNotNull('l.task_id')->whereNull('l.deleted_at')->whereNull('g.deleted_at')
            ->orderBy('g.priority')->orderBy('g.name')->get(['l.task_id', 'g.id', 'g.name'])->groupBy('task_id');

        return response()->json(['data' => $rows->map(fn (object $row) => $this->writer->toArray($row) + [
            'goals' => ($goals[$row->id] ?? collect())->map(fn (object $goal) => ['id' => $goal->id, 'name' => $goal->name])->values()->all(),
        ])->all()]);
    }

    public function calendar(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        [$from, $to] = [$request->query('from'), $request->query('to')];

        if (Values::date()($from) !== null || Values::date()($to) !== null) {
            throw Fields::failure([['from', 'date']]);
        }

        // A month grid has six weeks.
        if ($to < $from || $to > CarbonImmutable::parse($from, 'UTC')->addDays(45)->toDateString()) {
            throw Fields::failure([['to', 'out_of_range']]);
        }

        return response()->json(['data' => $this->days->calendar($userId, $from, $to, OccurrenceGenerator::today($userId))]);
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
