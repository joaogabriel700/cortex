<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// owner() and as_() come from AccountsCategoriesTest; newCard(), invoicesOf(), purchaseBody() from CardsTest.

beforeEach(function () {
    Cache::flush();
    $this->travelTo('2026-03-15 12:00:00');
});

function cardFile(string $card, array $extra = []): array
{
    return $extra + [
        'source_format' => 'csv', 'file_name' => 'fatura.csv', 'card_id' => $card, 'invoice_month' => '2026-03-01',
        'positive_is_purchase' => true,
        'content' => "date,title,amount\n2026-03-02,Mercado,150.00\n2025-12-05,Loja 4/10,80.00\n2026-03-04,Pagamento recebido,-500.00\n2026-03-06,Estorno loja,-10.00",
        'mapping' => ['date' => 'date', 'amount' => 'amount', 'debit' => null, 'credit' => null, 'description' => 'title',
            'external_id' => null, 'date_format' => 'yyyy-mm-dd', 'decimal_separator' => '.', 'delimiter' => ','],
    ];
}

function importCard($browser, $user, array $file, array $decisions = [], string $query = '')
{
    return $browser->post('/api/v1/imports'.$query, ['id' => (string) Str::uuid7(), 'decisions' => (object) $decisions] + $file, as_($user));
}

it('previews, puts every line on the chosen invoice and never repeats it', function () {
    [$user, $browser] = owner($this);
    $card = newCard($browser, $user);
    $file = cardFile($card);

    $preview = $browser->post('/api/v1/imports/inspect', ['positive_is_purchase' => null] + array_diff_key($file, []), as_($user))->assertOk()->json('data');
    expect($preview['positive_is_purchase'])->toBeFalse()->and(invoicesOf($browser, $card))->toBe([]);
    $preview = $browser->post('/api/v1/imports/inspect', $file, as_($user))->assertOk()->json('data.rows');
    expect(array_column($preview, 'amount_cents'))->toBe([-15000, -8000, 50000, 1000])
        ->and(array_column($preview, 'credit'))->toBe([false, false, true, true]);

    // By default the credits (a payment may be among them) stay out.
    importCard($browser, $user, $file)->assertCreated()->assertJsonPath('data.counts.imported', 2)->assertJsonPath('data.counts.ignored', 2);
    $invoices = invoicesOf($browser, $card);
    expect($invoices)->toHaveCount(1)->and($invoices[0]['reference_month'])->toBe('2026-03-01')->and($invoices[0]['items_cents'])->toBe(23000);

    importCard($browser, $user, $file)->assertCreated()->assertJsonPath('data.counts.imported', 0)->assertJsonPath('data.counts.duplicate', 2);
    // On another month the same line is only a warning, left out by default.
    importCard($browser, $user, ['invoice_month' => '2026-04-01'] + $file)->assertCreated()->assertJsonPath('data.counts.imported', 0);
    expect(array_sum(array_column(invoicesOf($browser, $card), 'items_cents')))->toBe(23000);

    // A credit the person asks for becomes a refund.
    importCard($browser, $user, ['content' => "date,title,amount\n2026-03-06,Estorno loja,-10.00"] + $file, [1 => 'import'])
        ->assertCreated()->assertJsonPath('data.counts.imported', 1);
    expect(invoicesOf($browser, $card)[0]['items_cents'])->toBe(22000);
});

