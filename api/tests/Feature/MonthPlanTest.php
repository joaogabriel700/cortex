<?php

use App\Modules\Finance\Planning\MonthlyPlanWriter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// owner() and as_() come from AccountsCategoriesTest; newAccount() and txBody() from TransactionsBalancesTest.

beforeEach(function () {
    Cache::flush();
    $this->travelTo('2026-03-15 12:00:00');
});

function planOf($browser, $user, string $month, array $extra = []): string
{
    $id = MonthlyPlanWriter::id($user->id, "{$month}-01", 'BRL');
    $browser->put("/api/v1/monthly-plans/{$month}", $extra + ['id' => $id, 'opening_available_cents' => null, 'note' => null],
        as_($user, ['If-None-Match' => '*']))->assertCreated();

    return $id;
}

function plannedBody(string $plan, string $kind, int $cents, array $extra = []): array
{
    return $extra + ['id' => (string) Str::uuid7(), 'plan_id' => $plan, 'kind' => $kind, 'description' => 'Item', 'amount_cents' => $cents,
        'category_id' => null, 'investment_product_id' => null, 'sort_order' => 0];
}

it('keeps planned contributions apart from expenses and takes them from the leftover', function () {
    [$user, $browser] = owner($this);
    newAccount($browser, $user, ['opening_balance_cents' => 100000, 'opening_date' => '2026-01-01']);
    $get = fn (string $month) => $browser->get("/api/v1/monthly-plans/{$month}")->assertOk()->json('data');

    // Reading never creates the plan.
    expect($get('2026-03')['plan'])->toBeNull()->and($get('2026-03')['summary']['planned_leftover_cents'])->toBe(100000);

    $plan = planOf($browser, $user, '2026-03');
    $product = asUser($user->id, fn () => product($user->id));
    $add = fn (array $item) => $browser->post('/api/v1/monthly-plan-items', $item, as_($user));
    $add(plannedBody($plan, 'income', 500000))->assertCreated();
    $add(plannedBody($plan, 'expense', 120000))->assertCreated();
    $add(plannedBody($plan, 'investment_in', 40000))->assertCreated();
    // Detailing the general contribution by product does not count twice.
    $detail = plannedBody($plan, 'investment_in', 30000, ['investment_product_id' => $product]);
    $etag = $add($detail)->assertCreated()->headers->get('ETag');

    $data = $get('2026-03');
    expect($data['items'])->toHaveCount(4)
        ->and($data['summary']['expense_planned_cents'])->toBe(120000)
        ->and($data['summary']['investment_planned_cents'])->toBe(40000)
        ->and($data['summary']['investment_actual_cents'])->toBe(0)
        ->and($data['summary']['planned_leftover_cents'])->toBe(100000 + 500000 - 120000 - 40000);
    $browser->get('/api/v1/finance/months/2026-03')->assertJsonPath('data.totals.expense_planned_cents', 120000);

    // The next month starts with what is left of this one.
    expect($get('2026-04')['summary'])->toMatchArray(['opening_source' => 'previous_month', 'planned_leftover_cents' => 440000]);

    // Above the envelope, the detail raises the total; removing it takes it back.
    $changed = array_diff_key(['amount_cents' => 90000] + $detail, ['id' => 0]);
    $etag = $browser->put("/api/v1/monthly-plan-items/{$detail['id']}", $changed, as_($user, ['If-Match' => $etag]))->assertOk()->headers->get('ETag');
    expect($get('2026-03')['summary']['investment_planned_cents'])->toBe(90000);
    $browser->delete("/api/v1/monthly-plan-items/{$detail['id']}", as_($user, ['If-Match' => $etag]))->assertNoContent();
    expect($get('2026-03')['summary']['investment_planned_cents'])->toBe(40000);

    // An informed opening balance wins over the accounts.
    $stored = $get('2026-03')['plan'];
    $browser->put('/api/v1/monthly-plans/2026-03', ['id' => $plan, 'opening_available_cents' => -5000, 'note' => null],
        as_($user, ['If-Match' => "\"{$stored['sync_version']}\""]))->assertOk();
    expect($get('2026-03')['summary'])->toMatchArray(['opening_source' => 'informed', 'planned_leftover_cents' => 335000]);
});

