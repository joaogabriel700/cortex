<?php

use App\Modules\Finance\Recurrences\ExtendHorizon;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Modules\Finance\Recurrences\Schedule;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// owner() and as_() come from AccountsCategoriesTest; newAccount() and balancesOf() from TransactionsBalancesTest.

beforeEach(function () {
    Cache::flush();
    $this->travelTo('2026-03-15 12:00:00');
});

function recurrenceBody(string $account, array $extra = []): array
{
    return $extra + [
        'id' => (string) Str::uuid7(), 'kind' => 'expense', 'description' => 'Aluguel', 'amount_cents' => 150000,
        'frequency' => 'monthly', 'interval_count' => 1, 'day_of_month' => 10, 'start_date' => '2026-01-10',
        'end_date' => null, 'account_id' => $account, 'counter_account_id' => null, 'category_id' => null,
        'card_id' => null, 'investment_product_id' => null,
    ];
}

function occurrencesOf($browser, string $from = '2026-01-01', string $to = '2026-12-31'): array
{
    return $browser->get("/api/v1/recurrence-occurrences?from={$from}&to={$to}")->assertOk()->json('data');
}

it('follows the date rules, keeping day 31 across short months', function () {
    expect(Schedule::dates('monthly', 1, 31, '2026-01-31', null, '2026-01-01', '2026-04-30'))
        ->toBe(['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30'])
        ->and(Schedule::dates('weekly', 2, null, '2026-03-02', '2026-03-30', '2026-03-10', '2026-12-31'))
        ->toBe(['2026-03-16', '2026-03-30'])
        ->and(Schedule::dates('yearly', 1, 29, '2028-02-29', null, '2028-01-01', '2029-12-31'))
        ->toBe(['2028-02-29', '2029-02-28'])
        // The vector of sync.md §6.
        ->and(OccurrenceGenerator::id('019a1b00-0000-7000-8000-000000000040', '2026-11-28'))
        ->toBe('64f7d566-0db9-5cd6-9498-dde5fa78230b');
});

it('creates from this month on, confirms a payment once and lets it be undone', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 500000, 'opening_date' => '2026-01-01']);
    $body = recurrenceBody($account);

    $browser->post('/api/v1/recurrences', $body, as_($user))->assertCreated();
    $browser->post('/api/v1/recurrences', $body, as_($user))->assertOk();

    $list = occurrencesOf($browser);
    expect(array_column($list, 'due_on'))->toHaveCount(10)
        ->and($list[0])->toMatchArray(['due_on' => '2026-03-10', 'amount_cents' => 150000, 'status' => 'pending', 'record' => null]);

    $record = (string) Str::uuid7();
    $url = "/api/v1/recurrence-occurrences/{$list[0]['id']}/confirm";
    $browser->post($url, ['record_id' => $record, 'amount_cents' => 149000], as_($user))->assertCreated()
        ->assertJsonPath('data.occurrence.status', 'confirmed')
        ->assertJsonPath('data.occurrence.record.paid_on', '2026-03-15')
        ->assertJsonPath('data.occurrence.record.amount_cents', 149000)
        // The expected amount stays; the paid one is on the transaction.
        ->assertJsonPath('data.occurrence.amount_cents', 150000);
    $browser->post($url, ['record_id' => $record, 'amount_cents' => 149000], as_($user))->assertOk();
    $browser->post($url, ['record_id' => (string) Str::uuid7()], as_($user))
        ->assertStatus(409)->assertJsonPath('code', 'occurrence_already_confirmed');

    expect(balancesOf($browser)[0][$account])->toBe(351000);

    // The statement can edit it, keeping the link, and undo it by deleting.
    $stored = $browser->get("/api/v1/transactions/{$record}")->assertOk();
    $fields = collect($stored->json('data'))->except(['id', 'created_at', 'updated_at', 'deleted_at', 'sync_version', 'last_device_id'])->all();
    $edited = $browser->put("/api/v1/transactions/{$record}", ['notes' => 'pix'] + $fields, as_($user, ['If-Match' => $stored->headers->get('ETag')]))->assertOk();
    $browser->delete("/api/v1/transactions/{$record}", as_($user, ['If-Match' => $edited->headers->get('ETag')]))->assertNoContent();

    expect(occurrencesOf($browser)[0]['status'])->toBe('pending');

    // A manual transaction cannot claim an occurrence.
    $browser->post('/api/v1/transactions', txBody($account, ['recurrence_occurrence_id' => $list[0]['id']]), as_($user))
        ->assertUnprocessable();
});

