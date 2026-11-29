<?php

use App\Modules\Finance\Imports\StatementFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// Helpers come from the other finance tests: owner(), as_(), newAccount(), newTx() and balancesOf().

beforeEach(fn () => Cache::flush());

const CSV_MAPPING = [
    'date' => 'Data', 'amount' => 'Valor', 'debit' => null, 'credit' => null, 'description' => 'Descrição',
    'external_id' => null, 'date_format' => 'dd/mm/yyyy', 'decimal_separator' => ',', 'delimiter' => ';',
];

function csvFile(string $account, array $lines, array $extra = []): array
{
    return $extra + [
        'source_format' => 'csv', 'file_name' => 'extrato.csv', 'account_id' => $account,
        'content' => "Data;Descrição;Valor\n".implode("\n", $lines)."\n", 'mapping' => CSV_MAPPING,
    ];
}

function importIt($browser, $user, array $file, array $decisions = [])
{
    return $browser->post('/api/v1/imports', $file + ['id' => (string) Str::uuid7(), 'decisions' => (object) $decisions], as_($user));
}

it('reads amounts and dates without guessing', function () {
    expect(StatementFile::cents('R$ -1.234,56', ','))->toBe(-123456)
        ->and(StatementFile::cents('(12.50)', '.'))->toBe(-1250)
        ->and(StatementFile::cents('1,234.5', '.'))->toBe(123450)
        ->and(StatementFile::cents('0,07-', ','))->toBe(-7)
        ->and(StatementFile::cents('12.50', ','))->toBeNull()
        ->and(StatementFile::cents('abc', ','))->toBeNull();

    $rows = StatementFile::ofx('<BANKTRANLIST><STMTTRN><DTPOSTED>20260310120000[-3:BRT]<TRNAMT>-19.90<FITID>A1<MEMO>Mercado &amp; cia'
        .'<STMTTRN><DTPOSTED>20260231<TRNAMT>5.00</STMTTRN></BANKTRANLIST>');
    expect($rows[0])->toMatchArray(['occurred_on' => '2026-03-10', 'amount_cents' => -1990, 'description' => 'Mercado & cia', 'external_id' => 'A1', 'error' => null])
        ->and($rows[1]['error'])->toBe('date');
});

it('previews, imports once and never repeats a line, even after it was deleted', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 10000, 'opening_date' => '2026-01-01']);
    // Typed by hand two days before the bank date.
    newTx($browser, $user, $account, ['amount_cents' => 700, 'occurred_on' => '2026-03-01', 'description' => 'Padaria']);
    // Two identical coffees are two entries.
    $lines = ['02/03/2026;Café;-5,00', '02/03/2026;Café;-5,00', '03/03/2026;PAG PADARIA;-7,00', '05/03/2026;Salário;1.000,00', 'x;Ruim;1,00'];

    $suggested = $browser->post('/api/v1/imports/inspect', csvFile($account, $lines, ['mapping' => null]), as_($user))->assertOk();
    expect($suggested->json('data.mapping'))->toMatchArray(['date' => 'Data', 'amount' => 'Valor', 'description' => 'Descrição', 'delimiter' => ';']);
    $preview = $browser->post('/api/v1/imports/inspect', csvFile($account, $lines), as_($user))->assertOk();
    expect(array_column($preview->json('data.rows'), 'status'))->toBe(['new', 'new', 'possible_match', 'new', 'error'])
        ->and(balancesOf($browser)[0][$account])->toBe(9300);

    $file = csvFile($account, $lines) + ['id' => (string) Str::uuid7(), 'decisions' => (object) []];
    $browser->post('/api/v1/imports', $file, as_($user))->assertCreated()
        ->assertJsonPath('data.counts', ['imported' => 3, 'matched' => 1, 'duplicate' => 0, 'ignored' => 0, 'error' => 1]);
    $browser->post('/api/v1/imports', $file, as_($user))->assertOk();
    expect(balancesOf($browser)[0][$account])->toBe(10000 - 700 - 1000 + 100000);

    // Delete one imported entry, then import an overlapping file.
    $salary = collect($browser->get('/api/v1/transactions')->json('data'))->firstWhere('description', 'Salário');
    $browser->delete("/api/v1/transactions/{$salary['id']}", as_($user, ['If-Match' => '"'.$salary['sync_version'].'"']))->assertNoContent();
    $again = importIt($browser, $user, csvFile($account, [...$lines, '06/03/2026;Livro;-30,00']))->assertCreated();

    expect($again->json('data.counts'))->toMatchArray(['imported' => 1, 'duplicate' => 4])
        ->and(balancesOf($browser)[0][$account])->toBe(10000 - 700 - 1000 - 3000);

    // Undo removes only what that import created and frees its lines.
    $browser->delete("/api/v1/imports/{$again->json('data.id')}", as_($user))->assertOk()->assertJsonPath('data.removed', 1);
    expect(balancesOf($browser)[0][$account])->toBe(8300);
    importIt($browser, $user, csvFile($account, ['06/03/2026;Livro;-30,00']))->assertJsonPath('data.counts.imported', 1);
});

