<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// owner() and as_() come from AccountsCategoriesTest; newAccount() and balancesOf() from TransactionsBalancesTest.

beforeEach(fn () => Cache::flush());

/** A minimal .xlsx: a shared string header, a date serial, a number and a formula with its saved result. */
function workbook(): string
{
    $path = tempnam(sys_get_temp_dir(), 'test');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Extrato" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Data</t></si><si><t>Descrição</t></si><si><t>Valor</t></si><si><r><t>Mer</t></r><r><t>cado</t></r></si></sst>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        .'<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c></row>'
        .'<row r="2"><c r="A2"><v>46083</v></c><c r="B2" t="s"><v>3</v></c><c r="C2"><v>-150.5</v></c></row>'
        .'<row r="3"><c r="A3"><v>46084</v></c><c r="B3" t="inlineStr"><is><t>=cmd|calc</t></is></c><c r="C3"><f>WEBSERVICE("http://x")</f><v>-20</v></c></row>'
        .'</sheetData></worksheet>');
    $zip->close();
    $bytes = file_get_contents($path);
    unlink($path);

    return base64_encode($bytes);
}

it('reads only the values of a spreadsheet and never imports a line twice', function () {
    [$user, $browser] = owner($this);
    $account = newAccount($browser, $user, ['opening_balance_cents' => 100000, 'opening_date' => '2026-01-01']);
    $file = ['source_format' => 'xlsx', 'file_name' => 'extrato.xlsx', 'account_id' => $account, 'content' => workbook(), 'mapping' => null];

    $first = $browser->post('/api/v1/imports/inspect', $file, as_($user))->assertOk()->json('data');
    expect($first['columns'])->toBe(['Data', 'Descrição', 'Valor'])->and($first['mapping']['amount'])->toBe('Valor');
    $file['mapping'] = $first['mapping'];
    $rows = $browser->post('/api/v1/imports/inspect', $file, as_($user))->assertOk()->json('data.rows');
    expect(array_column($rows, 'occurred_on'))->toBe(['2026-03-02', '2026-03-03'])
        ->and(array_column($rows, 'amount_cents'))->toBe([-15050, -2000])
        ->and(array_column($rows, 'description'))->toBe(['Mercado', '=cmd|calc']);

    $store = fn () => $browser->post('/api/v1/imports', ['id' => (string) Str::uuid7(), 'decisions' => (object) []] + $file, as_($user));
    $store()->assertCreated()->assertJsonPath('data.counts.imported', 2);
    $store()->assertCreated()->assertJsonPath('data.counts.imported', 0)->assertJsonPath('data.counts.duplicate', 2);
    expect(balancesOf($browser)[0][$account])->toBe(100000 - 17050);

    $browser->post('/api/v1/imports/inspect', ['content' => base64_encode('not a zip')] + $file, as_($user))->assertUnprocessable();
    $browser->post('/api/v1/imports/inspect', ['content' => '%%%'] + $file, as_($user))->assertUnprocessable();
    [$other, $theirs] = owner($this);
    $theirs->post('/api/v1/imports/inspect', $file, as_($other))->assertUnprocessable()->assertJsonPath('code', 'invalid_reference');
});
