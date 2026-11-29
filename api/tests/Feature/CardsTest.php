<?php

use App\Modules\Finance\Cards\CardPurchaseWriter;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// owner() and as_() come from AccountsCategoriesTest; newAccount(), txBody() and balancesOf() from
// TransactionsBalancesTest; recurrenceBody() and occurrencesOf() from RecurrencesTest.

beforeEach(function () {
    Cache::flush();
    $this->travelTo('2026-03-15 12:00:00');
});

function cardBody(array $extra = []): array
{
    return $extra + [
        'id' => (string) Str::uuid7(), 'name' => 'Cartão', 'institution' => null, 'last_four' => '1234', 'currency' => 'BRL',
        'closing_day' => 20, 'due_day' => 28, 'credit_limit_cents' => 500000, 'default_payment_account_id' => null,
        'archived_at' => null,
    ];
}

function purchaseBody(string $card, array $extra = []): array
{
    return $extra + [
        'id' => (string) Str::uuid7(), 'card_id' => $card, 'category_id' => null, 'kind' => 'purchase',
        'description' => 'Notebook', 'purchased_on' => '2026-03-10', 'total_cents' => 100000,
        'installment_count' => 3, 'first_installment_number' => 1, 'recurrence_occurrence_id' => null, 'plan_item_id' => null,
    ];
}

function newCard($browser, $user, array $extra = []): string
{
    $body = cardBody($extra);
    $browser->post('/api/v1/cards', $body, as_($user))->assertCreated();

    return $body['id'];
}

function invoicesOf($browser, string $card): array
{
    return collect($browser->get("/api/v1/cards/{$card}/invoices")->assertOk()->json('data'))->sortBy('reference_month')->values()->all();
}

it('splits cents and dates the invoices, short months included', function () {
    expect(CardPurchaseWriter::split(100000, 3))->toBe([33334, 33333, 33333])
        ->and(CardPurchaseWriter::invoiceDates('2026-02-01', 30, 31))->toBe(['closing_date' => '2026-02-28', 'due_date' => '2026-02-28'])
        // Closing after the due day: it closes in the month before.
        ->and(CardPurchaseWriter::invoiceDates('2026-01-01', 28, 5))->toBe(['closing_date' => '2025-12-28', 'due_date' => '2026-01-05'])
        // The vector of sync.md §6.
        ->and(CardPurchaseWriter::invoiceId('019a1b00-0000-7000-8000-000000000020', '2026-12-01'))
        ->toBe('197ca0bf-b42d-57c4-9551-f18bcda28d88');
});

it('puts installments on the invoices and settles the oldest one first', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 500000, 'opening_date' => '2026-01-01']);
    $card = newCard($browser, $user);

    $body = purchaseBody($card);
    $browser->post('/api/v1/card-purchases', $body, as_($user))->assertCreated();
    $browser->post('/api/v1/card-purchases', $body, as_($user))->assertOk();
    // Bought on the closing day: goes to the next invoice.
    $browser->post('/api/v1/card-purchases', purchaseBody($card, ['purchased_on' => '2026-03-20', 'total_cents' => 5000, 'installment_count' => 1]), as_($user))->assertCreated();
    // An installment plan already running: only 5 and 6 of 6 are tracked.
    $running = $browser->post('/api/v1/card-purchases', purchaseBody($card, ['purchased_on' => '2025-11-10', 'total_cents' => 2000, 'installment_count' => 6, 'first_installment_number' => 5]), as_($user))->assertCreated();
    expect($running->json('data.installments.*.number'))->toBe([5, 6]);

    $invoices = invoicesOf($browser, $card);
    expect(array_column($invoices, 'reference_month'))->toBe(['2026-03-01', '2026-04-01', '2026-05-01'])
        ->and(array_column($invoices, 'items_cents'))->toBe([34334, 39333 + 0, 33333]);

    $this->travelTo('2026-04-01 12:00:00');
    $browser->signIn($user->email, UserFactory::PASSWORD)->assertOk();
    expect(invoicesOf($browser, $card)[0]['status'])->toBe('overdue');

    // Paying through the second invoice settles the first one too.
    $second = invoicesOf($browser, $card)[1];
    $browser->post('/api/v1/transactions', txBody($account, ['kind' => 'card_payment', 'card_invoice_id' => $second['id'], 'amount_cents' => 40000, 'occurred_on' => '2026-04-01']), as_($user))->assertCreated();

    [$first, $second] = invoicesOf($browser, $card);
    expect([$first['status'], $first['own_open_cents'], $second['own_open_cents']])->toBe(['paid', 0, 34334 + 39333 - 40000])
        ->and(balancesOf($browser)[0][$account])->toBe(460000);

    $list = $browser->get('/api/v1/cards')->assertOk()->json('data.0');
    expect($list['used_limit_cents'])->toBe(107000 - 40000)->and($list['available_limit_cents'])->toBe(500000 - 67000);

    $detail = $browser->get("/api/v1/card-invoices/{$second['id']}")->assertOk();
    expect($detail->json('data.payments'))->toHaveCount(1)->and($detail->json('data.items.0.installment_count'))->toBeInt();
});

