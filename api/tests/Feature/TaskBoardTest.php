<?php

use Illuminate\Support\Facades\Cache;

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
