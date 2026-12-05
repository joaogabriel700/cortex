<?php

namespace App\Modules\Finance\Imports;

use App\Support\Http\Fields;
use XMLReader;
use ZipArchive;

/**
 * Reads the first sheet of an .xlsx file as a table of text, like a CSV. Only stored values are
 * read: formulas are never evaluated (their last saved result is used) and macros never run.
 * The XML is read without network and without entity expansion, and every part has a size cap.
 */
class Workbook
{
    /** Uncompressed size of one part of the file. Stops a small file that unpacks into gigabytes. */
    private const MAX_PART = 20_000_000;

    /** Most sheets read from one workbook. */
    public const MAX_SHEETS = 20;

    /** @return array{0: list<string>, 1: list<list<string>>, 2: bool} column names, lines and whether dates count from 1904, of the first sheet */
    public static function lines(string $bytes): array
    {
        [$sheets, $from1904] = self::sheets($bytes, onlyFirst: true);

        return [$sheets[0]['names'] ?? [], $sheets[0]['lines'] ?? [], $from1904];
    }

    /**
     * Every sheet, in the order of the workbook: its name, the first line as column names and the
     * other lines. Only stored values; formulas are never evaluated.
     *
     * @return array{0: list<array{name: string, names: list<string>, lines: list<list<string>>}>, 1: bool}
     */
    public static function sheets(string $bytes, bool $onlyFirst = false): array
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $sheets = [];

        try {
            file_put_contents($path, $bytes);
            $zip = new ZipArchive;

            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                throw Fields::failure([['content', 'invalid']]);
            }

            try {
                $shared = self::sharedStrings(self::part($zip, 'xl/sharedStrings.xml', optional: true));
                $book = self::part($zip, 'xl/workbook.xml');
                // Old Mac workbooks count dates from 1904-01-01 instead of 1899-12-30.
                $from1904 = preg_match('/<(?:\w+:)?workbookPr\b[^>]*\bdate1904="(?:1|true)"/', $book) === 1;

                foreach (self::sheetParts($zip, $book) as [$name, $part]) {
                    $rows = self::sheet(self::part($zip, $part), $shared);
                    $rows = array_values(array_filter($rows, fn (array $row) => trim(implode('', $row)) !== ''));
                    $width = $rows === [] ? 0 : max(array_map('count', $rows));
                    $rows = array_map(fn (array $row) => array_map(fn (int $i) => trim($row[$i] ?? ''), range(0, max(0, $width - 1))), $rows);
                    $sheets[] = ['name' => $name, 'names' => array_shift($rows) ?? [], 'lines' => $rows];

                    if ($onlyFirst || count($sheets) >= self::MAX_SHEETS) {
                        break;
                    }
                }
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($path);
        }

        return [$sheets, $from1904];
    }

    private static function part(ZipArchive $zip, string $name, bool $optional = false): string
    {
        $stat = $zip->statName($name);

        if ($stat === false) {
            return $optional ? '' : throw Fields::failure([['content', 'invalid']]);
        }

        if ($stat['size'] > self::MAX_PART) {
            throw Fields::failure([['content', 'max']]);
        }

        return (string) $zip->getFromName($name);
    }

    /**
     * Name and part of each sheet, through its relationship. Only parts inside the package.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function sheetParts(ZipArchive $zip, string $book): array
    {
        $workbook = self::reader($book);
        $ids = [];

        while ($workbook->read()) {
            if ($workbook->nodeType === XMLReader::ELEMENT && $workbook->localName === 'sheet') {
                $ids[] = [
                    mb_substr((string) $workbook->getAttribute('name'), 0, 100),
                    $workbook->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships'),
                ];
            }
        }

        $rels = self::reader(self::part($zip, 'xl/_rels/workbook.xml.rels', optional: true) ?: '<r/>');
        $targets = [];

        while ($rels->read()) {
            if ($rels->nodeType === XMLReader::ELEMENT && $rels->localName === 'Relationship') {
                $target = ltrim((string) $rels->getAttribute('Target'), '/');

                if (preg_match('~^(xl/)?worksheets/[A-Za-z0-9_]+\.xml$~', $target) === 1) {
                    $targets[(string) $rels->getAttribute('Id')] = str_starts_with($target, 'xl/') ? $target : "xl/{$target}";
                }
            }
        }

        $parts = [];

        foreach ($ids as $index => [$name, $id]) {
            $part = $targets[$id] ?? ($index === 0 ? 'xl/worksheets/sheet1.xml' : null);

            if ($part !== null) {
                $parts[] = [$name === '' ? 'Sheet'.($index + 1) : $name, $part];
            }
        }

        return $parts ?: [['Sheet1', 'xl/worksheets/sheet1.xml']];
    }

    /** @return list<string> */
    private static function sharedStrings(string $xml): array
    {
        if ($xml === '') {
            return [];
        }

        $reader = self::reader($xml);
        $strings = [];
        $current = null;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                $current = '';
            } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 't' && $current !== null) {
                $current .= $reader->readString();
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'si') {
                $strings[] = $current;
                $current = null;
            }
        }

        return $strings;
    }

    /** @return list<array<int, string>> */
    private static function sheet(string $xml, array $shared): array
    {
        $reader = self::reader($xml);
        $rows = [];
        $row = null;
        $cell = null;

        while ($reader->read()) {
            $open = $reader->nodeType === XMLReader::ELEMENT;
            $close = $reader->nodeType === XMLReader::END_ELEMENT;

            if ($open && $reader->localName === 'row') {
                $row = [];

                if ($reader->isEmptyElement) {
                    $rows[] = $row;
                    $row = null;
                }
            } elseif ($open && $reader->localName === 'c' && $row !== null) {
                $cell = ['col' => self::column((string) $reader->getAttribute('r'), count($row)), 'type' => (string) $reader->getAttribute('t'), 'value' => ''];

                if ($reader->isEmptyElement) {
                    $cell = null;
                }
            } elseif ($open && $cell !== null && ($reader->localName === 'v' || ($reader->localName === 't' && $cell['type'] === 'inlineStr'))) {
                // <f> (the formula) is skipped: only the saved result counts.
                $cell['value'] .= $reader->readString();
            } elseif ($close && $reader->localName === 'c' && $cell !== null) {
                $row[$cell['col']] = match ($cell['type']) {
                    's' => $shared[(int) $cell['value']] ?? '',
                    'e' => '',
                    // A number is stored with "." and up to 17 digits: rounded to cents, always with ".".
                    'n', '' => is_numeric($cell['value']) && preg_match('/[.eE]/', $cell['value']) === 1
                        ? number_format(round((float) $cell['value'], 2), 2, '.', '') : $cell['value'],
                    default => $cell['value'],
                };
                $cell = null;
            } elseif ($close && $reader->localName === 'row' && $row !== null) {
                $rows[] = $row;
                $row = null;
                StatementFile::limit(count($rows) - 1);
            }
        }

        return $rows;
    }

    /** "C7" is column 2. Without a reference, the next one. */
    private static function column(string $reference, int $next): int
    {
        if (preg_match('/^([A-Z]{1,3})\d*$/', $reference, $found) !== 1) {
            return $next;
        }

        $index = 0;

        foreach (str_split($found[1]) as $letter) {
            $index = $index * 26 + ord($letter) - 64;
        }

        return min($index - 1, 200);
    }

    private static function reader(string $xml): XMLReader
    {
        $reader = XMLReader::XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT);

        return $reader ?: throw Fields::failure([['content', 'invalid']]);
    }
}
