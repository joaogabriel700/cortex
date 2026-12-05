<?php

namespace App\Modules\Finance\Imports;

use App\Modules\Finance\Goals\GoalWriter;
use App\Modules\Finance\Investments\ProductWriter;
use App\Modules\Finance\Ledger\TransactionWriter;
use App\Support\Http\Fields;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The user's own workbook (decision 5, "planilha atual"): sheets of investments, of contributions
 * and of things to buy become investment products, contributions or redemptions, and goals.
 * Each sheet is recognized by its name and columns; the person can change both. Nothing is
 * written twice: a product or goal with the same name, or the same contribution, is a repeat.
 */
class SheetImport
{
    public const KINDS = ['products', 'contributions', 'wishes', 'ignore'];

    /** Fields of each kind, and the header words that suggest them. Required fields first. */
    public const FIELDS = [
        'products' => ['name' => 'produto|nome|ativo|investimento|aplica', 'opening' => 'saldo inicial|valor inicial|inicial|saldo', 'date' => 'data|inicio', 'goal' => 'meta|objetivo|alvo'],
        'contributions' => ['date' => 'data|dia', 'product' => 'produto|ativo|investimento|aplica', 'amount' => 'valor|aporte|quantia|montante', 'type' => 'tipo|movimenta|opera'],
        'wishes' => ['name' => 'item|produto|nome|desejo|o que|descri', 'price' => 'preco|valor|custo', 'link' => 'link|url|site', 'priority' => 'prioridade'],
    ];

    private const REQUIRED = ['products' => ['name'], 'contributions' => ['date', 'product', 'amount'], 'wishes' => ['name']];

    public function __construct(
        private readonly ProductWriter $products,
        private readonly TransactionWriter $transactions,
        private readonly GoalWriter $goals,
    ) {}

    public static function mappingRule(): \Closure
    {
        return function (mixed $v): ?string {
            if ($v === null) {
                return null;
            }

            if (! is_array($v) || count($v) > Workbook::MAX_SHEETS) {
                return 'invalid';
            }

            foreach ($v as $sheet => $choice) {
                $kind = is_array($choice) ? ($choice['kind'] ?? null) : null;

                if (! is_string($sheet) || ! in_array($kind, self::KINDS, true) || ! is_array($choice['columns'] ?? [])
                    || array_diff(array_keys($choice), ['kind', 'columns']) !== []
                    || array_diff(array_keys($choice['columns'] ?? []), array_keys(self::FIELDS[$kind] ?? [])) !== []
                    || array_filter($choice['columns'] ?? [], fn ($name) => $name !== null && (! is_string($name) || mb_strlen($name) > 200)) !== []) {
                    return 'invalid';
                }
            }

            return null;
        };
    }

