<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// Helpers come from the other tests: owner(), as_(), goalBody(), taskBody(), routineBody(), courseBody(), conceptBody().

beforeEach(function () {
    Cache::flush();
    $this->travelTo('2026-03-10 15:00:00');
});

function applicationBody(array $extra = []): array
{
    return $extra + ['id' => (string) Str::uuid7(), 'company' => 'Empresa', 'role' => 'Dev', 'stage' => 'interview', 'link' => null,
        'applied_on' => '2026-03-01', 'interview_on' => '2026-03-12', 'interview_time' => '14:30', 'salary' => 'a combinar',
        'contacts' => null, 'resume_name' => 'CV 2026', 'resume_link' => null, 'notes' => null];
}

it('averages money, tasks, habits and courses in the progress of a goal', function () {
    [$user, $browser] = owner($this);
    $create = function (string $path, array $body) use ($browser, $user) {
        $browser->post("/api/v1/{$path}", $body, as_($user))->assertCreated();

        return $body['id'];
    };
    $done = $create('tasks', taskBody(['due_on' => '2026-03-10']));
    $open = $create('tasks', taskBody(['due_on' => '2026-03-10']));
    $habit = $create('tasks', routineBody(['start_on' => '2026-03-01']));
    $course = $create('courses', courseBody(['stage' => 'done']));
    // Money 25%, tasks 50%, habit 1 of the 4 days up to the deadline, course 100%.
    $create('goals', goalBody(['unit_price_cents' => 1000, 'quantity' => 1, 'saved_cents' => 250, 'target_date' => '2026-03-13',
        'task_ids' => [$done, $open, $habit], 'course_ids' => [$course]]));
    foreach ([$done, $habit] as $id) {
        $browser->put("/api/v1/tasks/{$id}/done", ['date' => '2026-03-10', 'done' => true], as_($user))->assertNoContent();
    }

    $progress = $browser->get('/api/v1/goals')->json('data.0.progress');
    expect(array_column($progress['parts'], 'percent', 'type'))->toBe(['money' => 25, 'tasks' => 50, 'habits' => 25, 'courses' => 100])
        ->and($progress['percent'])->toBe(50);
});

it('shows interviews today and turns an idea into a task or a goal once', function () {
    [$user, $browser] = owner($this);
    $browser->post('/api/v1/job-applications', applicationBody(), as_($user))->assertCreated();
    $browser->post('/api/v1/job-applications', applicationBody(['stage' => 'closed']), as_($user))->assertCreated();
    expect($browser->get('/api/v1/today')->json('data.blocks.interviews.data'))->toHaveCount(1)
        ->and($browser->get('/api/v1/tasks/day?date=2026-03-12')->json('data.interviews.0.company'))->toBe('Empresa');

    $idea = ['id' => (string) Str::uuid7(), 'content' => "Aprender Rust\ndetalhes"];
    $browser->post('/api/v1/ideas', $idea, as_($user))->assertCreated();
    $record = (string) Str::uuid7();
    $url = "/api/v1/ideas/{$idea['id']}/convert";
    $browser->post($url, ['target' => 'goal', 'record_id' => $record], as_($user))->assertOk()->assertJsonPath('data.converted_to', 'goal');
    $browser->post($url, ['target' => 'goal', 'record_id' => $record], as_($user))->assertOk();
    $browser->post($url, ['target' => 'task', 'record_id' => (string) Str::uuid7()], as_($user))->assertStatus(409);

    expect($browser->get('/api/v1/goals')->json('data'))->toHaveCount(1)
        ->and($browser->get('/api/v1/goals')->json('data.0'))->toMatchArray(['name' => 'Aprender Rust', 'target_cents' => null]);
});