it('counts an unpaid earlier invoice in the leftover and keeps plans private', function () {
    [$user, $browser] = owner($this);
    [$other, $theirs] = owner($this);
    $card = newCard($browser, $user);
    $browser->post('/api/v1/card-purchases', purchaseBody($card, ['purchased_on' => '2026-01-10', 'total_cents' => 7000, 'installment_count' => 1]), as_($user))->assertCreated();
    $plan = planOf($browser, $user, '2026-03');
    $item = plannedBody($plan, 'expense', 100);
    $etag = $browser->post('/api/v1/monthly-plan-items', $item, as_($user))->assertCreated()->headers->get('ETag');

    expect($browser->get('/api/v1/monthly-plans/2026-03')->json('data.summary'))
        ->toMatchArray(['card_carried_cents' => 7000, 'card_overdue_open_cents' => 7000, 'planned_leftover_cents' => -7100]);

    $seen = $theirs->get('/api/v1/monthly-plans/2026-03')->assertOk()->json('data');
    expect($seen['plan'])->toBeNull()->and($seen['items'])->toBe([])->and($seen['summary']['planned_leftover_cents'])->toBe(0);
    $theirs->post('/api/v1/monthly-plan-items', plannedBody($plan, 'expense', 5), as_($other))->assertUnprocessable()->assertJsonPath('code', 'invalid_reference');
    $theirs->delete("/api/v1/monthly-plan-items/{$item['id']}", as_($other, ['If-Match' => $etag]))->assertNotFound();
    $theirs->put('/api/v1/monthly-plans/2026-03', ['id' => $plan, 'opening_available_cents' => 1, 'note' => null], as_($other, ['If-None-Match' => '*']))->assertUnprocessable();

    $foreignProduct = asUser($other->id, fn () => product($other->id));
    $browser->post('/api/v1/monthly-plan-items', plannedBody($plan, 'investment_in', 5, ['investment_product_id' => $foreignProduct]), as_($user))->assertUnprocessable();
    $browser->post('/api/v1/monthly-plan-items', plannedBody($plan, 'expense', 0), as_($user))->assertUnprocessable();
});

