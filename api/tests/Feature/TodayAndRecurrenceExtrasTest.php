<?php

use App\Modules\Finance\Recurrences\ExtendHorizon;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// Helpers come from the other finance tests.

beforeEach(function () {
    Cache::flush();
    $this->travelTo('2026-03-15 12:00:00');
});

it('lists the late and upcoming bills and the month, only of the owner', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_date' => '2026-01-01']);
    $other = newAccount($browser, $user);
    // Late (day 10), upcoming (day 20), beyond 10 days (day 30), income and transfer.
    foreach ([[10, 1000], [20, 2000], [30, 4000]] as [$day, $cents]) {
        $browser->post('/api/v1/recurrences', recurrenceBody($account, ['day_of_month' => $day, 'amount_cents' => $cents, 'start_date' => '2026-03-01']), as_($user))->assertCreated();
    }
    $browser->post('/api/v1/recurrences', recurrenceBody($account, ['kind' => 'income', 'day_of_month' => 20, 'start_date' => '2026-03-01', 'amount_cents' => 9000]), as_($user))->assertCreated();
    $browser->post('/api/v1/recurrences', recurrenceBody($account, ['kind' => 'transfer', 'counter_account_id' => $other, 'day_of_month' => 18, 'start_date' => '2026-03-01', 'amount_cents' => 500]), as_($user))->assertCreated();
    // Due on March 28: 13 days ahead, outside the window until the date moves.
    $card = newCard($browser, $user);
    $browser->post('/api/v1/card-purchases', purchaseBody($card, ['total_cents' => 700, 'installment_count' => 1]), as_($user))->assertCreated();

    $data = $browser->get('/api/v1/today')->assertOk()->json('data');
    $bills = $data['blocks']['upcoming_bills']['data'];
    expect(array_column($bills['items'], 'amount_cents'))->toBe([1000, 500, 2000])
        ->and($bills['items'][0]['days_until_due'])->toBe(-5)
        ->and($bills['totals'])->toBe([['currency' => 'BRL', 'cents' => 3000]])
        ->and($data['blocks']['month_summary']['data']['expense_planned_cents'])->toBe(7700)
        ->and($data['blocks']['month_summary']['data']['income_planned_cents'])->toBe(9000)
        ->and($data['blocks']['quick_capture'])->toBe(['status' => 'coming_soon'])
        ->and($data['blocks']['focus_goal'])->toBe(['status' => 'ready', 'data' => null]);

    $this->travelTo('2026-03-20 12:00:00');
    $browser->signIn($user->email, UserFactory::PASSWORD)->assertOk();
    $invoice = collect($browser->get('/api/v1/today')->json('data.blocks.upcoming_bills.data.items'))->firstWhere('source', 'card_invoice');
    expect([$invoice['amount_cents'], $invoice['due_on'], $invoice['card_id']])->toBe([700, '2026-03-28', $card]);

    [, $stranger] = owner($this);
    expect($stranger->get('/api/v1/today')->json('data.blocks.upcoming_bills.data.items'))->toBe([]);
});

