<?php

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// owner(), as_(), taskBody() and routineBody() come from the other tests.

beforeEach(function () {
    Cache::flush();
    $this->travelTo('2026-03-18 15:00:00');
});

it('keeps a task without date in the inbox, schedules it and keeps what an old app does not send', function () {
    [$user, $browser] = owner($this);
    $body = taskBody(['due_on' => null]);
    $etag = $browser->post('/api/v1/tasks', $body, as_($user))->assertCreated()->headers->get('ETag');
    expect($browser->get('/api/v1/tasks/day')->json('data.tasks'))->toBe([]);

    $scheduled = ['due_on' => '2026-03-19', 'start_time' => '09:30', 'duration_minutes' => 45, 'board_stage' => 'doing'];
    $etag = $browser->put("/api/v1/tasks/{$body['id']}", $scheduled + collect($body)->except('id')->all(), as_($user, ['If-Match' => $etag]))
        ->assertOk()->headers->get('ETag');
    // taskBody() has none of the new fields, like an app saved before them.
    $browser->put("/api/v1/tasks/{$body['id']}", ['title' => 'Outro', 'due_on' => '2026-03-19'] + collect($body)->except('id')->all(), as_($user, ['If-Match' => $etag]))
        ->assertOk()->assertJsonPath('data.start_time', '09:30')->assertJsonPath('data.board_stage', 'doing');

    $routine = routineBody(['start_time' => '07:00', 'duration_minutes' => 30]);
    $browser->post('/api/v1/tasks', $routine, as_($user))->assertCreated();
    $browser->put("/api/v1/tasks/{$routine['id']}/done", ['date' => '2026-03-17', 'done' => true], as_($user))->assertNoContent();
    $data = $browser->get('/api/v1/tasks/calendar?from=2026-03-16&to=2026-03-22')->assertOk()->json('data');
    expect([$data['tasks'][0]['start_time'], $data['routines'][0]['done_dates']])->toBe(['09:30', ['2026-03-17']]);

    $browser->post('/api/v1/tasks', taskBody(['due_on' => null, 'start_time' => '10:00']), as_($user))->assertUnprocessable();
    $browser->get('/api/v1/tasks/calendar?from=2026-01-01&to=2026-12-31')->assertUnprocessable();
});

it('shows the calendar only to its owner', function () {
    [$user, $browser] = owner($this);
    $browser->post('/api/v1/tasks', taskBody(), as_($user))->assertCreated();
    $browser->post('/api/v1/tasks', routineBody(), as_($user))->assertCreated();

    [, $other] = owner($this);
    $data = $other->get('/api/v1/tasks/calendar?from=2026-03-16&to=2026-03-22')->assertOk()->json('data');
    expect([$data['tasks'], $data['routines'], $data['unscheduled']])->toBe([[], [], []]);
});

it('keeps the past of a routine when it is edited or deleted', function () {
    [$user, $browser] = owner($this);
    $body = routineBody(['start_on' => '2026-03-16']);
    $etag = $browser->post('/api/v1/tasks', $body, as_($user))->assertCreated()->headers->get('ETag');
    foreach (['2026-03-16', '2026-03-17'] as $date) {
        $browser->put("/api/v1/tasks/{$body['id']}/done", ['date' => $date, 'done' => true], as_($user))->assertNoContent();
    }
    $past = fn () => collect($browser->get('/api/v1/tasks/day')->json('data.history'))->keyBy('date')
        ->only(['2026-03-15', '2026-03-16', '2026-03-17'])->map(fn ($d) => [$d['done'], $d['total']])->values()->all();
    $before = [[0, 0], [1, 1], [1, 1]];
    expect($past())->toBe($before);

    // From every day to Mondays only, today being a Wednesday.
    $fields = collect($body)->except('id')->all();
    $etag = $browser->put("/api/v1/tasks/{$body['id']}", ['frequency' => 'days', 'weekdays' => 1] + $fields, as_($user, ['If-Match' => $etag]))
        ->assertOk()->headers->get('ETag');
    expect($past())->toBe($before)
        ->and($browser->get('/api/v1/tasks/day')->json('data.routines'))->toBe([])
        ->and($browser->get('/api/v1/tasks/day?date=2026-03-17')->json('data.routines.0.done'))->toBeTrue()
        ->and($browser->get('/api/v1/tasks/calendar?from=2026-03-16&to=2026-03-29')->json('data.routines.0.days'))
        ->toBe(['2026-03-16', '2026-03-17', '2026-03-23']);

    $browser->delete("/api/v1/tasks/{$body['id']}", as_($user, ['If-Match' => $etag]))->assertNoContent();
    expect($past())->toBe($before)
        ->and($browser->get('/api/v1/tasks/routines')->json('data'))->toBe([])
        ->and($browser->get('/api/v1/tasks/day?date=2026-03-17')->json('data.routines.0.deleted_at'))->not->toBeNull()
        ->and($browser->get('/api/v1/tasks/calendar?from=2026-03-18&to=2026-03-29')->json('data.routines'))->toBe([]);
});

