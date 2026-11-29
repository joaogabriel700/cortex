<?php

use App\Modules\Finance\Support\IdentityWriter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// Helpers come from the other finance tests: owner(), as_(), newAccount(), newTx(), txBody() and balancesOf().

beforeEach(function () {
    Cache::flush();
    $this->travelTo('2027-01-01 12:00:00');
});

function productBody(array $extra = []): array
{
    return $extra + [
        'id' => (string) Str::uuid7(), 'name' => 'CDB', 'institution' => null, 'type' => 'fixed_income', 'currency' => 'BRL',
        'opening_balance_cents' => 100000, 'opening_date' => '2026-01-01', 'goal_amount_cents' => 500000,
        'goal_target_date' => null, 'archived_at' => null,
    ];
}

function putByIdentity($browser, $user, string $path, string $name, array $body)
{
    return $browser->put("/api/v1/{$path}/".IdentityWriter::uuid5($name), $body, as_($user, ['If-None-Match' => '*']));
}

it('estimates with the annual rate and corrects it with the real balance', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 100000, 'opening_date' => '2026-01-01']);
    $body = productBody();
    $browser->post('/api/v1/investment-products', $body, as_($user))->assertCreated();
    $id = $body['id'];

    putByIdentity($browser, $user, 'investment-rates', "rate|{$id}|2026-01-01", ['product_id' => $id, 'effective_from' => '2026-01-01', 'annual_rate' => '0.10'])->assertCreated();
    // One full year at 10%.
    $browser->get("/api/v1/investment-products/{$id}")->assertOk()
        ->assertJsonPath('data.estimated_value_cents', 110000)->assertJsonPath('data.total_yield_cents', 10000);

    // A contribution leaves the account and is not a yield; the check then replaces the estimate.
    newTx($browser, $user, $account, ['kind' => 'investment_in', 'investment_product_id' => $id, 'amount_cents' => 20000, 'occurred_on' => '2027-01-01']);
    putByIdentity($browser, $user, 'investment-balance-checks', "check|{$id}|2027-01-01", ['product_id' => $id, 'checked_on' => '2027-01-01', 'balance_cents' => 128000, 'note' => null])->assertCreated();

    $data = $browser->get("/api/v1/investment-products/{$id}")->json('data');
    expect([$data['estimated_value_cents'], $data['contributed_cents'], $data['total_yield_cents'], $data['yields'][0]['yield_cents']])
        ->toBe([128000, 20000, 8000, 8000])
        ->and(balancesOf($browser, 'as_of=2027-01-01')[0][$account])->toBe(80000)
        ->and($browser->get('/api/v1/investment-products')->json('data.0.estimated_value_cents'))->toBe(128000);

    putByIdentity($browser, $user, 'investment-balance-checks', "check|{$id}|2025-12-31", ['product_id' => $id, 'checked_on' => '2025-12-31', 'balance_cents' => 1, 'note' => null])
        ->assertUnprocessable();
});

it('keeps investments private', function () {
    [$user, $browser] = owner($this);
    $body = productBody();
    $browser->post('/api/v1/investment-products', $body, as_($user))->assertCreated();
    $id = $body['id'];

    [$intruder, $other] = owner($this);
    $own = newAccount($other, $intruder);
    $other->get("/api/v1/investment-products/{$id}")->assertNotFound();
    expect($other->get('/api/v1/investment-products')->json('data'))->toBe([]);
    putByIdentity($other, $intruder, 'investment-rates', "rate|{$id}|2026-01-01", ['product_id' => $id, 'effective_from' => '2026-01-01', 'annual_rate' => '0.10'])->assertUnprocessable();
    $other->post('/api/v1/transactions', txBody($own, ['kind' => 'investment_in', 'investment_product_id' => $id]), as_($intruder))->assertUnprocessable();
});