it('lets a real record take the place of the planned item, without counting twice', function () {
    [$user, $browser] = owner($this);
    [$other, $theirs] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 100000, 'opening_date' => '2026-01-01']);
    $card = newCard($browser, $user);
    $plan = planOf($browser, $user, '2026-03');
    $bill = plannedBody($plan, 'expense', 30000);
    $second = plannedBody($plan, 'expense', 5000);
    $browser->post('/api/v1/monthly-plan-items', $bill, as_($user))->assertCreated();
    $browser->post('/api/v1/monthly-plan-items', $second, as_($user))->assertCreated();
    $summary = fn () => $browser->get('/api/v1/monthly-plans/2026-03')->json('data.summary');
    $paid = txBody($account, ['amount_cents' => 28000, 'description' => 'Conta paga']);
    $browser->post('/api/v1/transactions', $paid, as_($user))->assertCreated();
    expect($summary()['expense_planned_cents'])->toBe(35000);

    $url = "/api/v1/monthly-plan-items/{$bill['id']}/fulfilment";
    $found = $browser->get("/api/v1/monthly-plan-items/{$bill['id']}/candidates")->assertOk()->json('data');
    expect($found)->toHaveCount(1);
    $body = array_intersect_key($found[0], array_flip(['record_type', 'record_id', 'record_sync_version']));
    $theirs->put($url, $body, as_($other))->assertNotFound();
    $browser->put($url, ['record_sync_version' => 1] + $body, as_($user))->assertStatus(412);
    $browser->put($url, $body, as_($user))->assertOk();
    $browser->put($url, $body, as_($user))->assertOk();

    // The 280,00 really paid replace the 300,00 planned.
    expect($summary()['expense_planned_cents'])->toBe(33000)->and($summary()['planned_leftover_cents'])->toBe(100000 - 33000);
    $browser->put("/api/v1/monthly-plan-items/{$second['id']}/fulfilment", $body, as_($user))->assertStatus(412);
    $record = fn () => $browser->get("/api/v1/transactions/{$paid['id']}")->json('data');
    $browser->put("/api/v1/monthly-plan-items/{$second['id']}/fulfilment", ['record_sync_version' => $record()['sync_version']] + $body, as_($user))
        ->assertStatus(409)->assertJsonPath('code', 'record_already_linked');

    // The record can still be edited; the link goes back as stored and cannot be changed by hand.
    $edit = ['amount_cents' => 29000, 'plan_item_id' => $bill['id']] + $paid;
    unset($edit['id']);
    $browser->put("/api/v1/transactions/{$paid['id']}", ['plan_item_id' => null] + $edit, as_($user, ['If-Match' => "\"{$record()['sync_version']}\""]))->assertUnprocessable();
    $browser->put("/api/v1/transactions/{$paid['id']}", $edit, as_($user, ['If-Match' => "\"{$record()['sync_version']}\""]))->assertOk();
    expect($summary()['expense_planned_cents'])->toBe(34000);

    $browser->delete($url, as_($user))->assertNoContent();
    expect($summary()['expense_planned_cents'])->toBe(35000);

    // A card purchase: its installments are what counts.
    $purchase = purchaseBody($card, ['total_cents' => 30000, 'installment_count' => 1]);
    $browser->post('/api/v1/card-purchases', $purchase, as_($user))->assertCreated();
    expect($summary()['expense_planned_cents'])->toBe(65000);
    $found = collect($browser->get("/api/v1/monthly-plan-items/{$bill['id']}/candidates")->json('data'))->firstWhere('record_type', 'card_purchase');
    $browser->put($url, array_intersect_key($found, $body), as_($user))->assertOk();
    expect($summary()['expense_planned_cents'])->toBe(35000);

    // Deleting the record gives the item back.
    $version = $browser->get("/api/v1/card-purchases/{$purchase['id']}")->json('data.sync_version');
    $browser->delete("/api/v1/card-purchases/{$purchase['id']}", as_($user, ['If-Match' => "\"{$version}\""]))->assertNoContent();
    $browser->delete("/api/v1/transactions/{$paid['id']}", as_($user, ['If-Match' => "\"{$record()['sync_version']}\""]))->assertNoContent();
    expect($summary()['expense_planned_cents'])->toBe(35000)
        ->and(collect($browser->get('/api/v1/monthly-plans/2026-03')->json('data.items'))->pluck('fulfilled')->all())->toBe([false, false]);
});

it('opens the item again when its record leaves the month, and refuses another currency clearly', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 100000, 'opening_date' => '2026-01-01']);
    $dollars = newAccount($browser, $user, ['currency' => 'USD', 'opening_date' => '2026-01-01']);
    $card = newCard($browser, $user);
    $plan = planOf($browser, $user, '2026-03');
    $summary = fn () => $browser->get('/api/v1/monthly-plans/2026-03')->json('data.summary');
    $linkTo = function (array $item, string $type, string $id, int $version) use ($browser, $user) {
        $browser->post('/api/v1/monthly-plan-items', $item, as_($user))->assertCreated();
        $browser->put("/api/v1/monthly-plan-items/{$item['id']}/fulfilment", ['record_type' => $type, 'record_id' => $id, 'record_sync_version' => $version], as_($user))->assertOk();
    };
    $paid = txBody($account, ['amount_cents' => 28000]);
    $version = $browser->post('/api/v1/transactions', $paid, as_($user))->assertCreated()->json('data.sync_version');
    $linkTo(plannedBody($plan, 'expense', 30000), 'transaction', $paid['id'], $version);
    $record = fn () => $browser->get("/api/v1/transactions/{$paid['id']}")->json('data');
    $put = fn (array $change) => $browser->put("/api/v1/transactions/{$paid['id']}", array_diff_key($change + $record(), array_flip(['id', 'created_at', 'updated_at', 'deleted_at', 'sync_version', 'last_device_id'])),
        as_($user, ['If-Match' => "\"{$record()['sync_version']}\""]));
    expect($summary()['expense_planned_cents'])->toBe(28000);

    $put(['account_id' => $dollars])->assertUnprocessable()->assertJsonPath('code', 'link_plan_currency');
    $put(['occurred_on' => '2026-03-28'])->assertOk()->assertJsonPath('data.plan_item_id', fn ($v) => $v !== null);
    $put(['occurred_on' => '2026-04-02'])->assertOk()->assertJsonPath('data.plan_item_id', null);
    // The planned amount comes back instead of disappearing.
    expect($summary()['expense_planned_cents'])->toBe(30000);

    $purchase = purchaseBody($card, ['total_cents' => 5000, 'installment_count' => 1]);
    $version = $browser->post('/api/v1/card-purchases', $purchase, as_($user))->assertCreated()->json('data.sync_version');
    $linkTo(plannedBody($plan, 'expense', 6000), 'card_purchase', $purchase['id'], $version);
    expect($summary()['expense_planned_cents'])->toBe(35000);
    $edit = ['purchased_on' => '2026-03-25'] + $purchase;
    unset($edit['id']);
    $edit['plan_item_id'] = $browser->get("/api/v1/card-purchases/{$purchase['id']}")->json('data.plan_item_id');
    $etag = '"'.$browser->get("/api/v1/card-purchases/{$purchase['id']}")->json('data.sync_version').'"';
    $browser->put("/api/v1/card-purchases/{$purchase['id']}", $edit, as_($user, ['If-Match' => $etag]))->assertOk()->assertJsonPath('data.plan_item_id', null);
    expect($summary()['expense_planned_cents'])->toBe(36000);
});

