<?php

use App\Modules\Finance\Planning\BudgetWriter;
use Illuminate\Support\Facades\Cache;

// Helpers come from the other finance tests: owner(), as_(), newAccount(), newTx(), categoryId(),
// recurrenceBody(), cardBody(), purchaseBody() and newCard().

beforeEach(function () {
    Cache::flush();
    $this->travelTo('2026-03-15 12:00:00');
});

function setBudget($browser, $user, string $category, int $cents, string $month = '2026-03-01')
{
    $id = BudgetWriter::id($user->id, $category, $month, 'BRL');

    return $browser->put("/api/v1/budgets/{$id}", ['category_id' => $category, 'month' => $month, 'currency' => 'BRL', 'amount_cents' => $cents], as_($user, ['If-None-Match' => '*']));
}

function monthRow($browser, ?string $category, string $month = '2026-03'): array
{
    $row = collect($browser->get("/api/v1/finance/months/{$month}")->assertOk()->json('data.categories'))
        ->first(fn ($r) => $r['root_id'] === $category && $r['kind'] === 'expense');

    return [$row['planned_cents'] ?? 0, $row['actual_cents'] ?? 0];
}

it('compares planned and actual by category, with cards in the month of the invoice', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_date' => '2026-01-01']);
    $food = categoryId($browser, 'expense.food');
    newTx($browser, $user, $account, ['category_id' => $food, 'amount_cents' => 3000]);
    // Closes on day 20, due on day 28: bought on March 10, due in March; bought on March 25, due in April.
    $card = newCard($browser, $user);
    $browser->post('/api/v1/card-purchases', purchaseBody($card, ['category_id' => $food, 'total_cents' => 2000, 'installment_count' => 1]), as_($user))->assertCreated();
    $browser->post('/api/v1/card-purchases', purchaseBody($card, ['category_id' => $food, 'total_cents' => 900, 'installment_count' => 1, 'purchased_on' => '2026-03-25']), as_($user))->assertCreated();

    expect(monthRow($browser, $food))->toBe([2000, 5000])
        ->and(monthRow($browser, $food, '2026-04'))->toBe([900, 900]);

    // The planned value is the larger of the budget and what is already committed.
    setBudget($browser, $user, $food, 10000)->assertCreated();
    $browser->post('/api/v1/recurrences', recurrenceBody($account, ['category_id' => $food, 'amount_cents' => 1500, 'day_of_month' => 20, 'start_date' => '2026-03-01']), as_($user))->assertCreated();

    expect(monthRow($browser, $food))->toBe([10000, 5000]);
});

it('creates, changes, removes, revives and copies a budget', function () {
    [$user, $browser] = owner($this);
    $food = categoryId($browser, 'expense.food');
    $id = BudgetWriter::id($user->id, $food, '2026-03-01', 'BRL');

    $etag = setBudget($browser, $user, $food, 500)->assertCreated()->headers->get('ETag');
    $etag = $browser->put("/api/v1/budgets/{$id}", ['category_id' => $food, 'month' => '2026-03-01', 'currency' => 'BRL', 'amount_cents' => 700], as_($user, ['If-Match' => $etag]))->assertOk()->headers->get('ETag');
    $browser->delete("/api/v1/budgets/{$id}", as_($user, ['If-Match' => $etag]))->assertNoContent();
    setBudget($browser, $user, $food, 800)->assertCreated();

    $copy = ['from_month' => '2026-03-01', 'to_month' => '2026-04-01', 'currency' => 'BRL'];
    $browser->post('/api/v1/budgets/copy', $copy, as_($user))->assertOk()->assertJsonPath('data.created', 1);
    $browser->post('/api/v1/budgets/copy', $copy, as_($user))->assertOk()->assertJsonPath('data.skipped', 1);

    expect($browser->get('/api/v1/budgets?month=2026-04')->json('data.0.amount_cents'))->toBe(800);
});

it('keeps budgets private and refuses invalid values', function () {
    [$user, $browser] = owner($this);
    $food = categoryId($browser, 'expense.food');
    setBudget($browser, $user, $food, 500)->assertCreated();
    setBudget($browser, $user, $food, -1, '2026-05-01')->assertUnprocessable();

    [$intruder, $other] = owner($this);
    setBudget($other, $intruder, $food, 100)->assertUnprocessable();
    expect($other->get('/api/v1/budgets?month=2026-03')->json('data'))->toBe([])
        ->and($other->get('/api/v1/finance/months/2026-03')->json('data.categories'))->toBe([]);
});
