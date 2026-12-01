<?php

use Database\Factories\UserFactory;
use Illuminate\Support\Facades\Cache;

// owner() and as_() come from AccountsCategoriesTest; newAccount() and txBody() from
// TransactionsBalancesTest; cardBody(), purchaseBody(), newCard() and invoicesOf() from CardsTest.

beforeEach(function () {
    Cache::flush();
    $this->travelTo('2026-03-15 12:00:00');
});

/** @return array{0: array, 1: string} the body of a new purchase and its ETag */
function boughtOn($browser, $user, string $card, array $extra = []): array
{
    $body = purchaseBody($card, $extra);
    $etag = $browser->post('/api/v1/card-purchases', $body, as_($user))->assertCreated()->headers->get('ETag');

    return [$body, $etag];
}

function editPurchase($browser, $user, array $body, string $etag, array $changes, string $query = '')
{
    $id = $body['id'];
    unset($body['id']);

    return $browser->put("/api/v1/card-purchases/{$id}{$query}", array_merge($body, $changes), as_($user, ['If-Match' => $etag]));
}

/** @return array<string, int> amount of each invoice month with something on it */
function monthsOf($browser, string $card): array
{
    return collect(invoicesOf($browser, $card))->filter(fn (array $i) => $i['items_cents'] !== 0)->pluck('items_cents', 'reference_month')->all();
}

it('edits an installment purchase, keeping every cent', function () {
    [$user, $browser] = owner($this);
    $card = newCard($browser, $user);
    [$body, $etag] = boughtOn($browser, $user, $card);

    // Fewer installments and another amount.
    $response = editPurchase($browser, $user, $body, $etag, ['total_cents' => 90001, 'installment_count' => 2])->assertOk();
    expect($response->json('data.installments.*.amount_cents'))->toBe([45001, 45000])
        ->and(monthsOf($browser, $card))->toBe(['2026-03-01' => 45001, '2026-04-01' => 45000]);
    // The old version cannot overwrite it.
    editPurchase($browser, $user, $body, $etag, ['total_cents' => 1000])->assertStatus(412);

    // Back to three: the removed installment comes back.
    $etag = $response->headers->get('ETag');
    $etag = editPurchase($browser, $user, $body, $etag, [])->assertOk()->headers->get('ETag');
    expect(monthsOf($browser, $card))->toBe(['2026-03-01' => 33334, '2026-04-01' => 33333, '2026-05-01' => 33333]);

    // Another date moves every installment; changing the card days alone moves none.
    $etag = editPurchase($browser, $user, $body, $etag, ['purchased_on' => '2026-03-25'])->assertOk()->headers->get('ETag');
    expect(array_keys(monthsOf($browser, $card)))->toBe(['2026-04-01', '2026-05-01', '2026-06-01']);

    $other = newCard($browser, $user, ['name' => 'Outro']);
    editPurchase($browser, $user, $body, $etag, ['card_id' => $other, 'purchased_on' => '2026-03-25'])->assertOk();
    expect(monthsOf($browser, $card))->toBe([])->and(array_sum(monthsOf($browser, $other)))->toBe(100000);
});

it('warns before changing a paid invoice', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 500000, 'opening_date' => '2026-01-01']);
    $card = newCard($browser, $user);
    [$body, $etag] = boughtOn($browser, $user, $card);
    $this->travelTo('2026-03-22 12:00:00');
    $browser->signIn($user->email, UserFactory::PASSWORD)->assertOk();
    $first = invoicesOf($browser, $card)[0]['id'];
    $browser->post('/api/v1/transactions', txBody($account, ['kind' => 'card_payment', 'card_invoice_id' => $first, 'amount_cents' => 33334, 'occurred_on' => '2026-03-22']), as_($user))->assertCreated();

    editPurchase($browser, $user, $body, $etag, ['total_cents' => 60000])->assertStatus(409)
        ->assertJsonPath('code', 'paid_invoice_change')
        ->assertJsonPath('invoices.0.reference_month', '2026-03-01')
        ->assertJsonPath('invoices.0.before_cents', 33334)->assertJsonPath('invoices.0.after_cents', 20000);
    $browser->delete("/api/v1/card-purchases/{$body['id']}", as_($user, ['If-Match' => $etag]))->assertStatus(409);
    expect(array_sum(monthsOf($browser, $card)))->toBe(100000);

    // A change that leaves the amounts alone needs no confirmation.
    $etag = editPurchase($browser, $user, $body, $etag, ['description' => 'Notebook novo'])->assertOk()->headers->get('ETag');
    editPurchase($browser, $user, $body, $etag, ['total_cents' => 60000], '?confirm_paid=1')->assertOk();
    expect(array_sum(monthsOf($browser, $card)))->toBe(60000)
        // The payment stays; what is over goes to the next invoices.
        ->and(invoicesOf($browser, $card)[1]['previous_balance_cents'])->toBe(20000 - 33334);
});

