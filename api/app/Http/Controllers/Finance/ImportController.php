<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Imports\Importer;
use App\Modules\Finance\Imports\SheetImport;
use App\Modules\Finance\Imports\StatementFile;
use App\Modules\Finance\Imports\Workbook;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Statement import in two steps, both with the file text: inspect shows the preview and writes
 * nothing; store writes the batch. The browser decodes the file to UTF-8.
 */
class ImportController extends Controller
{
    private const MAX_CONTENT = 2_000_000;

    public function __construct(private readonly Importer $importer) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->importer->latest($request->user()->id)]);
    }

    public function inspect(Request $request): JsonResponse
    {
        $input = $request->json()->all();
        $data = $this->spreadsheet(Fields::check($input, $this->rules($input)));
        $account = $this->target($request, $data);
        $result = ['columns' => [], 'mapping' => $data['mapping'], 'rows' => []];

        if ($data['source_format'] !== 'ofx') {
            $delimiter = $data['mapping']['delimiter'] ?? ($data['source_format'] === 'xlsx' ? ',' : StatementFile::guessDelimiter($data['content']));
            [$result['columns'], $lines] = $data['source_format'] === 'xlsx'
                ? Workbook::lines($this->bytes($data)) : StatementFile::csvLines($data['content'], $delimiter);

            // The first call has no mapping: it only suggests one.
            if ($data['mapping'] === null) {
                $result['mapping'] = $this->spreadsheet(['mapping' => StatementFile::suggestMapping($result['columns'], $lines[0] ?? [], $delimiter)] + $data)['mapping'];

                return response()->json(['data' => $result]);
            }
        }

        $rows = $this->read($data);

        if (array_key_exists('card_id', $data)) {
            // Banks disagree on the sign of a card statement: suggest by what most lines say.
            $amounts = array_filter(array_column($rows, 'amount_cents'));
            $data['positive_is_purchase'] ??= 2 * count(array_filter($amounts, fn (int $cents) => $cents > 0)) > count($amounts);
            $result['positive_is_purchase'] = $data['positive_is_purchase'];
        }

        $rows = $this->importer->review($request->user()->id, $account, $data['source_format'], $this->signed($data, $rows), $data['invoice_month'] ?? null);
        $result['rows'] = array_map(fn (array $row) => array_diff_key($row, ['dedup_key' => 0, 'external_id' => 0]), $rows);

        return response()->json(['data' => $result]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->json()->all();
        $data = Fields::check($input, $this->rules($input) + [
            'id' => fn (mixed $v): ?string => is_string($v) && Str::isUuid($v, 7) ? null : 'uuid',
            'decisions' => fn (mixed $v): ?string => is_array($v)
                && array_filter($v, fn (mixed $choice) => ! in_array($choice, ['import', 'skip', 'match'], true)) === [] ? null : 'invalid',
        ]);
        $data = $this->spreadsheet($data);
        $account = $this->target($request, $data);

        if (array_key_exists('card_id', $data) && $data['positive_is_purchase'] === null) {
            throw Fields::failure([['positive_is_purchase', 'required']]);
        }

        // Charges on a paid invoice need the person's confirmation (409 paid_invoice_change).
        [$batch, $created] = $this->importer->commit($request->user()->id, $account, $data, $this->signed($data, $this->read($data)),
            $data['decisions'], $data['invoice_month'] ?? null, $request->query('confirm_paid') === '1');

        return response()->json(['data' => $batch], $created ? 201 : 200);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->importer->undo($request->user()->id, $id, $request->query('confirm_paid') === '1')]);
    }

    /** The destination is an account or, when card_id is sent, a card invoice. */
    private function rules(array $input): array
    {
        $uuid = fn (mixed $v): ?string => is_string($v) && Str::isUuid($v) ? null : 'uuid';
        $target = ! array_key_exists('card_id', $input) ? ['account_id' => $uuid] : [
            'card_id' => $uuid,
            'invoice_month' => fn (mixed $v): ?string => is_string($v) && preg_match('/^(19|2[01])\d\d-(0[1-9]|1[0-2])-01$/D', $v) === 1 ? null : 'date',
            'positive_is_purchase' => fn (mixed $v): ?string => $v === null || is_bool($v) ? null : 'boolean',
        ];

        return $target + [
            'source_format' => Values::oneOf(['csv', 'ofx', 'xlsx']),
            'file_name' => Values::text(255),
            'content' => fn (mixed $v): ?string => is_string($v) && $v !== '' && strlen($v) <= self::MAX_CONTENT ? null : 'invalid',
            'mapping' => function (mixed $v): ?string {
                if ($v === null) {
                    return null;
                }

                $names = ['date', 'amount', 'debit', 'credit', 'description', 'external_id'];
                $valid = is_array($v)
                    && array_diff(array_keys($v), [...$names, 'date_format', 'decimal_separator', 'delimiter']) === []
                    && array_filter(array_intersect_key($v, array_flip($names)), fn ($name) => $name !== null && (! is_string($name) || strlen($name) > 200)) === []
                    && in_array($v['date_format'] ?? null, ['dd/mm/yyyy', 'yyyy-mm-dd', 'mm/dd/yyyy'], true)
                    && in_array($v['decimal_separator'] ?? null, [',', '.'], true)
                    && in_array($v['delimiter'] ?? null, [',', ';', "\t"], true);

                return $valid ? null : 'invalid';
            },
        ];
    }

    private function read(array $data): array
    {
        if ($data['source_format'] !== 'ofx' && $data['mapping'] === null) {
            throw Fields::failure([['mapping', 'required']]);
        }

        $rows = $data['source_format'] === 'ofx'
            ? StatementFile::ofx($data['content'])
            : StatementFile::csv($data['content'], $data['mapping'], $data['source_format'] === 'xlsx' ? Workbook::lines($this->bytes($data)) : null);

        return $rows !== [] ? $rows : throw Fields::failure([['content', 'invalid']]);
    }

    /** A spreadsheet keeps numbers with "." whatever the mapping says: "1.234" is never one thousand. */
    private function spreadsheet(array $data): array
    {
        if ($data['source_format'] === 'xlsx' && $data['mapping'] !== null) {
            $data['mapping']['decimal_separator'] = '.';
        }

        return $data;
    }

    /** An .xlsx file travels as base64. */
    private function bytes(array $data): string
    {
        $bytes = base64_decode($data['content'], true);

        return $bytes !== false && str_starts_with($bytes, "PK") ? $bytes : throw Fields::failure([['content', 'invalid']]);
    }

    private function target(Request $request, array $data): object
    {
        [$table, $id] = array_key_exists('card_id', $data) ? ['credit_cards', $data['card_id']] : ['accounts', $data['account_id']];

        return DB::table($table)->where('user_id', $request->user()->id)->where('id', $id)->whereNull('deleted_at')->first()
            ?? throw new ProblemException('invalid_reference', 422);
    }

    /** Turns card lines into the account convention: a charge is negative. */
    private function signed(array $data, array $rows): array
    {
        if (($data['positive_is_purchase'] ?? false) !== true) {
            return $rows;
        }

        return array_map(fn (array $row) => ['amount_cents' => $row['amount_cents'] === null ? null : -$row['amount_cents']] + $row, $rows);
    }

    /** The user's own workbook: investments, contributions and things to buy (preview only). */
    public function inspectSheet(Request $request, SheetImport $sheets): JsonResponse
    {
        [$bytes, $mapping] = $this->sheetInput($request);

        return response()->json(['data' => ['sheets' => $sheets->review($request->user()->id, $bytes, $mapping)]]);
    }

    public function storeSheet(Request $request, SheetImport $sheets): JsonResponse
    {
        [$bytes, $mapping] = $this->sheetInput($request);

        return response()->json(['data' => ['counts' => $sheets->commit($request->user()->id, $bytes, $mapping)]]);
    }

    /** @return array{0: string, 1: ?array} */
    private function sheetInput(Request $request): array
    {
        $data = Fields::check($request->json()->all(), [
            'file_name' => Values::text(255),
            'content' => fn (mixed $v): ?string => is_string($v) && $v !== '' && strlen($v) <= self::MAX_CONTENT ? null : 'invalid',
            'mapping' => SheetImport::mappingRule(),
        ]);

        return [$this->bytes($data), $data['mapping']];
    }
}
