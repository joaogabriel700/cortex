<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// owner(), as_() and productBody() come from the other tests.

beforeEach(fn () => Cache::flush());

/** A workbook like the user's: investments, contributions (one by formula), things to buy and a sheet to ignore. */
function organizer(): string
{
    $sheet = fn (array $rows) => '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.implode('', array_map(
        fn (array $cells, int $r) => '<row r="'.($r + 1).'">'.implode('', array_map(fn ($v) => is_array($v)
            ? '<c><f>'.$v[0].'</f><v>'.$v[1].'</v></c>'
            : (is_numeric($v) ? "<c><v>{$v}</v></c>" : '<c t="inlineStr"><is><t>'.htmlspecialchars($v).'</t></is></c>'), $cells)).'</row>',
        $rows, array_keys($rows))).'</sheetData></worksheet>';
    $path = tempnam(sys_get_temp_dir(), 'test');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'
        .'<sheet name="Dashboard" sheetId="1" r:id="rId1"/><sheet name="Investimentos" sheetId="2" r:id="rId2"/><sheet name="Aportes e saldos" sheetId="3" r:id="rId3"/><sheet name="Quero comprar" sheetId="4" r:id="rId4"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        .'<Relationship Id="rId1" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Target="worksheets/sheet2.xml"/><Relationship Id="rId3" Target="worksheets/sheet3.xml"/><Relationship Id="rId4" Target="worksheets/sheet4.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet([['Saldo total'], [['SUM(A1:A9)', 999]]]));
    $zip->addFromString('xl/worksheets/sheet2.xml', $sheet([['Produto', 'Saldo inicial', 'Data de início', 'Meta'], ['Tesouro Selic', '1000.5', 46023, '5000'], ['CDB Banco', '0', '', '']]));
    $zip->addFromString('xl/worksheets/sheet3.xml', $sheet([['Data', 'Produto', 'Tipo', 'Valor'], [46054, 'tesouro selic', 'Aporte', '200'], [46054, 'Tesouro Selic', 'Aporte', '200'],
        [46082, 'CDB Banco', 'Resgate', ['B2*0.25', '50']], [46082, 'Ações XPTO', 'Aporte', '10']]));
    $zip->addFromString('xl/worksheets/sheet4.xml', $sheet([['Item', 'Preço', 'Link', 'Prioridade'], ['Notebook', 'R$ 4.500,00', 'https://example.com/nb', 'Alta'], ['Viagem', '', 'javascript:alert(1)', '']]));
    $zip->close();
    $bytes = file_get_contents($path);
    unlink($path);

    return base64_encode($bytes);
}

it('imports the investments, contributions and wishes of the workbook once, with values only', function () {
    [$user, $browser] = owner($this);
    $file = ['file_name' => 'organizador.xlsx', 'content' => organizer(), 'mapping' => null];

    $sheets = collect($browser->post('/api/v1/imports/sheet/inspect', $file, as_($user))->assertOk()->json('data.sheets'))->keyBy('name');
    expect($sheets->map(fn ($s) => $s['kind'])->all())->toBe(['Dashboard' => 'ignore', 'Investimentos' => 'products', 'Aportes e saldos' => 'contributions', 'Quero comprar' => 'wishes'])
        ->and($sheets['Investimentos']['mapping'])->toBe(['name' => 'Produto', 'opening' => 'Saldo inicial', 'date' => 'Data de início', 'goal' => 'Meta'])
        ->and(array_column($sheets['Aportes e saldos']['rows'], 'status'))->toBe(['new', 'new', 'new', 'error'])
        ->and($sheets['Aportes e saldos']['rows'][2])->toMatchArray(['direction' => 'investment_out', 'amount_cents' => 5000, 'date' => '2026-03-01'])
        ->and($sheets['Aportes e saldos']['rows'][3]['error'])->toBe('product')
        ->and(array_column($sheets['Quero comprar']['rows'], 'link'))->toBe(['https://example.com/nb', null]);

    $browser->post('/api/v1/imports/sheet', $file, as_($user))->assertOk()
        ->assertJsonPath('data.counts.products', ['imported' => 2, 'duplicate' => 0, 'error' => 0])
        ->assertJsonPath('data.counts.contributions', ['imported' => 3, 'duplicate' => 0, 'error' => 1])
        ->assertJsonPath('data.counts.wishes', ['imported' => 2, 'duplicate' => 0, 'error' => 0]);
    $again = $browser->post('/api/v1/imports/sheet', $file, as_($user))->assertOk()->json('data.counts');
    expect($again['products']['imported'] + $again['contributions']['imported'] + $again['wishes']['imported'])->toBe(0)
        ->and($again['contributions']['duplicate'])->toBe(3);

    $products = collect($browser->get('/api/v1/investment-products')->json('data'))->keyBy('name');
    expect($products['Tesouro Selic'])->toMatchArray(['opening_balance_cents' => 100050, 'opening_date' => '2026-01-01', 'goal_amount_cents' => 500000, 'type' => 'other']);
    $moves = collect($browser->get('/api/v1/transactions')->json('data'))->sortBy(fn ($m) => abs($m['amount_cents']))->values();
    expect($moves->map(fn ($m) => [$m['kind'], abs($m['amount_cents'])])->all())->toBe([['investment_out', 5000], ['investment_in', 20000], ['investment_in', 20000]]);
    $goals = collect($browser->get('/api/v1/goals')->json('data'))->keyBy('name');
    expect($goals['Notebook'])->toMatchArray(['unit_price_cents' => 450000, 'priority' => 1, 'link' => 'https://example.com/nb'])
        ->and($goals['Viagem'])->toMatchArray(['unit_price_cents' => null, 'link' => null]);

    // Another person: nothing of the first one, and their own products are not repeats of hers.
    [$other, $theirs] = owner($this);
    expect($theirs->get('/api/v1/investment-products')->json('data'))->toBe([]);
    $theirs->post('/api/v1/imports/sheet', $file, as_($other))->assertOk()->assertJsonPath('data.counts.products.imported', 2);
});

it('takes a sheet the way the person maps it, and refuses a broken mapping', function () {
    [$user, $browser] = owner($this);
    $file = ['file_name' => 'organizador.xlsx', 'content' => organizer(), 'mapping' => ['Investimentos' => ['kind' => 'ignore', 'columns' => []],
        'Aportes e saldos' => ['kind' => 'ignore', 'columns' => []], 'Quero comprar' => ['kind' => 'wishes', 'columns' => ['name' => 'Link', 'price' => null]]]];
    $sheets = collect($browser->post('/api/v1/imports/sheet/inspect', $file, as_($user))->assertOk()->json('data.sheets'))->keyBy('name');
    expect($sheets['Investimentos']['rows'])->toBe([])
        ->and(array_column($sheets['Quero comprar']['rows'], 'label'))->toBe(['https://example.com/nb', 'javascript:alert(1)']);

    $browser->post('/api/v1/imports/sheet/inspect', ['mapping' => ['Investimentos' => ['kind' => 'products', 'columns' => ['nope' => 'Produto']]]] + $file, as_($user))->assertUnprocessable();
    $browser->post('/api/v1/imports/sheet/inspect', ['mapping' => ['Investimentos' => ['kind' => 'drop']]] + $file, as_($user))->assertUnprocessable();
    $browser->post('/api/v1/imports/sheet/inspect', ['content' => base64_encode('not a zip')] + $file, as_($user))->assertUnprocessable();
});