it('warns about the same period in another format instead of importing it again', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 10000, 'opening_date' => '2026-01-01']);
    $ofx = ['source_format' => 'ofx', 'file_name' => 'a.ofx', 'account_id' => $account, 'mapping' => null,
        'content' => '<BANKTRANLIST><STMTTRN><DTPOSTED>20260302<TRNAMT>-5.00<FITID>1<MEMO>CAFE 123</STMTTRN>'];
    importIt($browser, $user, $ofx)->assertCreated();
    $csv = csvFile($account, ['02/03/2026;Café da esquina;-5,00', '02/03/2026;Outro café;-5,00']);

    // One line pairs with the OFX one; the second is a different entry.
    expect(array_column($browser->post('/api/v1/imports/inspect', $csv, as_($user))->json('data.rows'), 'status'))
        ->toBe(['probable_duplicate', 'new']);
    importIt($browser, $user, $csv)->assertCreated()->assertJsonPath('data.counts.imported', 1)->assertJsonPath('data.counts.ignored', 1);
    expect(balancesOf($browser)[0][$account])->toBe(9000);
});

it('keeps an entry edited after the import when the import is undone', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_date' => '2026-01-01']);
    $file = csvFile($account, ['02/03/2026;Café;-5,00', '03/03/2026;Livro;-30,00']);
    $batch = importIt($browser, $user, $file)->assertCreated()->json('data.id');

    $coffee = collect($browser->get('/api/v1/transactions')->json('data'))->firstWhere('description', 'Café');
    $fields = collect($coffee)->except(['id', 'created_at', 'updated_at', 'deleted_at', 'sync_version', 'last_device_id'])->all();
    $browser->put("/api/v1/transactions/{$coffee['id']}", ['notes' => 'editado'] + $fields, as_($user, ['If-Match' => '"'.$coffee['sync_version'].'"']))->assertOk();

    $browser->delete("/api/v1/imports/{$batch}", as_($user))->assertOk()->assertJsonPath('data', ['removed' => 1, 'kept_edited' => 1]);
    expect(collect($browser->get('/api/v1/transactions')->json('data'))->pluck('description')->all())->toBe(['Café']);
    importIt($browser, $user, $file)->assertCreated()->assertJsonPath('data.counts.duplicate', 1)->assertJsonPath('data.counts.imported', 1);
});

it('keeps imports private and accepts a file larger than the normal body limit', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user);
    $batch = importIt($browser, $user, csvFile($account, ['02/03/2026;Café;-5,00']))->assertCreated()->json('data.id');
    $large = csvFile($account, array_map(fn (int $i) => "02/03/2026;Item {$i} ".str_repeat('x', 100).';-1,00', range(1, 800)));
    $browser->post('/api/v1/imports/inspect', $large, as_($user))->assertOk();

    [$intruder, $other] = owner($this);
    expect($other->get('/api/v1/imports')->json('data'))->toBe([]);
    $other->delete("/api/v1/imports/{$batch}", as_($intruder))->assertNotFound();
    $other->post('/api/v1/imports/inspect', csvFile($account, ['02/03/2026;Café;-5,00']), as_($intruder))->assertUnprocessable();
});