it('changes only pending occurrences from today on', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_date' => '2026-01-01']);
    $body = recurrenceBody($account, ['day_of_month' => 20, 'start_date' => '2026-03-01']);
    $etag = $browser->post('/api/v1/recurrences', $body, as_($user))->assertCreated()->headers->get('ETag');

    $april = occurrencesOf($browser, '2026-04-01', '2026-04-30')[0];
    $browser->post("/api/v1/recurrence-occurrences/{$april['id']}/confirm", ['record_id' => (string) Str::uuid7()], as_($user))->assertCreated();

    $changed = collect($body)->except('id')->all();
    $etag = $browser->put("/api/v1/recurrences/{$body['id']}", ['amount_cents' => 200000, 'end_date' => '2026-05-31'] + $changed, as_($user, ['If-Match' => $etag]))
        ->assertOk()->headers->get('ETag');

    expect(collect(occurrencesOf($browser))->map(fn ($o) => [$o['due_on'], $o['amount_cents'], $o['status']])->all())->toBe([
        ['2026-03-20', 200000, 'pending'], ['2026-04-20', 150000, 'confirmed'], ['2026-05-20', 200000, 'pending'],
    ]);

    // Opening the end again brings the removed dates back.
    $browser->put("/api/v1/recurrences/{$body['id']}", $changed, as_($user, ['If-Match' => $etag]))->assertOk();
    expect(occurrencesOf($browser))->toHaveCount(10);

    $browser->put("/api/v1/recurrences/{$body['id']}", ['kind' => 'income'] + $changed, as_($user, ['If-Match' => '"0"']))->assertStatus(412);
});

it('keeps recurrences and occurrences private to their owner', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user);
    $body = recurrenceBody($account);
    $etag = $browser->post('/api/v1/recurrences', $body, as_($user))->assertCreated()->headers->get('ETag');
    $occurrence = occurrencesOf($browser)[0];

    [$intruder, $other] = owner($this);
    $own = newAccount($other, $intruder);

    $other->get("/api/v1/recurrences/{$body['id']}")->assertNotFound();
    expect($other->get('/api/v1/recurrences')->json('data'))->toBe([])
        ->and(occurrencesOf($other))->toBe([]);
    $other->put("/api/v1/recurrences/{$body['id']}", collect($body)->except('id')->all(), as_($intruder, ['If-Match' => $etag]))->assertNotFound();
    $other->post("/api/v1/recurrence-occurrences/{$occurrence['id']}/confirm", ['record_id' => (string) Str::uuid7(), 'account_id' => $own], as_($intruder))
        ->assertNotFound();
    // Another user's account is not a valid reference.
    $other->post('/api/v1/recurrences', recurrenceBody($account), as_($intruder))
        ->assertUnprocessable()->assertJsonPath('code', 'invalid_reference');
});

it('refuses invalid values', function (array $change) {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user);

    $browser->post('/api/v1/recurrences', recurrenceBody($account, $change), as_($user))->assertUnprocessable();
})->with([
    'zero amount' => [['amount_cents' => 0]],
    'decimal amount' => [['amount_cents' => 10.5]],
    'monthly without a day' => [['day_of_month' => null]],
    'weekly with a day' => [['frequency' => 'weekly']],
    'end before start' => [['end_date' => '2026-01-01']],
    'card and account together' => [['card_id' => '019a1b00-0000-7000-8000-000000000020']],
]);

it('extends the horizon as time passes, without repeating dates', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user);
    $browser->post('/api/v1/recurrences', recurrenceBody($account), as_($user))->assertCreated();

    $this->travelTo('2026-06-15 12:00:00');
    app(ExtendHorizon::class)->forUser($user->id);
    app(ExtendHorizon::class)->forUser($user->id);
    $browser->signIn($user->email, UserFactory::PASSWORD)->assertOk();

    $dates = array_column(occurrencesOf($browser, '2027-01-01', '2027-12-31'), 'due_on');
    expect($dates)->toHaveCount(6)->and(end($dates))->toBe('2027-06-10');
});