it('adjusts the dates of one invoice and places new purchases by them', function () {
    [$user, $browser] = owner($this);
    $card = newCard($browser, $user);
    boughtOn($browser, $user, $card);
    [$march, $april] = invoicesOf($browser, $card);
    $put = fn (array $invoice, array $dates) => $browser->put("/api/v1/card-invoices/{$invoice['id']}", $dates, as_($user, ['If-Match' => "\"{$invoice['sync_version']}\""]));

    // Saving without changing anything writes nothing, so the invoice does not count as adjusted.
    $put($march, ['closing_date' => $march['closing_date'], 'due_date' => $march['due_date']])
        ->assertOk()->assertJsonPath('data.sync_version', $march['sync_version']);

    $put($march, ['closing_date' => '2026-03-18', 'due_date' => '2026-03-27'])->assertOk()->assertJsonPath('data.closing_date', '2026-03-18');
    $put($march, ['closing_date' => '2026-03-19', 'due_date' => '2026-03-27'])->assertStatus(412);
    $put($april, ['closing_date' => '2026-03-18', 'due_date' => '2026-04-28'])->assertUnprocessable();
    $put($april, ['closing_date' => '2026-04-20', 'due_date' => '2026-04-19'])->assertUnprocessable();
    $put($april, ['closing_date' => '2026-04-20', 'due_date' => '2026-07-01'])->assertUnprocessable();

    // Bought on the 19th: March already closed on the 18th.
    boughtOn($browser, $user, $card, ['purchased_on' => '2026-03-19', 'total_cents' => 500, 'installment_count' => 1]);
    expect(monthsOf($browser, $card)['2026-04-01'])->toBe(33333 + 500);

    // And a later closing keeps a purchase of the 21st in April.
    $april = invoicesOf($browser, $card)[1];
    $put($april, ['closing_date' => '2026-04-23', 'due_date' => '2026-04-30'])->assertOk();
    boughtOn($browser, $user, $card, ['purchased_on' => '2026-04-21', 'total_cents' => 700, 'installment_count' => 1]);
    expect(monthsOf($browser, $card)['2026-04-01'])->toBe(33333 + 500 + 700);
});

it('deletes only a card without history, and archiving keeps it all', function () {
    [$user, $browser] = owner($this);
    $card = newCard($browser, $user);
    $etagOf = fn (string $id) => $browser->get("/api/v1/cards/{$id}")->assertOk()->headers->get('ETag');
    [$body, $etag] = boughtOn($browser, $user, $card);

    $browser->delete("/api/v1/cards/{$card}", as_($user, ['If-Match' => $etagOf($card)]))->assertStatus(409)->assertJsonPath('code', 'card_has_history');

    $record = cardBody(['id' => $card, 'archived_at' => '2026-03-15T12:00:00Z']);
    unset($record['id']);
    $browser->put("/api/v1/cards/{$card}", $record, as_($user, ['If-Match' => $etagOf($card)]))->assertOk();
    expect($browser->get('/api/v1/cards')->json('data'))->toBe([])
        ->and(array_sum(monthsOf($browser, $card)))->toBe(100000);

    // Once the purchase is gone nothing is left to keep.
    $browser->delete("/api/v1/card-purchases/{$body['id']}", as_($user, ['If-Match' => $etag]))->assertNoContent();
    $invoice = invoicesOf($browser, $card)[0]['id'];
    $browser->delete("/api/v1/cards/{$card}", as_($user, ['If-Match' => $etagOf($card)]))->assertNoContent();
    $browser->get("/api/v1/cards/{$card}")->assertNotFound();
    $browser->get("/api/v1/card-invoices/{$invoice}")->assertNotFound();
});

it('keeps another account out of the new writes', function () {
    [$user, $browser] = owner($this);
    $card = newCard($browser, $user);
    [$body, $etag] = boughtOn($browser, $user, $card);
    $invoice = invoicesOf($browser, $card)[0];

    [$intruder, $other] = owner($this);
    $own = newCard($other, $intruder);
    editPurchase($other, $intruder, $body, $etag, ['card_id' => $own])->assertNotFound();
    $other->delete("/api/v1/cards/{$card}", as_($intruder, ['If-Match' => '"1"']))->assertNotFound();
    $other->put("/api/v1/card-invoices/{$invoice['id']}", ['closing_date' => '2026-03-19', 'due_date' => '2026-03-28'], as_($intruder, ['If-Match' => "\"{$invoice['sync_version']}\""]))->assertNotFound();

    // Nor can the owner move a purchase to someone else's card.
    $browser->signIn($user->email, UserFactory::PASSWORD)->assertOk();
    editPurchase($browser, $user, $body, $etag, ['card_id' => $own])->assertUnprocessable();
});

