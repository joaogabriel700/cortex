<?php

use Illuminate\Support\Facades\Cache;
use Tests\Support\Browser;

// owner() and as_() come from AccountsCategoriesTest; row() and recurrence() from the database tests.

beforeEach(fn () => Cache::flush());

function pendingThings(string $userId): void
{
    asUser($userId, function () use ($userId) {
        $today = now('America/Sao_Paulo')->toDateString();
        row('tasks', $userId, ['title' => 'Pagar boleto', 'kind' => 'once', 'due_on' => $today]);
        row('tasks', $userId, ['title' => 'Ler', 'kind' => 'routine', 'frequency' => 'daily', 'start_on' => $today]);
        row('concepts', $userId, ['title' => 'Revisar RLS', 'review_on' => $today]);
        row('job_applications', $userId, ['company' => 'Empresa X', 'interview_on' => $today]);
    });
}

it('lists what is pending and follows the preferences of each user', function () {
    [$user, $browser] = owner($this);
    [$other, $theirs] = owner($this);
    pendingThings($user->id);

    $list = fn ($who) => $who->get('/api/v1/notifications')->assertOk()->json('data');
    $mine = $list($browser);

    expect(collect($mine['items'])->pluck('type')->all())->toBe(['tasks', 'habits', 'reviews', 'interviews'])
        ->and($mine['preferences'])->toBe(['bills' => true, 'tasks' => true, 'habits' => true, 'reviews' => true, 'interviews' => true])
        ->and($list($theirs)['items'])->toBe([]);

    $choice = ['bills' => true, 'tasks' => false, 'habits' => true, 'reviews' => false, 'interviews' => true];
    $browser->send('PATCH', '/api/v1/notification-preferences', $choice, $browser->csrf() + as_($user))->assertOk()->assertJsonPath('data', $choice);
    $browser->send('PATCH', '/api/v1/notification-preferences', ['habits' => false] + $choice, $browser->csrf() + as_($user))->assertOk();

    expect(collect($list($browser)['items'])->pluck('type')->all())->toBe(['interviews'])
        ->and($list($theirs)['preferences']['tasks'])->toBeTrue();
});

it('refuses anonymous, cross account and malformed requests', function () {
    [$user, $browser] = owner($this);
    [$other] = owner($this);
    $all = ['bills' => false, 'tasks' => false, 'habits' => false, 'reviews' => false, 'interviews' => false];

    (new Browser($this))->get('/api/v1/notifications')->assertUnauthorized();
    $browser->send('PATCH', '/api/v1/notification-preferences', $all, $browser->csrf() + as_($other))->assertStatus(409);
    $browser->send('PATCH', '/api/v1/notification-preferences', $all + ['user_id' => $other->id], $browser->csrf() + as_($user))->assertUnprocessable();
    $browser->send('PATCH', '/api/v1/notification-preferences', ['bills' => 'no'] + $all, $browser->csrf() + as_($user))->assertUnprocessable();
});
