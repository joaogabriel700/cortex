<?php

use App\Modules\Finance\Planning\Compound;
use Illuminate\Support\Facades\Cache;

// owner(), as_(), newAccount(), newTx() and goalBody() come from the other tests.

beforeEach(fn () => Cache::flush());

it('compounds in whole cents, the same way every time', function () {
    [$user, $browser] = owner($this);
    // 12% a year is 0.948879% a month.
    expect(Compound::monthlyRate(1200))->toBe(9_488_793)->and(Compound::monthlyRate(0))->toBe(0);
    $body = ['initial_cents' => 100000, 'monthly_cents' => 10000, 'annual_rate_bp' => 1200, 'months' => 12, 'target_cents' => 300000];
    $data = $browser->post('/api/v1/simulations/compound', $body, as_($user))->assertOk()->json('data');
    // A year at 12% on the initial amount gives exactly 12% (rounded month by month).
    $plain = $browser->post('/api/v1/simulations/compound', ['monthly_cents' => 0, 'target_cents' => null] + $body, as_($user))->json('data');
    expect($plain['final_cents'])->toBeInt()->toBeGreaterThanOrEqual(111999)->toBeLessThanOrEqual(112001)
        ->and($data['contributed_cents'])->toBe(220000)
        ->and($data['final_cents'])->toBe($data['contributed_cents'] + $data['interest_cents'])
        ->and($data['months_to_target'])->toBeGreaterThan(12)
        ->and($browser->post('/api/v1/simulations/compound', $body, as_($user))->json('data'))->toBe($data)
        ->and(array_column($data['points'], 'month'))->toBe([12]);
    // Without interest it is a sum.
    expect($browser->post('/api/v1/simulations/compound', ['annual_rate_bp' => 0] + $body, as_($user))->json('data.final_cents'))->toBe(220000);

    foreach ([['months' => 0], ['annual_rate_bp' => 10001], ['initial_cents' => -1], ['monthly_cents' => 1.5]] as $wrong) {
        $browser->post('/api/v1/simulations/compound', $wrong + $body, as_($user))->assertUnprocessable();
    }
});

it('estimates when a goal is reached from what is saved and the real pace, only for its owner', function () {
    [$user, $browser] = owner($this);
    $this->travelTo('2026-06-15 12:00:00');
    $account = newAccount($browser, $user, ['opening_balance_cents' => 100000, 'opening_date' => '2026-01-01']);
    // 30,00 a month for the last three months.
    foreach (['2026-04-10', '2026-05-10', '2026-06-10'] as $day) {
        newTx($browser, $user, $account, ['kind' => 'income', 'amount_cents' => 3000, 'occurred_on' => $day]);
    }
    $goal = goalBody(['unit_price_cents' => 112000, 'quantity' => 1, 'account_id' => $account]);
    $browser->post('/api/v1/goals', $goal, as_($user))->assertCreated();

    $data = $browser->get("/api/v1/goals/{$goal['id']}/projection")->assertOk()->json('data');
    expect([$data['saved_cents'], $data['real_monthly_cents'], $data['monthly_cents'], $data['source'], $data['months_to_target'], $data['reach_month']])
        ->toBe([109000, 3000, 3000, 'account', 1, '2026-07-01']);
    expect($browser->get("/api/v1/goals/{$goal['id']}/projection?monthly_cents=1000")->json('data.months_to_target'))->toBe(3);

    $plain = goalBody(['unit_price_cents' => null, 'saved_cents' => 0]);
    $browser->post('/api/v1/goals', $plain, as_($user))->assertCreated();
    $browser->get("/api/v1/goals/{$plain['id']}/projection")->assertUnprocessable();
    $browser->get("/api/v1/goals/{$goal['id']}/projection?annual_rate_bp=99999")->assertUnprocessable();

    [$intruder, $other] = owner($this);
    $other->get("/api/v1/goals/{$goal['id']}/projection")->assertNotFound();
});

it('answers 422, never 500, when a simulation grows beyond what it can count', function () {
    [$user, $browser] = owner($this);
    $browser->post('/api/v1/simulations/compound', ['initial_cents' => 100_000_000_000_000, 'monthly_cents' => 100_000_000_000_000,
        'annual_rate_bp' => 10000, 'months' => 600, 'target_cents' => null], as_($user))
        ->assertUnprocessable()->assertJsonPath('code', 'simulation_too_large');
});