it('skips and resumes a due date, and deletes only a recurrence registered by mistake', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_date' => '2026-01-01']);
    $body = recurrenceBody($account, ['start_date' => '2026-03-01']);
    $etag = $browser->post('/api/v1/recurrences', $body, as_($user))->assertCreated()->headers->get('ETag');
    $first = occurrencesOf($browser)[0];
    $url = "/api/v1/recurrence-occurrences/{$first['id']}";
    $fields = ['due_on' => $first['due_on'], 'amount_cents' => $first['amount_cents']];

    [$intruder, $other] = owner($this);
    $other->put($url, $fields + ['skipped_at' => '2026-03-15T12:00:00Z'], as_($intruder, ['If-Match' => '"'.$first['sync_version'].'"']))->assertNotFound();
    $other->delete("/api/v1/recurrences/{$body['id']}", as_($intruder, ['If-Match' => $etag]))->assertNotFound();

    $skipped = $browser->put($url, $fields + ['skipped_at' => '2026-03-15T12:00:00Z'], as_($user, ['If-Match' => '"'.$first['sync_version'].'"']))
        ->assertOk()->assertJsonPath('data.status', 'skipped');
    $browser->post("{$url}/confirm", ['record_id' => (string) Str::uuid7()], as_($user))->assertStatus(409)->assertJsonPath('code', 'occurrence_skipped');
    $browser->delete("/api/v1/recurrences/{$body['id']}", as_($user, ['If-Match' => $etag]))->assertStatus(409)->assertJsonPath('code', 'has_live_children');

    $browser->put($url, $fields + ['skipped_at' => null], as_($user, ['If-Match' => $skipped->headers->get('ETag')]))->assertOk()->assertJsonPath('data.status', 'pending');
    $browser->delete("/api/v1/recurrences/{$body['id']}", as_($user, ['If-Match' => $etag]))->assertNoContent();

    expect(occurrencesOf($browser))->toBe([]);
});

it('keeps extending the other users when one fails', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user);
    $browser->post('/api/v1/recurrences', recurrenceBody($account), as_($user))->assertCreated();
    $this->travelTo('2026-06-15 12:00:00');

    // The first id has no user: it fails on the foreign key.
    expect(fn () => app(ExtendHorizon::class)->forUsers([(string) Str::uuid7(), $user->id]))->toThrow(RuntimeException::class, '1 user');

    $browser->signIn($user->email, UserFactory::PASSWORD)->assertOk();
    expect(occurrencesOf($browser, '2027-06-01', '2027-06-30'))->toHaveCount(1);
});

it('shows the open goal in focus with its progress, never from another person', function () {
    [$user, $browser] = owner($this);
    $browser->post('/api/v1/goals', goalBody(['name' => 'Bought', 'priority' => 1, 'purchased_at' => '2026-01-10T12:00:00Z']), as_($user))->assertCreated();
    $browser->post('/api/v1/goals', goalBody(['name' => 'Later', 'priority' => 3]), as_($user))->assertCreated();
    $browser->post('/api/v1/goals', goalBody(['name' => 'Trip', 'priority' => 2, 'unit_price_cents' => 10000, 'quantity' => 1, 'saved_cents' => 2500]), as_($user))->assertCreated();

    $focus = $browser->get('/api/v1/today')->assertOk()->json('data.blocks.focus_goal');
    expect($focus['status'])->toBe('ready')
        ->and([$focus['data']['name'], $focus['data']['current_cents'], $focus['data']['target_cents'], $focus['data']['progress']['percent']])->toBe(['Trip', 2500, 10000, 25])
        ->and(array_column($browser->get('/api/v1/goals')->json('data'), 'name'))->toBe(['Trip', 'Later', 'Bought']);

    [, $stranger] = owner($this);
    expect($stranger->get('/api/v1/today')->json('data.blocks.focus_goal.data'))->toBeNull();
});

it('reschedules one date of a recurrence without moving the next ones', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_date' => '2026-01-01']);
    $browser->post('/api/v1/recurrences', recurrenceBody($account, ['start_date' => '2026-03-01']), as_($user))->assertCreated();
    [$first, $second] = occurrencesOf($browser);
    $url = "/api/v1/recurrence-occurrences/{$first['id']}";
    $moved = date('Y-m-d', strtotime($first['due_on'].' +3 days'));

    $browser->put($url, ['due_on' => $moved, 'amount_cents' => $first['amount_cents'], 'skipped_at' => null], as_($user, ['If-Match' => '"'.$first['sync_version'].'"']))
        ->assertOk()->assertJsonPath('data.due_on', $moved);
    $after = collect(occurrencesOf($browser));
    expect($after->firstWhere('id', $first['id'])['due_on'])->toBe($moved)
        ->and($after->firstWhere('id', $second['id'])['due_on'])->toBe($second['due_on'])
        ->and($after->where('id', '!=', $first['id'])->pluck('due_on')->contains($first['due_on']))->toBeFalse();
});