it('lists a discarded task and brings it back, only for its owner', function () {
    [$user, $browser] = owner($this);
    $body = taskBody();
    $etag = $browser->post('/api/v1/tasks', $body, as_($user))->assertCreated()->headers->get('ETag');
    $fields = collect($body)->except('id')->all();
    $etag = $browser->put("/api/v1/tasks/{$body['id']}", ['discarded_at' => '2026-03-18T15:00:00Z'] + $fields, as_($user, ['If-Match' => $etag]))
        ->assertOk()->headers->get('ETag');

    expect($browser->get('/api/v1/tasks/day')->json('data.tasks'))->toBe([])
        ->and($browser->get('/api/v1/tasks/day')->json('data.discarded.0.id'))->toBe($body['id']);
    [, $other] = owner($this);
    expect($other->get('/api/v1/tasks/day')->json('data.discarded'))->toBe([]);

    $browser->put("/api/v1/tasks/{$body['id']}", $fields, as_($user, ['If-Match' => $etag]))->assertOk();
    expect($browser->get('/api/v1/tasks/day')->json('data.tasks.0.id'))->toBe($body['id'])
        ->and($browser->get('/api/v1/tasks/day')->json('data.discarded'))->toBe([]);
});

it('does not bring a routine deleted before the history was kept back as missed days', function () {
    [$user, $browser] = owner($this);
    $body = routineBody(['start_on' => '2026-03-14']);
    $browser->post('/api/v1/tasks', $body, as_($user))->assertCreated();
    $browser->put("/api/v1/tasks/{$body['id']}/done", ['date' => '2026-03-16', 'done' => true], as_($user))->assertNoContent();
    // Deleted the old way: only deleted_at, as the rows from before the column.
    app(TenantContext::class)->run($user->id, fn () => DB::table('tasks')
        ->where('id', $body['id'])->update(['deleted_at' => '2026-03-17 12:00:00+00']));

    $history = collect($browser->get('/api/v1/tasks/day')->json('data.history'))->keyBy('date')
        ->only(['2026-03-15', '2026-03-16', '2026-03-17'])->map(fn ($d) => [$d['done'], $d['total']])->values()->all();

    expect($history)->toBe([[0, 0], [1, 1], [0, 0]])
        ->and($browser->get('/api/v1/tasks/day?date=2026-03-15')->json('data.routines'))->toBe([])
        ->and($browser->get('/api/v1/tasks/calendar?from=2026-03-14&to=2026-03-20')->json('data.routines.0.days'))->toBe(['2026-03-16']);
});

it('keeps priority and steps of a task, and shows the goals it counts for only to its owner', function () {
    [$user, $browser] = owner($this);
    $body = taskBody(['priority' => 1, 'checklist' => [['title' => ' Comprar ', 'done' => false], ['title' => 'Pagar', 'done' => true]]]);
    $etag = $browser->post('/api/v1/tasks', $body, as_($user))->assertCreated()
        ->assertJsonPath('data.checklist', [['title' => 'Comprar', 'done' => false], ['title' => 'Pagar', 'done' => true]])->headers->get('ETag');
    // An app that does not know them keeps them.
    $browser->put("/api/v1/tasks/{$body['id']}", ['title' => 'Outro'] + collect($body)->except(['id', 'priority', 'checklist'])->all(), as_($user, ['If-Match' => $etag]))
        ->assertOk()->assertJsonPath('data.priority', 1)->assertJsonPath('data.checklist.1.done', true);
    foreach ([['priority' => 4], ['checklist' => [['title' => '', 'done' => false]]], ['checklist' => [['title' => 'x', 'done' => 'yes']]],
        ['checklist' => array_fill(0, 21, ['title' => 'x', 'done' => false])]] as $wrong) {
        $browser->post('/api/v1/tasks', taskBody($wrong), as_($user))->assertUnprocessable();
    }

    $browser->post('/api/v1/goals', goalBody(['name' => 'Mudar', 'task_ids' => [$body['id']]]), as_($user))->assertCreated();
    $task = collect($browser->get('/api/v1/tasks')->json('data'))->firstWhere('id', $body['id']);
    expect(array_column($task['goals'], 'name'))->toBe(['Mudar']);

    [, $stranger] = owner($this);
    expect($stranger->get('/api/v1/tasks')->json('data'))->toBe([]);
});
