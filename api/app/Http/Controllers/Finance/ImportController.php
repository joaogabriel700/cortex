<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Imports\Importer;
use App\Modules\Finance\Imports\StatementFile;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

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
        $data = Fields::check($input, $this->rules());
        $account = $this->account($request, $data['account_id']);
        $result = ['columns' => [], 'mapping' => $data['mapping'], 'rows' => []];

        if ($data['source_format'] === 'csv') {
            $delimiter = $data['mapping']['delimiter'] ?? StatementFile::guessDelimiter($data['content']);
            [$result['columns'], $lines] = StatementFile::csvLines($data['content'], $delimiter);

            // The first call has no mapping: it only suggests one.
            if ($data['mapping'] === null) {
                $result['mapping'] = StatementFile::suggestMapping($result['columns'], $lines[0] ?? [], $delimiter);

                return response()->json(['data' => $result]);
            }
        }

        $rows = $this->importer->review($request->user()->id, $account, $data['source_format'], $this->read($data));
        $result['rows'] = array_map(fn (array $row) => array_diff_key($row, ['dedup_key' => 0, 'external_id' => 0]), $rows);

        return response()->json(['data' => $result]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = Fields::check($request->json()->all(), $this->rules() + [
            'id' => fn (mixed $v): ?string => is_string($v) && Str::isUuid($v, 7) ? null : 'uuid',
            'decisions' => fn (mixed $v): ?string => is_array($v)
                && array_filter($v, fn (mixed $choice) => ! in_array($choice, ['import', 'skip', 'match'], true)) === [] ? null : 'invalid',
        ]);
        $account = $this->account($request, $data['account_id']);
        [$batch, $created] = $this->importer->commit($request->user()->id, $account, $data, $this->read($data), $data['decisions']);

        return response()->json(['data' => $batch], $created ? 201 : 200);
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->importer->undo($request->user()->id, $id);

        return response()->noContent();
    }

    private function rules(): array
    {
        return [
            'source_format' => Values::oneOf(['csv', 'ofx']),
            'file_name' => Values::text(255),
            'account_id' => fn (mixed $v): ?string => is_string($v) && Str::isUuid($v) ? null : 'uuid',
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
        if ($data['source_format'] === 'csv' && $data['mapping'] === null) {
            throw Fields::failure([['mapping', 'required']]);
        }

        $rows = $data['source_format'] === 'ofx'
            ? StatementFile::ofx($data['content']) : StatementFile::csv($data['content'], $data['mapping']);

        return $rows !== [] ? $rows : throw Fields::failure([['content', 'invalid']]);
    }

    private function account(Request $request, string $id): object
    {
        return DB::table('accounts')->where('user_id', $request->user()->id)->where('id', $id)->whereNull('deleted_at')->first()
            ?? throw new ProblemException('invalid_reference', 422);
    }
}