it('removes a purchase with its installments', function () {
    [$user, $browser] = owner($this);
    $card = newCard($browser, $user);
    $body = purchaseBody($card);
    $etag = $browser->post('/api/v1/card-purchases', $body, as_($user))->assertCreated()->headers->get('ETag');

    $browser->delete("/api/v1/card-purchases/{$body['id']}", as_($user, ['If-Match' => $etag]))->assertNoContent();

    expect(array_sum(array_column(invoicesOf($browser, $card), 'items_cents')))->toBe(0);
});

it('confirms a card recurrence as a purchase of its invoice', function () {
    [$user, $browser] = owner($this);
    $card = newCard($browser, $user);
    $browser->post('/api/v1/recurrences', recurrenceBody('', ['account_id' => null, 'card_id' => $card, 'amount_cents' => 3990]), as_($user))->assertCreated();
    $occurrence = occurrencesOf($browser)[0];
    $record = (string) Str::uuid7();
    $url = "/api/v1/recurrence-occurrences/{$occurrence['id']}/confirm";

    $browser->post($url, ['record_id' => $record], as_($user))->assertCreated()
        ->assertJsonPath('data.record_type', 'card_purchase')
        ->assertJsonPath('data.occurrence.status', 'confirmed')
        ->assertJsonPath('data.occurrence.record.paid_on', '2026-03-10');
    $browser->post($url, ['record_id' => $record], as_($user))->assertOk();

    expect(invoicesOf($browser, $card)[0]['items_cents'])->toBe(3990);
});

it('keeps cards private and refuses invalid values', function () {
    [$user, $browser] = owner($this);
    $card = newCard($browser, $user);
    $browser->post('/api/v1/card-purchases', purchaseBody($card), as_($user))->assertCreated();
    $invoice = invoicesOf($browser, $card)[0]['id'];

    // The full number never gets in.
    $browser->post('/api/v1/cards', cardBody(['last_four' => '4111111111111111']), as_($user))->assertUnprocessable();
    $browser->post('/api/v1/card-purchases', purchaseBody($card, ['total_cents' => 2]), as_($user))->assertUnprocessable();

    [$intruder, $other] = owner($this);
    $own = newAccount($other, $intruder);
    $other->get("/api/v1/cards/{$card}")->assertNotFound();
    $other->get("/api/v1/cards/{$card}/invoices")->assertNotFound();
    $other->get("/api/v1/card-invoices/{$invoice}")->assertNotFound();
    expect($other->get('/api/v1/cards')->json('data'))->toBe([]);
    $other->post('/api/v1/card-purchases', purchaseBody($card), as_($intruder))->assertUnprocessable();
    $other->post('/api/v1/transactions', txBody($own, ['kind' => 'card_payment', 'card_invoice_id' => $invoice]), as_($intruder))->assertUnprocessable();
});
