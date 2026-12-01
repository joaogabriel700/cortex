<?php

use Illuminate\Support\Facades\Cache;

// owner() and as_() come from AccountsCategoriesTest; newCard(), invoicesOf(), purchaseBody() from CardsTest.

beforeEach(function () {
    Cache::flush();
    $this->travelTo('2026-03-15 12:00:00');
});

it('brings the last installments to the open invoice without changing the money', function () {
    [$user, $browser] = owner($this);
    [$other, $theirs] = owner($this);
    $card = newCard($browser, $user);
    $body = purchaseBody($card, ['total_cents' => 100000, 'installment_count' => 4]);
    $etag = $browser->post('/api/v1/card-purchases', $body, as_($user))->assertCreated()->headers->get('ETag');
    $months = fn () => collect(invoicesOf($browser, $card))->pluck('items_cents', 'reference_month')->all();
    $send = fn (?int $count, string $tag, string $query = '') => $browser->post(
        "/api/v1/card-purchases/{$body['id']}/anticipate{$query}", ['count' => $count], as_($user, ['If-Match' => $tag]));

    $theirs->post("/api/v1/card-purchases/{$body['id']}/anticipate", ['count' => null], as_($other, ['If-Match' => $etag]))->assertNotFound();
    $send(9, $etag)->assertUnprocessable();
    $new = $send(2, $etag)->assertOk()->assertJsonPath('data.total_cents', 100000)->headers->get('ETag');
    expect($months())->toBe(['2026-03-01' => 75000, '2026-04-01' => 25000, '2026-05-01' => 0, '2026-06-01' => 0]);

    // The old version no longer works.
    $send(null, $etag)->assertStatus(412);

    // Editing the text keeps every installment where it was put.
    $edit = ['description' => 'Notebook novo'] + $body;
    unset($edit['id']);
    $new = $browser->put("/api/v1/card-purchases/{$body['id']}", $edit, as_($user, ['If-Match' => $new]))->assertOk()->headers->get('ETag');
    expect($months()['2026-03-01'])->toBe(75000);

    $new = $send(null, $new)->assertOk()->headers->get('ETag');
    expect($months()['2026-03-01'])->toBe(100000)->and(array_sum($months()))->toBe(100000);
    $send(null, $new)->assertUnprocessable()->assertJsonPath('code', 'nothing_to_anticipate');
});

it('asks before changing an invoice that has a payment', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 500000, 'opening_date' => '2026-01-01']);
    $card = newCard($browser, $user);
    $body = purchaseBody($card);
    $etag = $browser->post('/api/v1/card-purchases', $body, as_($user))->assertCreated()->headers->get('ETag');
    $april = invoicesOf($browser, $card)[1];
    $browser->post('/api/v1/transactions', txBody($account, ['kind' => 'card_payment', 'amount_cents' => 100000, 'card_invoice_id' => $april['id']]), as_($user))->assertCreated();
    $url = "/api/v1/card-purchases/{$body['id']}/anticipate";

    $browser->post($url, ['count' => null], as_($user, ['If-Match' => $etag]))->assertStatus(409)->assertJsonPath('code', 'paid_invoice_change');
    expect(invoicesOf($browser, $card)[1]['items_cents'])->toBe(33333);
    $browser->post($url.'?confirm_paid=1', ['count' => null], as_($user, ['If-Match' => $etag]))->assertOk();
    expect(invoicesOf($browser, $card)[0]['items_cents'])->toBe(100000);
});
