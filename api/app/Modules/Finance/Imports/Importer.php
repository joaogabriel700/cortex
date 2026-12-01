<?php

namespace App\Modules\Finance\Imports;

use App\Modules\Finance\Cards\CardPurchaseWriter;
use App\Modules\Finance\Ledger\TransactionWriter;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Import into an account or a card invoice (financas.md §6). On a card, amounts keep the account
 * convention (negative is a charge, positive a credit) and each line goes to the invoice chosen
 * for the file. Each line has a key made of its content, so reading
 * the same or an overlapping file again never repeats it, even after its transaction was
 * deleted. Needs the tenant transaction of the user.
 */
class Importer
{
    /** Statuses that hold the key of a line. */
    private const HOLDING = ['imported', 'matched', 'purged'];

    /** "2/10", "parc 03 de 12": one line of an installment purchase. */
    private const INSTALLMENT = '~(?<![\d/])\d{1,2}\s*(?:/|\bde\b)\s*\d{1,2}(?![\d/])~u';

    public function __construct(private readonly TransactionWriter $transactions, private readonly CardPurchaseWriter $purchases) {}

    /**
     * Marks each line as new, duplicate, probable_duplicate, possible_match or error. Writes nothing.
     *
     * @return list<array<string, mixed>>
     */
    public function review(string $userId, object $account, string $format, array $rows, ?string $invoiceMonth = null): array
    {
        $card = $invoiceMonth !== null;
        $column = $card ? 'card_id' : 'account_id';
        $seen = [];

        foreach ($rows as &$row) {
            // Two equal lines in one file are two entries: the ordinal tells them apart.
            $base = $row['error'] !== null ? "error|{$row['row_number']}" : implode('|', $row['external_id'] !== null
                // Banks reuse their ids, so date and amount go too.
                ? [$format, 'id', $row['external_id'], $row['occurred_on'], $row['amount_cents']]
                : [$format, $row['occurred_on'], $row['amount_cents'], mb_strtolower(preg_replace('/\s+/u', ' ', $row['description']))]);
            $seen[$base] = ($seen[$base] ?? 0) + 1;
            $marked = $card && preg_match(self::INSTALLMENT, $row['description']) === 1;
            // Banks may repeat the id on every installment: the description tells them apart.
            $row['dedup_key'] = hash('sha256', "{$base}|{$seen[$base]}".($marked && $row['external_id'] !== null ? "|{$row['description']}" : ''));
            $row['installment'] = $marked;

            if ($card) {
                // The same line on another invoice is another key, but it is warned about.
                $row['dedup_key'] .= ':'.substr(str_replace('-', '', $invoiceMonth), 0, 6);
            }
        }
        unset($row);

        $otherMonths = ! $card ? collect() : DB::table('import_rows')->where('user_id', $userId)->where('card_id', $account->id)
            ->whereIn('status', self::HOLDING)->whereNull('deleted_at')
            ->whereIn(DB::raw('left(dedup_key, 64)'), array_map(fn (array $row) => substr($row['dedup_key'], 0, 64), $rows))
            ->selectRaw('left(dedup_key, 64) as line')->pluck('line')->flip();
        $known = DB::table('import_rows')->where('user_id', $userId)->where($column, $account->id)
            ->whereIn('status', self::HOLDING)->whereNull('deleted_at')
            ->whereIn('dedup_key', array_column($rows, 'dedup_key'))->pluck('dedup_key')->flip();
        $candidates = $card ? $this->cardCandidates($userId, $account->id, $rows, $invoiceMonth) : $this->candidates($userId, $account->id, $rows);
        $elsewhere = $this->fromOtherFormats($userId, $column, $account->id, $format, $rows, $invoiceMonth);

        $mirrored = $card ? $this->mirrored($userId, $account->id, $rows) : [];

        return array_map(function (array $row) use ($known, $otherMonths, &$candidates, &$elsewhere, &$mirrored, $account, $card) {
            $row['status'] = match (true) {
                $row['error'] !== null => 'error',
                $known->has($row['dedup_key']) => 'duplicate',
                default => 'new',
            };
            $row['match'] = null;
            $same = "{$row['occurred_on']}|{$row['amount_cents']}";

            // Already read from a file of the other format: left out unless the person asks.
            if ($row['status'] === 'new' && ($elsewhere[$same] ?? 0) > 0) {
                $elsewhere[$same]--;
                $row['status'] = 'probable_duplicate';
            }

            if ($row['status'] === 'new' && $otherMonths->has(substr($row['dedup_key'], 0, 64))) {
                $row['status'] = 'probable_duplicate';
            }

            // The same line with the opposite sign was read before: the file is probably being
            // read the other way round. Left out unless the person asks.
            $row['inverted'] = false;
            $opposite = self::line($row['occurred_on'], -(int) $row['amount_cents'], $row['description']);

            if (in_array($row['status'], ['new', 'probable_duplicate'], true) && ($mirrored[$opposite] ?? 0) > 0) {
                $mirrored[$opposite]--;
                $row['status'] = 'probable_duplicate';
                $row['inverted'] = true;
            }

            // Typed by hand before: same amount and direction, at most 3 days apart. The closest one.
            if ($row['status'] === 'new') {
                $day = CarbonImmutable::parse($row['occurred_on'], 'UTC');
                $best = null;

                foreach ($candidates[$row['amount_cents']] ?? [] as $index => $entry) {
                    $distance = abs((int) $day->diffInDays(CarbonImmutable::parse($entry->occurred_on, 'UTC')));

                    // An installment already generated on this invoice matches whatever its date.
                    if (($distance <= 3 || ($entry->same_invoice ?? false)) && ($best === null || $distance < $best[0])) {
                        $best = [$distance, $index, $entry];
                    }
                }

                if ($best !== null) {
                    unset($candidates[$row['amount_cents']][$best[1]]);
                    $row['status'] = 'possible_match';
                    $row['match'] = [
                        'transaction_id' => $best[2]->transaction_id, 'occurred_on' => $best[2]->occurred_on,
                        'description' => $best[2]->description,
                    ];
                }
            }

            // Entries before the start of the account do not change its balance.
            $row['before_opening'] = ! $card && $row['occurred_on'] !== null && $row['occurred_on'] < $account->opening_date;
            // On a card, a credit may be the payment of the invoice: it only enters if the person asks.
            $row['credit'] = $card && $row['amount_cents'] > 0;

            return $row;
        }, $rows);
    }