it('links an installment already there and undoes only what it created and nobody edited', function () {
    [$user, $browser] = owner($this);
    $card = newCard($browser, $user);
    // March holds the first of three installments of 333,34.
    $browser->post('/api/v1/card-purchases', purchaseBody($card), as_($user))->assertCreated();
    $file = cardFile($card, ['content' => "date,title,amount\n2026-03-10,Notebook 1/3,333.34\n2026-03-02,Mercado,150.00\n2026-03-03,Farmacia,20.00"]);

    $batch = importCard($browser, $user, $file)->assertCreated()
        ->assertJsonPath('data.counts.matched', 1)->assertJsonPath('data.counts.imported', 2)->json('data.id');
    $items = fn () => collect($browser->get('/api/v1/card-invoices/'.invoicesOf($browser, $card)[0]['id'])->json('data.items'));
    $market = $items()->firstWhere('description', 'Mercado');
    $record = $browser->get("/api/v1/card-purchases/{$market['purchase_id']}")->json('data');
    $changed = array_intersect_key($record, array_flip(['card_id', 'category_id', 'kind', 'purchased_on', 'total_cents', 'installment_count',
        'first_installment_number', 'recurrence_occurrence_id', 'plan_item_id'])) + ['description' => 'Mercado do mês'];
    $browser->put("/api/v1/card-purchases/{$market['purchase_id']}", $changed, as_($user, ['If-Match' => "\"{$record['sync_version']}\""]))->assertOk();

    $browser->delete("/api/v1/imports/{$batch}", as_($user))->assertOk()->assertJsonPath('data', ['removed' => 1, 'kept_edited' => 1]);
    expect($items()->pluck('description')->sort()->values()->all())->toBe(['Mercado do mês', 'Notebook']);
    // The kept line still holds its key.
    importCard($browser, $user, $file)->assertCreated()->assertJsonPath('data.counts.duplicate', 1)->assertJsonPath('data.counts.imported', 1);
});

it('asks before changing a paid invoice and keeps cards private', function () {
    [$user, $browser] = owner($this);
    [$other, $theirs] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 500000, 'opening_date' => '2026-01-01']);
    $card = newCard($browser, $user);
    $file = cardFile($card);
    importCard($browser, $user, $file)->assertCreated();
    $invoice = invoicesOf($browser, $card)[0];
    $browser->post('/api/v1/transactions', txBody($account, ['kind' => 'card_payment', 'amount_cents' => 23000, 'card_invoice_id' => $invoice['id']]), as_($user))->assertCreated();

    $more = ['content' => "date,title,amount\n2026-03-09,Padaria,9.00"] + $file;
    importCard($browser, $user, $more)->assertStatus(409)->assertJsonPath('code', 'paid_invoice_change');
    expect(invoicesOf($browser, $card)[0]['items_cents'])->toBe(23000);
    $batch = importCard($browser, $user, $more, [], '?confirm_paid=1')->assertCreated()->json('data.id');

    $theirs->post('/api/v1/imports/inspect', $file, as_($other))->assertUnprocessable()->assertJsonPath('code', 'invalid_reference');
    importCard($theirs, $other, $file)->assertUnprocessable();
    $theirs->delete("/api/v1/imports/{$batch}", as_($other))->assertNotFound();
    importCard($browser, $user, $file + ['account_id' => $account])->assertUnprocessable();

    $browser->delete("/api/v1/imports/{$batch}", as_($user))->assertStatus(409);
    $browser->delete("/api/v1/imports/{$batch}?confirm_paid=1", as_($user))->assertOk()->assertJsonPath('data.removed', 1);
    expect(invoicesOf($browser, $card)[0]['items_cents'])->toBe(23000);
});

it('warns instead of entering backwards a file read again with the sign inverted', function () {
    [$user, $browser] = owner($this);
    $card = newCard($browser, $user);
    $file = cardFile($card);
    importCard($browser, $user, $file)->assertCreated();
    $total = fn () => array_sum(array_column(invoicesOf($browser, $card), 'items_cents'));
    expect($total())->toBe(23000);

    foreach (['2026-03-01', '2026-04-01'] as $month) {
        $inverted = ['positive_is_purchase' => false, 'invoice_month' => $month] + $file;
        $rows = $browser->post('/api/v1/imports/inspect', $inverted, as_($user))->assertOk()->json('data.rows');
        expect(array_unique(array_column($rows, 'status')))->toBe(['probable_duplicate'])
            ->and(array_unique(array_column($rows, 'inverted')))->toBe([true]);
        importCard($browser, $user, $inverted)->assertCreated()->assertJsonPath('data.counts.imported', 0);
        expect($total())->toBe(23000);
    }
});
