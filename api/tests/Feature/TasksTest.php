<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// owner() and as_() come from AccountsCategoriesTest.

beforeEach(function () {
    Cache::flush();
    // A Wednesday.
    $this->travelTo('2026-03-18 15:00:00');
});

function taskBody(array $extra = []): array
{
    return $extra + [
        'id' => (string) Str::uuid7(), 'title' => 'Tarefa', 'area' => null, 'kind' => 'once', 'due_on' => '2026-03-18',
        'completed_on' => null, 'discarded_at' => null, 'frequency' => null, 'weekdays' => null, 'times_per_week' => null,
        'start_on' => null, 'ended_on' => null,
    ];
}

function routineBody(array $extra = []): array
{
    return taskBody($extra + ['kind' => 'routine', 'due_on' => null, 'frequency' => 'daily', 'start_on' => '2026-03-01']);
}

it('moves a pending task to today, completes and undoes it, and keeps the streak of a routine', function () {
    [$user, $browser] = owner($this);
    $late = taskBody(['title' => 'Atrasada', 'due_on' => '2026-03-16']);
    $routine = routineBody(['frequency' => 'weekdays']);
    $monday = routineBody(['title' => 'Segunda', 'frequency' => 'days', 'weekdays' => 1]);
    foreach ([$late, $routine, $monday] as $body) {
        $browser->post('/api/v1/tasks', $body, as_($user))->assertCreated();
    }
    $mark = fn (string $id, string $date, bool $done = true) => $browser->put("/api/v1/tasks/{$id}/done", ['date' => $date, 'done' => $done], as_($user));

    // Friday, Monday and Tuesday done: the weekend does not break the streak, today is still open.
    foreach (['2026-03-13', '2026-03-16', '2026-03-17'] as $date) {
        $mark($routine['id'], $date)->assertNoContent();
    }
    $day = $browser->get('/api/v1/tasks/day')->assertOk()->json('data');
    expect($day['tasks'][0])->toMatchArray(['title' => 'Atrasada', 'late' => true, 'done' => false])
        ->and($day['routines'])->toHaveCount(1)
        ->and($day['routines'][0]['streak'])->toBe(3);

    $mark($routine['id'], '2026-03-18')->assertNoContent();
    $mark($routine['id'], '2026-03-18')->assertNoContent();
    $mark($late['id'], '2026-03-18')->assertNoContent();
    $day = $browser->get('/api/v1/tasks/day')->json('data');
    expect([$day['tasks'][0]['done'], $day['routines'][0]['streak'], collect($day['history'])->last()])
        ->toBe([true, 4, ['date' => '2026-03-18', 'done' => 1, 'total' => 1]]);

    $mark($routine['id'], '2026-03-18', false)->assertNoContent();
    $mark($late['id'], '2026-03-18', false)->assertNoContent();
    $panel = $browser->get('/api/v1/today')->assertOk()->json('data.blocks.tasks_and_habits.data');
    expect([$panel['tasks'][0]['late'], $panel['routines'][0]['done'], $panel['routines'][0]['streak']])->toBe([true, false, 3]);

    // A routine is not marked on a day it does not apply to, nor in the future.
    $mark($monday['id'], '2026-03-18')->assertUnprocessable();
    $mark($routine['id'], '2026-03-19')->assertUnprocessable();
});

it('keeps tasks private and refuses mixed fields', function () {
    [$user, $browser] = owner($this);
    $body = routineBody();
    $etag = $browser->post('/api/v1/tasks', $body, as_($user))->assertCreated()->headers->get('ETag');
    $browser->post('/api/v1/tasks', taskBody(['frequency' => 'daily']), as_($user))->assertUnprocessable();
    $browser->post('/api/v1/tasks', routineBody(['frequency' => 'days']), as_($user))->assertUnprocessable();

    [$intruder, $other] = owner($this);
    expect($other->get('/api/v1/tasks/routines')->json('data'))->toBe([])
        ->and($other->get('/api/v1/tasks/day')->json('data.routines'))->toBe([]);
    $other->put("/api/v1/tasks/{$body['id']}/done", ['date' => '2026-03-18', 'done' => true], as_($intruder))->assertNotFound();
    $other->delete("/api/v1/tasks/{$body['id']}", as_($intruder, ['If-Match' => $etag]))->assertNotFound();
    $browser->delete("/api/v1/tasks/{$body['id']}", as_($user, ['If-Match' => $etag]))->assertNoContent();
});