    private static function line(?string $date, int $cents, string $description): string
    {
        return "{$date}|{$cents}|".mb_strtolower(preg_replace('/\s+/u', ' ', $description));
    }

    /**
     * Lines already read for the card, the ignored ones too: an ignored payment read with the
     * other sign would come in as a charge.
     *
     * @return array<string, int> how many of each line
     */
    private function mirrored(string $userId, string $cardId, array $rows): array
    {
        return DB::table('import_rows')->where('user_id', $userId)->where('card_id', $cardId)
            ->whereIn('status', [...self::HOLDING, 'ignored'])->whereNull('deleted_at')
            ->whereIn('occurred_on', array_values(array_unique(array_filter(array_column($rows, 'occurred_on')))))
            // Reading a file again repeats its ignored lines: each line counts once per batch.
            ->get(['batch_id', 'occurred_on', 'amount_cents', 'description'])
            ->groupBy(fn (object $row) => self::line($row->occurred_on, (int) $row->amount_cents, (string) $row->description))
            ->map(fn ($same) => $same->countBy('batch_id')->max())->all();
    }

    /**
     * How many lines of each date and amount came from files of another format. Their keys differ
     * (OFX has the bank id, CSV another description), so the key alone cannot see them.
     *
     * @return array<string, int>
     */
    private function fromOtherFormats(string $userId, string $column, string $targetId, string $format, array $rows, ?string $invoiceMonth): array
    {
        return DB::table('import_rows as r')
            ->join('import_batches as b', fn ($join) => $join->on('b.id', 'r.batch_id')->on('b.user_id', 'r.user_id'))
            ->where('r.user_id', $userId)->where("r.{$column}", $targetId)->where('b.source_format', '<>', $format)
            ->when($invoiceMonth !== null, fn ($query) => $query->where('r.dedup_key', 'like', '%:'.substr(str_replace('-', '', (string) $invoiceMonth), 0, 6)))
            ->whereIn('r.status', self::HOLDING)->whereNull('r.deleted_at')
            ->whereIn('r.occurred_on', array_values(array_unique(array_filter(array_column($rows, 'occurred_on')))))
            ->get(['r.occurred_on', 'r.amount_cents'])
            ->countBy(fn (object $row) => "{$row->occurred_on}|{$row->amount_cents}")->all();
    }

