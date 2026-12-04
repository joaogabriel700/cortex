<?php

namespace App\Modules\Finance\Imports;

use App\Support\Http\Fields;
use DateTimeImmutable;

/**
 * Reads a bank statement, OFX or CSV. Amounts are signed integer cents: negative is money out.
 * No floating point. A line that cannot be read keeps an error code instead of a guess.
 */
class StatementFile
{
    public const MAX_ROWS = 2000;

    private const DATE_FORMATS = ['dd/mm/yyyy' => 'd/m/Y', 'yyyy-mm-dd' => 'Y-m-d', 'mm/dd/yyyy' => 'm/d/Y'];

    /** @return list<array{row_number: int, occurred_on: ?string, amount_cents: ?int, description: string, external_id: ?string, error: ?string}> */
    public static function ofx(string $content): array
    {
        // OFX 1 is SGML: values may have no closing tag.
        preg_match_all('~<STMTTRN>(.*?)(?=</STMTTRN>|<STMTTRN>|</BANKTRANLIST>|\z)~si', $content, $blocks);
        self::limit(count($blocks[1]));
        $rows = [];

        foreach ($blocks[1] as $index => $block) {
            $tag = function (string $name) use ($block): ?string {
                if (preg_match('~<'.$name.'>([^<\r\n]*)~i', $block, $found) !== 1) {
                    return null;
                }

                $value = trim(html_entity_decode($found[1], ENT_QUOTES | ENT_XML1, 'UTF-8'));

                return $value === '' ? null : $value;
            };
            $date = $tag('DTPOSTED');
            $amount = (string) $tag('TRNAMT');

            $rows[] = self::row(
                $index + 1,
                $date !== null && preg_match('/^\d{8}/', $date) === 1 ? self::date(substr($date, 0, 8), 'Ymd') : null,
                self::cents($amount, str_contains($amount, ',') ? ',' : '.'),
                $tag('MEMO') ?? $tag('NAME') ?? '',
                $tag('FITID'),
            );
        }

        return $rows;
    }