it('asks before a new purchase or refund changes an invoice with a payment', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 500000, 'opening_date' => '2026-01-01']);
    $card = newCard($browser, $user);
    $browser->post('/api/v1/card-purchases', purchaseBody($card, ['total_cents' => 1000, 'installment_count' => 1]), as_($user))->assertCreated();
    $invoice = invoicesOf($browser, $card)[0];
    $browser->post('/api/v1/transactions', txBody($account, ['kind' => 'card_payment', 'card_invoice_id' => $invoice['id'], 'amount_cents' => 1000]), as_($user))->assertCreated();

    foreach (['purchase', 'refund'] as $kind) {
        $body = purchaseBody($card, ['kind' => $kind, 'total_cents' => 300, 'installment_count' => 1]);
        $browser->post('/api/v1/card-purchases', $body, as_($user))->assertStatus(409)->assertJsonPath('code', 'paid_invoice_change')
            ->assertJsonPath('invoices.0.reference_month', $invoice['reference_month']);
        expect(invoicesOf($browser, $card)[0]['items_cents'])->toBe(1000 + ($kind === 'refund' ? 300 : 0));
        $browser->post('/api/v1/card-purchases?confirm_paid=1', $body, as_($user))->assertCreated();
        // A retry of what was accepted does not ask again.
        $browser->post('/api/v1/card-purchases', $body, as_($user))->assertOk();
    }
    // An invoice without payment is not affected.
    $browser->post('/api/v1/card-purchases', purchaseBody($card, ['purchased_on' => '2026-03-25', 'installment_count' => 1]), as_($user))->assertCreated();

    $browser->post('/api/v1/recurrences', recurrenceBody('', ['account_id' => null, 'card_id' => $card, 'amount_cents' => 100, 'start_date' => '2026-03-01']), as_($user))->assertCreated();
    $occurrence = occurrencesOf($browser)[0];
    $url = "/api/v1/recurrence-occurrences/{$occurrence['id']}/confirm";
    $record = ['record_id' => (string) Str::uuid7()];
    $browser->post($url, $record, as_($user))->assertStatus(409)->assertJsonPath('code', 'paid_invoice_change');
    $browser->post("{$url}?confirm_paid=1", $record, as_($user))->assertCreated();
});

it('follows the days the card has now, unless a closing date was adjusted, also in the month view', function () {
    [$user, $browser] = owner($this);
    $card = cardBody();
    $etag = $browser->post('/api/v1/cards', $card, as_($user))->assertCreated()->headers->get('ETag');
    // A removed purchase leaves an empty, hidden invoice of March that closes on day 20.
    $gone = purchaseBody($card['id'], ['installment_count' => 1]);
    $tag = $browser->post('/api/v1/card-purchases', $gone, as_($user))->assertCreated()->headers->get('ETag');
    $browser->delete("/api/v1/card-purchases/{$gone['id']}", as_($user, ['If-Match' => $tag]))->assertNoContent();

    $browser->put("/api/v1/cards/{$card['id']}", ['closing_day' => 5] + collect($card)->except('id')->all(), as_($user, ['If-Match' => $etag]))->assertOk();
    $new = $browser->post('/api/v1/card-purchases', purchaseBody($card['id'], ['installment_count' => 1]), as_($user))->assertCreated();
    $invoice = collect(invoicesOf($browser, $card['id']))->firstWhere('id', $new->json('data.installments.0.invoice_id'));
    expect($invoice['reference_month'])->toBe('2026-04-01');

    // April is adjusted to close on March 12: a recurrence due on March 10 still falls in it, one due
    // on the 12th goes to May, in the month view too.
    $browser->put("/api/v1/card-invoices/{$invoice['id']}", ['closing_date' => '2026-03-12', 'due_date' => '2026-04-28'], as_($user, ['If-Match' => '"'.$invoice['sync_version'].'"']))->assertOk();
    foreach ([[10, 111], [12, 222]] as [$day, $cents]) {
        $browser->post('/api/v1/recurrences', recurrenceBody('', ['account_id' => null, 'card_id' => $card['id'], 'amount_cents' => $cents, 'day_of_month' => $day, 'start_date' => '2026-03-01', 'end_date' => '2026-03-31']), as_($user))->assertCreated();
    }
    $planned = fn (string $month) => $browser->get("/api/v1/finance/months/{$month}")->assertOk()->json('data.totals.expense_planned_cents');
    expect([$planned('2026-04') - 100000, $planned('2026-05')])->toBe([111, 222]);
});