    /** Transactions of the account not yet tied to an imported line, by signed amount. */
    private function candidates(string $userId, string $accountId, array $rows): array
    {
        $dates = array_filter(array_column($rows, 'occurred_on'));

        if ($dates === []) {
            return [];
        }

        $found = DB::table('v_account_entries as e')
            ->join('transactions as t', fn ($join) => $join->on('t.id', 'e.transaction_id')->on('t.user_id', 'e.user_id'))
            ->where('e.user_id', $userId)->where('e.account_id', $accountId)
            ->whereBetween('e.occurred_on', [
                CarbonImmutable::parse(min($dates), 'UTC')->subDays(3)->toDateString(),
                CarbonImmutable::parse(max($dates), 'UTC')->addDays(3)->toDateString(),
            ])
            ->whereNotExists(fn ($query) => $query->from('import_rows as r')->whereColumn('r.transaction_id', 'e.transaction_id')
                ->where('r.user_id', $userId)->where('r.account_id', $accountId)
                ->whereIn('r.status', ['imported', 'matched'])->whereNull('r.deleted_at'))
            ->orderBy('e.occurred_on')->orderBy('e.transaction_id')
            ->get(['e.transaction_id', 'e.occurred_on', 'e.signed_cents', 't.description']);

        $byAmount = [];

        foreach ($found as $entry) {
            $byAmount[(int) $entry->signed_cents][] = $entry;
        }

        return $byAmount;
    }

    /** Installments of the card not yet tied to an imported line, by signed amount. */
    private function cardCandidates(string $userId, string $cardId, array $rows, string $invoiceMonth): array
    {
        $dates = array_filter(array_column($rows, 'occurred_on'));

        if ($dates === []) {
            return [];
        }

        $from = CarbonImmutable::parse(min($dates), 'UTC')->subDays(3)->toDateString();
        $to = CarbonImmutable::parse(max($dates), 'UTC')->addDays(3)->toDateString();
        $found = DB::table('card_installments as i')
            ->join('card_purchases as p', fn ($join) => $join->on('p.id', 'i.purchase_id')->on('p.user_id', 'i.user_id'))
            ->join('card_invoices as v', fn ($join) => $join->on('v.id', 'i.invoice_id')->on('v.user_id', 'i.user_id'))
            ->where('i.user_id', $userId)->where('p.card_id', $cardId)->whereNull('i.deleted_at')->whereNull('p.deleted_at')
            ->where(fn ($query) => $query->where('v.reference_month', $invoiceMonth)->orWhereBetween('p.purchased_on', [$from, $to]))
            ->whereNotExists(fn ($query) => $query->from('import_rows as r')->whereColumn('r.card_installment_id', 'i.id')
                ->where('r.user_id', $userId)->whereIn('r.status', ['imported', 'matched'])->whereNull('r.deleted_at'))
            ->orderBy('p.purchased_on')->orderBy('i.id')
            ->get(['i.id as transaction_id', 'p.purchased_on as occurred_on', 'p.description', 'p.kind', 'p.installment_count',
                'i.amount_cents', 'v.reference_month']);

        $byAmount = [];

        foreach ($found as $entry) {
            // "transaction_id" carries the installment id here.
            $entry->same_invoice = $entry->reference_month === $invoiceMonth && $entry->installment_count > 1;
            $byAmount[$entry->kind === 'refund' ? (int) $entry->amount_cents : -(int) $entry->amount_cents][] = $entry;
        }

        return $byAmount;
    }