it('keeps career, ideas and goal links private', function () {
    [$user, $browser] = owner($this);
    $application = applicationBody();
    $idea = ['id' => (string) Str::uuid7(), 'content' => 'x'];
    $task = taskBody();
    $etag = $browser->post('/api/v1/job-applications', $application, as_($user))->assertCreated()->headers->get('ETag');
    $browser->post('/api/v1/ideas', $idea, as_($user))->assertCreated();
    $browser->post('/api/v1/tasks', $task, as_($user))->assertCreated();

    [$intruder, $other] = owner($this);
    foreach (['job-applications', 'achievements', 'ideas'] as $path) {
        expect($other->get("/api/v1/{$path}")->json('data'))->toBe([]);
    }
    $other->delete("/api/v1/job-applications/{$application['id']}", as_($intruder, ['If-Match' => $etag]))->assertNotFound();
    $other->post("/api/v1/ideas/{$idea['id']}/convert", ['target' => 'task', 'record_id' => (string) Str::uuid7()], as_($intruder))->assertNotFound();
    $other->post('/api/v1/goals', goalBody(['task_ids' => [$task['id']]]), as_($intruder))->assertUnprocessable();
});

it('accepts a concept at the limits of its texts', function () {
    [$user, $browser] = owner($this);
    $cards = array_fill(0, 30, ['question' => str_repeat('é', 500), 'answer' => str_repeat('é', 2000)]);

    $browser->post('/api/v1/concepts', conceptBody(['note' => str_repeat('é', 20000), 'cards' => $cards]), as_($user))->assertCreated();
});

it('turns an idea into a concept to study, once and only for its owner', function () {
    [$user, $browser] = owner($this);
    $idea = ['id' => (string) Str::uuid7(), 'content' => "Ownership em Rust\nver o livro"];
    $browser->post('/api/v1/ideas', $idea, as_($user))->assertCreated();
    $url = "/api/v1/ideas/{$idea['id']}/convert";
    $record = (string) Str::uuid7();

    [$intruder, $other] = owner($this);
    $other->post($url, ['target' => 'concept', 'record_id' => $record], as_($intruder))->assertNotFound();
    $browser->post($url, ['target' => 'concept', 'record_id' => $record], as_($user))->assertOk()->assertJsonPath('data.converted_to', 'concept');
    $browser->post($url, ['target' => 'concept', 'record_id' => $record], as_($user))->assertOk();

    $concepts = $browser->get('/api/v1/concepts')->assertOk()->json('data');
    expect($concepts)->toHaveCount(1)
        ->and($concepts[0])->toMatchArray(['id' => $record, 'title' => 'Ownership em Rust', 'note' => "Ownership em Rust\nver o livro", 'level' => 'want'])
        ->and($other->get('/api/v1/concepts')->json('data'))->toBe([]);
});

it('keeps more than one interview per process and shows each one on its day, only to its owner', function () {
    [$user, $browser] = owner($this);
    $body = applicationBody(['more_interviews' => [['on' => '2026-03-20', 'time' => null], ['on' => '2026-03-14', 'time' => '10:00'], ['on' => '2026-03-14', 'time' => '10:00']]]);
    $etag = $browser->post('/api/v1/job-applications', $body, as_($user))->assertCreated()
        ->assertJsonPath('data.more_interviews', [['on' => '2026-03-14', 'time' => '10:00'], ['on' => '2026-03-20', 'time' => null]])->headers->get('ETag');
    // An app saved before them keeps them.
    $browser->put("/api/v1/job-applications/{$body['id']}", collect($body)->except(['id', 'more_interviews'])->all(), as_($user, ['If-Match' => $etag]))
        ->assertOk()->assertJsonPath('data.more_interviews.1.on', '2026-03-20');

    $week = $browser->get('/api/v1/tasks/calendar?from=2026-03-09&to=2026-03-22')->assertOk()->json('data.interviews');
    expect(array_column($week, 'interview_on'))->toBe(['2026-03-12', '2026-03-14', '2026-03-20'])
        ->and(array_column($week, 'interview_time'))->toBe(['14:30', '10:00', null]);
    foreach ([[['on' => 'x', 'time' => null]], [['on' => '2026-03-01', 'time' => '25:00']], [['on' => '2026-03-01']]] as $wrong) {
        $browser->post('/api/v1/job-applications', applicationBody(['more_interviews' => $wrong]), as_($user))->assertUnprocessable();
    }
    $browser->post('/api/v1/job-applications', applicationBody(['interview_on' => null, 'interview_time' => null, 'more_interviews' => [['on' => '2026-03-01', 'time' => null]]]), as_($user))->assertUnprocessable();

    [, $stranger] = owner($this);
    expect($stranger->get('/api/v1/tasks/calendar?from=2026-03-09&to=2026-03-22')->json('data.interviews'))->toBe([]);
});
