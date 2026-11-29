<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// Helpers come from the other finance tests: owner(), as_() and newAccount().

beforeEach(fn () => Cache::flush());

function goalBody(array $extra = []): array
{
    return $extra + [
        'id' => (string) Str::uuid7(), 'name' => 'Notebook', 'unit_price_cents' => 5000, 'quantity' => 2, 'saved_cents' => 700,
        'currency' => 'BRL', 'priority' => 1, 'link' => 'https://example.com/item', 'target_date' => null,
        'purchased_at' => null, 'account_id' => null, 'investment_product_id' => null, 'task_ids' => [], 'course_ids' => [],
    ];
}

it('takes what is saved from the linked account and never counts it twice', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 4000, 'opening_date' => '2026-01-01']);

    $browser->post('/api/v1/goals', goalBody(), as_($user))->assertCreated();
    $browser->post('/api/v1/goals', goalBody(['account_id' => $account, 'priority' => 2]), as_($user))->assertCreated();
    $browser->post('/api/v1/goals', goalBody(['account_id' => $account]), as_($user))->assertStatus(409)->assertJsonPath('code', 'goal_source_taken');

    expect(collect($browser->get('/api/v1/goals')->json('data'))->map(fn ($g) => [$g['target_cents'], $g['current_cents']])->all())
        ->toBe([[10000, 700], [10000, 4000]]);
});

it('keeps goals private and accepts only web links', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user);
    $body = goalBody();
    $etag = $browser->post('/api/v1/goals', $body, as_($user))->assertCreated()->headers->get('ETag');
    $browser->post('/api/v1/goals', goalBody(['link' => 'javascript:alert(1)']), as_($user))->assertUnprocessable();

    [$intruder, $other] = owner($this);
    expect($other->get('/api/v1/goals')->json('data'))->toBe([]);
    $other->delete("/api/v1/goals/{$body['id']}", as_($intruder, ['If-Match' => $etag]))->assertNotFound();
    $other->post('/api/v1/goals', goalBody(['account_id' => $account]), as_($intruder))->assertUnprocessable();
    $browser->delete("/api/v1/goals/{$body['id']}", as_($user, ['If-Match' => $etag]))->assertNoContent();
});