    /**
     * Writes the batch. By default a new line is imported and a possible match is linked;
     * $decisions (row number => import, skip or match) changes that. Duplicates never enter.
     *
     * @param  array{id: string, source_format: string, file_name: string, content: string, mapping: ?array}  $file
     * @return array{0: array<string, mixed>, 1: bool} the batch and whether it was written now
     */
    public function commit(string $userId, object $account, array $file, array $rows, array $decisions, ?string $invoiceMonth = null, bool $confirmPaid = false): array
    {
        $this->purchases->confirmPaid = $confirmPaid;
        $card = $invoiceMonth !== null;
        $this->transactions->lock($userId);
        $sha = hash('sha256', $file['content']);
        $existing = DB::table('import_batches')->where('user_id', $userId)->where('id', $file['id'])->first();

        if ($existing !== null) {
            // A retry of the same request writes nothing.
            if ($existing->deleted_at === null && $existing->file_sha256 === $sha) {
                return [$this->batch($userId, $existing->id), false];
            }

            throw new ProblemException('write_rejected', 409);
        }

        DB::table('import_batches')->insert([
            'id' => $file['id'], 'user_id' => $userId, 'source_format' => $file['source_format'], 'file_name' => $file['file_name'],
            'file_sha256' => $sha, 'column_mapping' => $file['mapping'] === null ? null : json_encode($file['mapping']),
            'status' => 'completed',
        ]);

        foreach ($this->review($userId, $account, $file['source_format'], $rows, $invoiceMonth) as $row) {
            $choice = $decisions[$row['row_number']]
                ?? ['possible_match' => 'match', 'probable_duplicate' => 'skip'][$row['status']] ?? ($row['credit'] ? 'skip' : 'import');
            [$status, $transaction] = match (true) {
                in_array($row['status'], ['error', 'duplicate'], true) => [$row['status'], null],
                $choice === 'skip' => ['ignored', null],
                $choice === 'match' && $row['match'] !== null => ['matched', $row['match']['transaction_id']],
                // The suggestion is gone: do not create something the person did not ask for.
                $choice === 'match' => ['ignored', null],
                default => ['imported', $card ? $this->charge($userId, $account->id, $row, $invoiceMonth) : $this->create($userId, $account->id, $row)],
            };

            DB::table('import_rows')->insert([
                'id' => (string) Str::uuid7(), 'user_id' => $userId, 'batch_id' => $file['id'],
                'row_number' => $row['row_number'], 'account_id' => $card ? null : $account->id, 'card_id' => $card ? $account->id : null,
                'external_id' => $row['external_id'],
                'dedup_key' => $row['dedup_key'], 'occurred_on' => $row['occurred_on'], 'amount_cents' => $row['amount_cents'],
                'description' => $row['description'], 'status' => $status,
                'transaction_id' => $card ? null : $transaction, 'card_installment_id' => $card ? $transaction : null,
                'error_message' => $row['error'],
            ]);
        }

        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return [$this->batch($userId, $file['id']), true];
    }

    private function create(string $userId, string $accountId, array $row): string
    {
        $id = (string) Str::uuid7();
        $this->transactions->create($userId, [
            'id' => $id, 'kind' => $row['amount_cents'] < 0 ? 'expense' : 'income', 'occurred_on' => $row['occurred_on'],
            'amount_cents' => abs($row['amount_cents']), 'description' => $row['description'], 'notes' => null,
            'account_id' => $accountId, 'counter_account_id' => null, 'counter_amount_cents' => null, 'category_id' => null,
            'card_invoice_id' => null, 'investment_product_id' => null, 'recurrence_occurrence_id' => null, 'plan_item_id' => null,
        ]);

        return $id;
    }

    /** One statement line is one charge (or refund) on the chosen invoice. Returns the installment. */
    private function charge(string $userId, string $cardId, array $row, string $invoiceMonth): string
    {
        $id = (string) Str::uuid7();
        $this->purchases->invoiceMonth = $invoiceMonth;

        try {
            $this->purchases->create($userId, [
                'id' => $id, 'card_id' => $cardId, 'category_id' => null, 'kind' => $row['amount_cents'] < 0 ? 'purchase' : 'refund',
                'description' => $row['description'], 'purchased_on' => $row['occurred_on'], 'total_cents' => abs($row['amount_cents']),
                'installment_count' => 1, 'first_installment_number' => 1, 'recurrence_occurrence_id' => null, 'plan_item_id' => null,
            ]);
        } finally {
            $this->purchases->invoiceMonth = null;
        }

        return CardPurchaseWriter::installmentId($id, 1);
    }