    /** Preview: what each sheet is taken as, and what each line would become. */
    public function review(string $userId, string $bytes, ?array $mapping): array
    {
        [$sheets, $from1904] = Workbook::sheets($bytes);
        StatementFile::limit(array_sum(array_map(fn (array $sheet) => count($sheet['lines']), $sheets)));
        $plain = [];

        foreach ($sheets as $sheet) {
            $choice = $mapping[$sheet['name']] ?? null;
            $kind = $choice['kind'] ?? self::guessKind($sheet['name'], $sheet['names']);
            $columns = $kind === 'ignore' ? [] : ($choice !== null ? self::complete($kind, $choice['columns'] ?? []) : self::guessColumns($kind, $sheet['names']));
            $plain[] = ['name' => $sheet['name'], 'kind' => $kind, 'columns' => $sheet['names'], 'mapping' => $columns, 'lines' => $sheet['lines']];
        }

        // Products first: contributions point at them by name, also at the new ones of this file.
        $known = DB::table('investment_products')->where('user_id', $userId)->whereNull('deleted_at')->get(['id', 'name']);
        $productIds = [];

        foreach ($known as $product) {
            $productIds[self::key($product->name)] ??= $product->id;
        }

        $goalNames = array_flip(DB::table('goals')->where('user_id', $userId)->whereNull('deleted_at')->pluck('name')->map(self::key(...))->all());
        $hash = hash('sha256', $bytes);
        $result = [];
        $order = array_flip(['products', 'wishes', 'contributions', 'ignore']);
        uasort($plain, fn (array $a, array $b) => $order[$a['kind']] <=> $order[$b['kind']]);
        $seen = [];

        foreach ($plain as $index => $sheet) {
            $rows = [];
            $cell = fn (array $line, string $field) => ($i = array_search($sheet['mapping'][$field] ?? null, $sheet['columns'], true)) === false ? '' : trim($line[$i] ?? '');
            $missing = $sheet['kind'] === 'ignore' ? [] : array_filter(self::REQUIRED[$sheet['kind']], fn (string $f) => ($sheet['mapping'][$f] ?? null) === null);

            foreach ($missing === [] && $sheet['kind'] !== 'ignore' ? $sheet['lines'] : [] as $number => $line) {
                $id = self::id("{$userId}|{$hash}|{$sheet['name']}|{$number}");
                $row = ['row_number' => $number + 2, 'id' => $id, 'status' => 'new', 'error' => null];

                if ($sheet['kind'] === 'products') {
                    $name = mb_substr($cell($line, 'name'), 0, 80);
                    $opening = $cell($line, 'opening') === '' ? 0 : self::cents($cell($line, 'opening'));
                    $goal = $cell($line, 'goal') === '' ? null : self::cents($cell($line, 'goal'));
                    $date = $cell($line, 'date') === '' ? null : self::date($cell($line, 'date'), $from1904);
                    $row += ['label' => $name, 'amount_cents' => $opening, 'date' => $date, 'goal_cents' => $goal];
                    $row['error'] = match (true) {
                        $name === '' => 'name',
                        $opening === null || $opening < 0 || ($goal !== null && $goal < 1) => 'amount',
                        ($cell($line, 'date') !== '' && $date === null) || ($opening > 0 && $date === null) => 'date',
                        default => null,
                    };

                    if ($row['error'] === null) {
                        if (isset($productIds[self::key($name)])) {
                            $row['status'] = 'duplicate';
                        } else {
                            $productIds[self::key($name)] = $id;
                        }
                    }
                } elseif ($sheet['kind'] === 'wishes') {
                    $name = mb_substr($cell($line, 'name'), 0, 120);
                    $price = $cell($line, 'price') === '' ? null : self::cents($cell($line, 'price'));
                    $link = $cell($line, 'link');
                    $row += ['label' => $name, 'amount_cents' => $price, 'link' => preg_match('~^https?://\S{1,490}$~iD', $link) === 1 ? $link : null,
                        'priority' => self::priority($cell($line, 'priority'))];
                    $row['error'] = $name === '' ? 'name' : (($price !== null && $price < 1) || ($cell($line, 'price') !== '' && $price === null) ? 'amount' : null);

                    if ($row['error'] === null && isset($goalNames[self::key($name)])) {
                        $row['status'] = 'duplicate';
                    } elseif ($row['error'] === null) {
                        $goalNames[self::key($name)] = true;
                    }
                } else {
                    $signed = self::cents($cell($line, 'amount'));
                    $date = self::date($cell($line, 'date'), $from1904);
                    $product = $productIds[self::key($cell($line, 'product'))] ?? null;
                    $out = ($signed !== null && $signed < 0) || preg_match('/resg|saque|retir|venda/', self::key($cell($line, 'type'))) === 1;
                    $row += ['label' => $cell($line, 'product'), 'amount_cents' => $signed === null ? null : abs($signed), 'date' => $date,
                        'direction' => $out ? 'investment_out' : 'investment_in', 'product_id' => $product];
                    $row['error'] = match (true) {
                        $date === null => 'date',
                        $signed === null || $signed === 0 => 'amount',
                        $product === null => 'product',
                        default => null,
                    };

                    if ($row['error'] === null) {
                        // Identical lines are separate contributions: the n-th one repeats only if n already exist.
                        $same = "{$product}|{$date}|{$row['direction']}|{$row['amount_cents']}";
                        $seen[$same] = ($seen[$same] ?? 0) + 1;
                        $existing = DB::table('transactions')->where('user_id', $userId)->whereNull('deleted_at')->where('investment_product_id', $product)
                            ->where('occurred_on', $date)->where('kind', $row['direction'])->where('amount_cents', $row['amount_cents'])->count();
                        $row['status'] = $seen[$same] <= $existing ? 'duplicate' : 'new';
                    }
                }

                $row['status'] = $row['error'] !== null ? 'error' : $row['status'];
                $rows[] = $row;
            }

            $result[$index] = ['name' => $sheet['name'], 'kind' => $sheet['kind'], 'columns' => $sheet['columns'], 'mapping' => $sheet['mapping'],
                'missing' => array_values($missing), 'rows' => $rows];
        }

        ksort($result);

        return array_values($result);
    }