it('plans the price of a course once, and paying it does not count twice', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 100000, 'opening_date' => '2026-01-01']);
    $course = ['id' => (string) Str::uuid7(), 'name' => 'Curso de Rust', 'area' => null, 'platform' => null, 'link' => null,
        'price_cents' => 29990, 'currency' => 'BRL', 'priority' => 2, 'stage' => 'wishlist'];
    $browser->post('/api/v1/courses', $course, as_($user))->assertCreated();
    $body = ['month' => '2026-03-01', 'item_id' => (string) Str::uuid7()];
    $url = "/api/v1/courses/{$course['id']}/plan";

    [$intruder, $other] = owner($this);
    $other->post($url, $body, as_($intruder))->assertNotFound();
    $item = $browser->post($url, $body, as_($user))->assertCreated()->json('data');
    $browser->post($url, $body, as_($user))->assertOk();
    $browser->post($url, ['item_id' => (string) Str::uuid7()] + $body, as_($user))->assertStatus(409)->assertJsonPath('code', 'course_already_planned');
    expect($item)->toMatchArray(['kind' => 'expense', 'amount_cents' => 29990, 'course_id' => $course['id'], 'description' => 'Curso de Rust'])
        ->and(collect($browser->get('/api/v1/courses')->json('data'))->firstWhere('id', $course['id'])['planned_month'])->toBe('2026-03-01');
    $planned = fn () => $browser->get('/api/v1/monthly-plans/2026-03')->json('data.summary.expense_planned_cents');
    expect($planned())->toBe(29990);

    // Paid in March and linked to the planned item: still 299,90 planned, once.
    $paid = newTx($browser, $user, $account, ['amount_cents' => 29990, 'occurred_on' => '2026-03-05', 'description' => 'Rust']);
    $found = $browser->get("/api/v1/monthly-plan-items/{$item['id']}/candidates")->assertOk()->json('data');
    $browser->put("/api/v1/monthly-plan-items/{$item['id']}/fulfilment", array_intersect_key($found[0], array_flip(['record_type', 'record_id', 'record_sync_version'])), as_($user))->assertOk();
    expect($planned())->toBe(29990)
        ->and($other->get('/api/v1/monthly-plans/2026-03')->json('data.items'))->toBe([]);

    $free = ['id' => (string) Str::uuid7(), 'price_cents' => null] + $course;
    $browser->post('/api/v1/courses', $free, as_($user))->assertCreated();
    $browser->post("/api/v1/courses/{$free['id']}/plan", ['item_id' => (string) Str::uuid7()] + $body, as_($user))->assertUnprocessable()->assertJsonPath('code', 'course_without_price');
});