    /** The purchases a batch created. One edited or with a moved installment stays, with its line. */
    private function undoCharges(string $userId, string $batchId, array &$kept): int
    {
        $created = DB::table('import_rows as r')
            ->join('card_installments as i', fn ($join) => $join->on('i.id', 'r.card_installment_id')->on('i.user_id', 'r.user_id'))
            ->where('r.user_id', $userId)->where('r.batch_id', $batchId)->where('r.status', 'imported')->whereNull('r.deleted_at')
            ->pluck('i.purchase_id', 'r.id');
        $removed = 0;

        foreach ($created as $line => $id) {
            $row = $this->purchases->find($userId, $id);

            if ($row === null) {
                continue;
            }

            if ($row->updated_at !== $row->created_at || DB::table('card_installments')->where('user_id', $userId)
                ->where('purchase_id', $id)->whereColumn('updated_at', '<>', 'created_at')->exists()) {
                $kept[] = $line;

                continue;
            }

            $this->purchases->delete($userId, $id, $this->purchases->etag($row));
            $removed++;
        }

        return $removed;
    }

    /**
     * Deletes what the batch created and frees its lines. Matched entries stay, and so does an
     * entry edited after the import: its line stays too, so reading the file again does not repeat it.
     *
     * @return array{removed: int, kept_edited: int}
     */
    public function undo(string $userId, string $batchId, bool $confirmPaid = false): array
    {
        $this->purchases->confirmPaid = $confirmPaid;
        $this->transactions->lock($userId);
        DB::table('import_batches')->where('user_id', $userId)->where('id', $batchId)->whereNull('deleted_at')->exists()
            || throw new ProblemException('not_found', 404);

        $created = DB::table('import_rows')->where('user_id', $userId)->where('batch_id', $batchId)
            ->where('status', 'imported')->whereNotNull('transaction_id')->whereNull('deleted_at')->pluck('transaction_id', 'id');
        $removed = 0;
        $kept = [];

        foreach ($created as $line => $id) {
            $row = $this->transactions->find($userId, $id);

            if ($row === null) {
                continue;
            }

            // A new record has both instants equal; any later write moves updated_at.
            if ($row->updated_at !== $row->created_at) {
                $kept[] = $line;

                continue;
            }

            $this->transactions->delete($userId, $id, $this->transactions->etag($row));
            $removed++;
        }

        $removed += $this->undoCharges($userId, $batchId, $kept);

        $gone = ['deleted_at' => now('UTC')->format('Y-m-d H:i:s.uP'), 'updated_at' => now('UTC')->format('Y-m-d H:i:s.uP')];
        DB::table('import_rows')->where('user_id', $userId)->where('batch_id', $batchId)->whereNull('deleted_at')
            ->whereNotIn('id', $kept)->update($gone);
        DB::table('import_batches')->where('user_id', $userId)->where('id', $batchId)->update($gone);

        return ['removed' => $removed, 'kept_edited' => count($kept)];
    }

    /** @return list<array<string, mixed>> the latest imports */
    public function latest(string $userId): array
    {
        return DB::table('import_batches')->where('user_id', $userId)->whereNull('deleted_at')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(10)->pluck('id')
            ->map(fn (string $id) => $this->batch($userId, $id))->all();
    }

    private function batch(string $userId, string $id): array
    {
        $row = DB::table('import_batches')->where('user_id', $userId)->where('id', $id)->first();
        $counts = DB::table('import_rows')->where('user_id', $userId)->where('batch_id', $id)->whereNull('deleted_at')
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'id' => $row->id, 'file_name' => $row->file_name, 'source_format' => $row->source_format,
            'created_at' => CarbonImmutable::parse($row->created_at)->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'counts' => array_map(fn (string $status) => (int) ($counts[$status] ?? 0),
                array_combine($keys = ['imported', 'matched', 'duplicate', 'ignored', 'error'], $keys)),
        ];
    }
}