    /** Writes the new lines. A retry of the same file gives the same ids, so nothing doubles. */
    public function commit(string $userId, string $bytes, ?array $mapping): array
    {
        $sheets = $this->review($userId, $bytes, $mapping);
        $currency = DB::table('users')->where('id', $userId)->value('default_currency');
        $counts = array_fill_keys(['products', 'contributions', 'wishes'], ['imported' => 0, 'duplicate' => 0, 'error' => 0]);
        $order = array_flip(['products', 'wishes', 'contributions', 'ignore']);
        usort($sheets, fn (array $a, array $b) => $order[$a['kind']] <=> $order[$b['kind']]);

        DB::transaction(function () use ($userId, $sheets, $currency, &$counts): void {
            foreach ($sheets as $sheet) {
                foreach ($sheet['rows'] as $row) {
                    $kind = $sheet['kind'];

                    if ($row['status'] !== 'new') {
                        $counts[$kind][$row['status']]++;

                        continue;
                    }

                    match ($kind) {
                        'products' => $this->products->create($userId, [
                            'id' => $row['id'], 'name' => $row['label'], 'institution' => null, 'type' => 'other', 'currency' => $currency,
                            'opening_balance_cents' => $row['amount_cents'], 'opening_date' => $row['date'], 'goal_amount_cents' => $row['goal_cents'],
                            'goal_target_date' => null, 'archived_at' => null,
                        ]),
                        'wishes' => $this->goals->create($userId, [
                            'id' => $row['id'], 'name' => $row['label'], 'unit_price_cents' => $row['amount_cents'], 'quantity' => 1, 'saved_cents' => 0,
                            'currency' => $currency, 'priority' => $row['priority'], 'link' => $row['link'], 'target_date' => null, 'purchased_at' => null,
                            'account_id' => null, 'investment_product_id' => null, 'task_ids' => [], 'course_ids' => [],
                        ]),
                        default => $this->transactions->create($userId, [
                            'id' => $row['id'], 'kind' => $row['direction'], 'occurred_on' => $row['date'], 'amount_cents' => $row['amount_cents'],
                            'description' => mb_substr('Planilha: '.$row['label'], 0, 200), 'notes' => null, 'account_id' => null, 'counter_account_id' => null,
                            'counter_amount_cents' => null, 'category_id' => null, 'card_invoice_id' => null, 'investment_product_id' => $row['product_id'],
                            'recurrence_occurrence_id' => null, 'plan_item_id' => null,
                        ]),
                    };
                    $counts[$kind]['imported']++;
                }
            }
        });

        return $counts;
    }

    public static function guessKind(string $sheet, array $names): string
    {
        $name = self::key($sheet);
        $headers = self::key(implode(' ', $names));

        return match (true) {
            preg_match('/quero comprar|desejo|compras|wishlist/', $name) === 1 => 'wishes',
            preg_match('/aporte|resgate|movimenta/', $name) === 1 => 'contributions',
            preg_match('/invest/', $name) === 1 && preg_match('/aporte|valor/', $headers) === 1 && preg_match('/data/', $headers) === 1
                && preg_match('/saldo inicial|meta/', $headers) !== 1 => 'contributions',
            preg_match('/invest/', $name) === 1 => 'products',
            default => 'ignore',
        };
    }

    /** @return array<string, ?string> */
    public static function guessColumns(string $kind, array $names): array
    {
        $taken = [];
        $mapping = [];

        foreach (self::FIELDS[$kind] ?? [] as $field => $pattern) {
            $mapping[$field] = null;

            foreach ($names as $name) {
                if (! in_array($name, $taken, true) && $name !== '' && preg_match("/{$pattern}/", self::key($name)) === 1) {
                    $mapping[$field] = $taken[] = $name;
                    break;
                }
            }
        }

        return $mapping;
    }

    private static function complete(string $kind, array $columns): array
    {
        return array_map(fn (string $field) => $columns[$field] ?? null, array_combine(array_keys(self::FIELDS[$kind]), array_keys(self::FIELDS[$kind])));
    }

    /** The same line of the same file always gets the same id, shaped as the UUIDv7 the writers take. */
    private static function id(string $seed): string
    {
        $hex = hash('sha256', 'sheet-import|'.$seed);
        $hex = substr($hex, 0, 12).'7'.substr($hex, 13, 3).dechex(8 + hexdec($hex[16]) % 4).substr($hex, 17, 15);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    /** Lower case, no accents, single spaces: how names are compared. */
    public static function key(string $text): string
    {
        $text = strtr(mb_strtolower(trim($text)), ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'ê' => 'e', 'è' => 'e',
            'í' => 'i', 'ì' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ò' => 'o', 'ö' => 'o', 'ú' => 'u', 'ü' => 'u', 'ù' => 'u', 'ç' => 'c', 'ñ' => 'n']);

        return preg_replace('/\s+/u', ' ', $text) ?? '';
    }

    /** A stored number ("1234.5") or text ("R$ 1.234,56"). */
    private static function cents(string $text): ?int
    {
        if (preg_match('/^-?\d+(\.\d{1,2})?$/D', $text) === 1) {
            return StatementFile::cents($text, '.');
        }

        return StatementFile::cents($text, ',') ?? StatementFile::cents($text, '.');
    }

    private static function date(string $text, bool $from1904): ?string
    {
        if (preg_match('/^\d{5}(\.\d+)?$/D', $text) === 1) {
            $text = date('Y-m-d', ((int) floor((float) $text) + ($from1904 ? 1462 : 0)) * 86400 - 2209161600);
        }

        foreach (['Y-m-d', 'd/m/Y', 'd/m/y', 'd-m-Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, substr($text, 0, 10));

            if ($date !== false && $date->format($format) === substr($text, 0, 10) && $date->format('Y') >= 1900 && $date->format('Y') <= 2200) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    private static function priority(string $text): int
    {
        $key = self::key($text);

        return match (true) {
            in_array($key, ['1', 'alta', 'high'], true) => 1,
            in_array($key, ['3', 'baixa', 'low'], true) => 3,
            default => 2,
        };
    }
}