    /**
     * The first line holds the column names.
     *
     * @return array{0: list<string>, 1: list<list<string>>} names and lines
     */
    public static function csvLines(string $content, string $delimiter): array
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $content));
        rewind($stream);
        $lines = [];

        while (($line = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            if ($line !== [null] && trim(implode('', $line)) !== '') {
                $lines[] = array_map(fn ($cell) => trim((string) $cell), $line);
                self::limit(count($lines) - 1);
            }
        }

        fclose($stream);

        return [array_shift($lines) ?? [], $lines];
    }

    public static function guessDelimiter(string $content): string
    {
        $first = strtok($content, "\r\n") ?: '';
        $counts = array_map(fn (string $d) => substr_count($first, $d), [';' => ';', ',' => ',', "\t" => "\t"]);
        arsort($counts);

        return (string) array_key_first($counts);
    }

    /** What the column names and the first line suggest. The person confirms it on the screen. */
    public static function suggestMapping(array $names, array $first, string $delimiter): array
    {
        $find = function (string $pattern) use ($names): ?string {
            foreach ($names as $name) {
                if (preg_match($pattern, mb_strtolower($name)) === 1) {
                    return $name;
                }
            }

            return null;
        };
        $sample = fn (?string $name) => $name === null ? '' : ($first[array_search($name, $names, true)] ?? '');
        $date = $find('/^(data|date)/u');
        $amount = $find('/^(valor|amount|value|quantia)/u');

        return [
            'date' => $date ?? ($names[0] ?? ''),
            'amount' => $amount,
            'debit' => $amount === null ? $find('/d[ée]bito|debit|sa[íi]da/u') : null,
            'credit' => $amount === null ? $find('/cr[ée]dito|credit|entrada/u') : null,
            'description' => $find('/descri|hist[óo]rico|title|memo|lan[çc]amento/u') ?? ($names[1] ?? $names[0] ?? ''),
            'external_id' => $find('/^(id|identificador)/u'),
            'date_format' => preg_match('/^\d{4}-\d\d-\d\d/', $sample($date)) === 1 ? 'yyyy-mm-dd' : 'dd/mm/yyyy',
            'decimal_separator' => preg_match('/\.\d{1,2}\D*$/', $sample($amount)) === 1 ? '.' : ',',
            'delimiter' => $delimiter,
        ];
    }

    /** @return list<array<string, mixed>> */
    /** $table: names and lines already read (a spreadsheet). */
    public static function csv(string $content, array $mapping, ?array $table = null): array
    {
        [$names, $lines] = $table ?? self::csvLines($content, $mapping['delimiter']);
        $column = [];
        $errors = [];

        foreach (['date', 'amount', 'debit', 'credit', 'description', 'external_id'] as $field) {
            $name = $mapping[$field] ?? null;
            $column[$field] = $name === null ? null : array_search($name, $names, true);

            if ($column[$field] === false) {
                $errors[] = ["mapping.{$field}", 'invalid'];
            }
        }

        if ($column['date'] === null || $column['description'] === null
            || ($column['amount'] === null && $column['debit'] === null && $column['credit'] === null)) {
            $errors[] = ['mapping', 'required'];
        }

        if ($errors !== []) {
            throw Fields::failure($errors);
        }

        $rows = [];
        $decimal = $mapping['decimal_separator'];

        foreach ($lines as $index => $line) {
            $cell = fn (string $field) => $column[$field] === null ? '' : ($line[$column[$field]] ?? '');

            if ($column['amount'] !== null) {
                $cents = self::cents($cell('amount'), $decimal);
            } else {
                // Separate columns: the column gives the direction, whatever the sign says.
                $debit = $cell('debit') === '' ? 0 : self::cents($cell('debit'), $decimal);
                $credit = $cell('credit') === '' ? 0 : self::cents($cell('credit'), $decimal);
                $cents = $debit === null || $credit === null ? null : abs($credit) - abs($debit);
            }

            $rows[] = self::row(
                $index + 1,
                preg_match('/^\d{5}(\.\d+)?$/D', $cell('date')) === 1
                    // A spreadsheet date: days since 1899-12-30 (or 1904-01-01, 1462 days later).
                    ? self::date(date('Y-m-d', ((int) floor((float) $cell('date')) + (($table[2] ?? false) ? 1462 : 0)) * 86400 - 2209161600), 'Y-m-d')
                    : self::date(substr($cell('date'), 0, 10), self::DATE_FORMATS[$mapping['date_format']]),
                $cents,
                $cell('description'),
                $cell('external_id') === '' ? null : $cell('external_id'),
            );
        }

        return $rows;
    }

    /** "R$ -1.234,56", "(12.00)" or "12,5-" to cents; null when it is not clearly an amount. */
    public static function cents(string $text, string $decimal): ?int
    {
        $value = str_replace(['R$', ' ', "\u{00A0}", '+'], '', str_replace('−', '-', $text));
        $negative = false;

        if (preg_match('/^\((.*)\)$/', $value, $found) === 1) {
            [$negative, $value] = [true, $found[1]];
        }

        if (str_starts_with($value, '-') || str_ends_with($value, '-')) {
            [$negative, $value] = [true, trim($value, '-')];
        }

        $thousands = $decimal === ',' ? '\.' : ',';
        $mark = preg_quote($decimal, '/');

        if (preg_match('/^(\d{1,3}(?:'.$thousands.'\d{3})+|\d+)(?:'.$mark.'(\d{1,2}))?$/D', $value, $found) !== 1) {
            return null;
        }

        $whole = ltrim(preg_replace('/\D/', '', $found[1]), '0');

        if (strlen($whole) > 13) {
            return null;
        }

        $cents = (int) $whole * 100 + (int) str_pad($found[2] ?? '', 2, '0');

        return $negative ? -$cents : $cents;
    }

    private static function date(string $text, string $format): ?string
    {
        $date = DateTimeImmutable::createFromFormat('!'.$format, $text);
        // The parser rolls 31/02 over to March: only the same text counts.
        $same = $date !== false && ltrim($date->format($format), '0') === ltrim($text, '0');

        return $same && $date->format('Y') >= 1900 && $date->format('Y') <= 2200 ? $date->format('Y-m-d') : null;
    }

    private static function row(int $number, ?string $date, ?int $cents, string $description, ?string $externalId): array
    {
        $clean = fn (string $text, int $max) => mb_substr(str_replace("\0", '', mb_scrub($text, 'UTF-8')), 0, $max);

        return [
            'row_number' => $number, 'occurred_on' => $date, 'amount_cents' => $cents,
            'description' => $clean(trim($description), 200),
            'external_id' => $externalId === null ? null : $clean($externalId, 255),
            'error' => $date === null ? 'date' : ($cents === null || $cents === 0 ? 'amount' : null),
        ];
    }

    public static function limit(int $count): void
    {
        if ($count > self::MAX_ROWS) {
            throw Fields::failure([['content', 'max']]);
        }
    }
}
