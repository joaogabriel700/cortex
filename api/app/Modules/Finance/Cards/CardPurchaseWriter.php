<?php

namespace App\Modules\Finance\Cards;

use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Modules\Finance\Support\ConfirmsOccurrence;
use App\Modules\Finance\Support\RecordWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * A purchase or refund and its installments, written together. The server splits the total
 * (the leftover cents go to the first tracked one) and creates the invoices. Editing keeps each
 * installment on its invoice while the card and the date stay the same. Changing or removing the
 * amount of a paid invoice (or one with a payment) needs the person's confirmation.
 */
class CardPurchaseWriter extends RecordWriter
{
    use ConfirmsOccurrence;

    /** Namespace of the deterministic ids (sync.md §6). */
    private const ID_NAMESPACE = 'bea5d7e4-d920-42eb-a455-3d5ac8f6abca';

    /** The person saw the warning about paid invoices and wants the change anyway. */
    public bool $confirmPaid = false;

    /** Set by the statement import: the new purchase goes to this invoice, whatever its date says. */
    public ?string $invoiceMonth = null;

    /** @var array<int, string>|null installments being anticipated: number => new invoice month */
    private ?array $moves = null;

    /** The purchase before the edit being written; null for a new one. */
    private ?object $stored = null;

    public static function invoiceId(string $cardId, string $referenceMonth): string
    {
        return Uuid::uuid5(self::ID_NAMESPACE, "invoice|{$cardId}|{$referenceMonth}")->toString();
    }

    public static function installmentId(string $purchaseId, int $number): string
    {
        return Uuid::uuid5(self::ID_NAMESPACE, "installment|{$purchaseId}|{$number}")->toString();
    }

    /** @return list<int> the total in $parts, the leftover cents in the first one */
    public static function split(int $total, int $parts): array
    {
        $each = intdiv($total, $parts);

        return [$total - $each * ($parts - 1), ...array_fill(0, $parts - 1, $each)];
    }

    /** @return array{closing_date: string, due_date: string} of the invoice of a reference (due) month */
    public static function invoiceDates(string $referenceMonth, int $closingDay, int $dueDay): array
    {
        $month = CarbonImmutable::parse($referenceMonth, 'UTC');
        $closingMonth = $dueDay > $closingDay ? $month : $month->subMonthNoOverflow();
        // Short months use their last day.
        $day = fn (CarbonImmutable $in, int $wanted) => $in->day(min($wanted, $in->daysInMonth))->toDateString();

        return ['closing_date' => $day($closingMonth, $closingDay), 'due_date' => $day($month, $dueDay)];
    }

    protected function table(): string
    {
        return 'card_purchases';
    }

    protected function rules(?object $current): array
    {
        return [
            'card_id' => fn (mixed $v): ?string => $v === null ? 'required' : Values::nullableUuid()($v),
            'category_id' => Values::nullableUuid(),
            'kind' => Values::oneOf(['purchase', 'refund']),
            'description' => Values::freeText(200),
            'purchased_on' => Values::date(),
            'total_cents' => Values::positiveCents(),
            'installment_count' => Values::integer(1, 120),
            'first_installment_number' => Values::integer(1, 120),
            'recurrence_occurrence_id' => $this->occurrenceRule($current),
            // Kept as it is: this API never makes or removes the link.
            'plan_item_id' => fn (mixed $v): ?string => $v === $current?->plan_item_id ? null : 'prohibited',
        ];
    }

    protected function normalize(array $data): array
    {
        foreach (['card_id', 'category_id'] as $field) {
            if (is_string($data[$field])) {
                $data[$field] = strtolower($data[$field]);
            }
        }

        return $data;
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        $tracked = $data['installment_count'] - $data['first_installment_number'] + 1;

        if ($tracked < 1) {
            throw Fields::failure([['first_installment_number', 'out_of_range']]);
        }

        // Every installment is at least one cent.
        if ($data['total_cents'] < $tracked) {
            throw Fields::failure([['total_cents', 'out_of_range']]);
        }

        $own = fn (string $table, string $recordId) => DB::table($table)->where('user_id', $userId)
            ->where('id', $recordId)->whereNull('deleted_at');

        if (! $own('credit_cards', $data['card_id'])->exists()
            || ($data['category_id'] !== null && ! $own('categories', $data['category_id'])->where('kind', 'expense')->exists())) {
            throw new ProblemException('invalid_reference', 422);
        }

        $this->stored = $current;

        if ($current === null) {
            // A new purchase or refund changes what a paid invoice adds up to as well.
            $this->guardPaidInvoices($userId, [], $this->amountsOf($userId, $id, $data, null));

            return;
        }

        // A linked purchase confirms a recurrence or a plan item: it cannot become a refund.
        if ($data['kind'] !== 'purchase' && ($current->recurrence_occurrence_id !== null || $current->plan_item_id !== null)) {
            throw Fields::failure([['kind', 'prohibited']]);
        }

        // The amounts keep their meaning only in the same currency.
        $currency = fn (string $card) => DB::table('credit_cards')->where('user_id', $userId)->where('id', $card)->value('currency');

        if ($data['card_id'] !== $current->card_id && $currency($data['card_id']) !== $currency($current->card_id)) {
            throw Fields::failure([['card_id', 'currency']]);
        }

        $this->guardPaidInvoices($userId, $this->amounts($userId, $current), $this->amountsOf($userId, $current->id, $data, $current));
    }

    /** @return array<string, int> what the purchase would put on each invoice, by "card|month" */
    private function amountsOf(string $userId, string $id, array $data, ?object $stored): array
    {
        $amounts = [];

        foreach ($this->placement($userId, $id, $data, $stored) as ['month' => $month, 'cents' => $cents]) {
            // After an anticipation several installments share one invoice: they add up.
            $key = "{$data['card_id']}|{$month}";
            $amounts[$key] = ($amounts[$key] ?? 0) + ($data['kind'] === 'refund' ? -$cents : $cents);
        }

        return $amounts;
    }

    protected function guardDelete(object $current): void
    {
        $this->guardPaidInvoices($current->user_id, $this->amounts($current->user_id, $current), []);
    }

    /** @return array<string, int> what the purchase puts on each invoice today, by "card|month" */
    private function amounts(string $userId, object $purchase): array
    {
        $amounts = [];

        foreach ($this->current($userId, $purchase->id) as $item) {
            $key = "{$purchase->card_id}|{$item->reference_month}";
            $amounts[$key] = ($amounts[$key] ?? 0) + (int) ($purchase->kind === 'refund' ? -$item->amount_cents : $item->amount_cents);
        }

        return $amounts;
    }

    /** The live installments with the month of their invoices. */
    private function current(string $userId, string $purchaseId): array
    {
        return DB::table('card_installments as i')
            ->join('card_invoices as v', fn ($join) => $join->on('v.id', 'i.invoice_id')->on('v.user_id', 'i.user_id'))
            ->where('i.user_id', $userId)->where('i.purchase_id', $purchaseId)->whereNull('i.deleted_at')
            ->orderBy('i.number')->get(['i.number', 'i.amount_cents', 'v.reference_month'])->all();
    }

    /**
     * Refuses, until confirmed, a change in what a paid invoice (or one with a payment) adds up to.
     *
     * @param  array<string, int>  $before
     * @param  array<string, int>  $after
     */
    private function guardPaidInvoices(string $userId, array $before, array $after): void
    {
        if ($this->confirmPaid) {
            return;
        }

        $changed = array_filter(
            array_keys($before + $after),
            fn (string $key) => ($before[$key] ?? 0) !== ($after[$key] ?? 0),
        );

        if ($changed === []) {
            return;
        }

        $rows = DB::select('WITH '.Invoices::SETTLED."
            SELECT card_id, reference_month::text AS reference_month FROM settled
             WHERE paid_cents > 0 OR (status = 'paid' AND items_cents <> 0)
             ORDER BY reference_month",
            Invoices::bindings($userId, OccurrenceGenerator::today($userId)));
        $affected = [];

        foreach ($rows as $row) {
            $key = "{$row->card_id}|{$row->reference_month}";

            if (in_array($key, $changed, true)) {
                $affected[] = [
                    'card_id' => $row->card_id, 'reference_month' => $row->reference_month,
                    'before_cents' => $before[$key] ?? 0, 'after_cents' => $after[$key] ?? 0,
                ];
            }
        }

        if ($affected !== []) {
            throw new ProblemException('paid_invoice_change', 409, ['invoices' => $affected]);
        }
    }

    /**
     * Brings the last $count installments that are still ahead (all of them when null) to the
     * invoice that is open today. Amounts and total stay: a discount from the bank is a refund.
     */
    public function anticipate(string $userId, string $id, ?string $ifMatch, ?int $count, string $today): object
    {
        $current = $this->lockCurrent($userId, $id, $ifMatch);

        if ($current->kind !== 'purchase') {
            throw new ProblemException('nothing_to_anticipate', 422);
        }

        $target = $this->firstMonth($userId, $current->card_id, $today);
        $items = $this->current($userId, $current->id);
        $ahead = array_values(array_filter($items, fn (object $item) => $item->reference_month > $target));

        if ($ahead === []) {
            throw new ProblemException('nothing_to_anticipate', 422);
        }

        if ($count !== null && $count > count($ahead)) {
            throw Fields::failure([['count', 'out_of_range']]);
        }

        $chosen = array_slice($ahead, -($count ?? count($ahead)));
        $before = $this->amounts($userId, $current);
        $after = $before;
        $moves = [];

        foreach ($chosen as $item) {
            $moves[(int) $item->number] = $target;
            $after["{$current->card_id}|{$item->reference_month}"] -= (int) $item->amount_cents;
            $after["{$current->card_id}|{$target}"] = ($after["{$current->card_id}|{$target}"] ?? 0) + (int) $item->amount_cents;
        }

        $this->guardPaidInvoices($userId, $before, $after);
        $this->moves = $moves;

        try {
            $this->change($userId, $current, [], $this->nextInstant($current));
        } finally {
            $this->moves = null;
        }

        return $this->find($userId, $current->id);
    }

    private function move(string $userId, string $purchaseId, array $moves, string $at): void
    {
        $cardId = DB::table('card_purchases')->where('user_id', $userId)->where('id', $purchaseId)->value('card_id');
        $card = DB::table('credit_cards')->where('user_id', $userId)->where('id', $cardId)->first();

        foreach ($moves as $number => $month) {
            $invoice = self::invoiceId($card->id, $month);
            DB::table('card_invoices')->insertOrIgnore([
                'id' => $invoice, 'user_id' => $userId, 'card_id' => $card->id, 'reference_month' => $month,
                'created_at' => $at, 'updated_at' => $at,
            ] + self::invoiceDates($month, (int) $card->closing_day, (int) $card->due_day));
            DB::table('card_installments')->where('user_id', $userId)->where('purchase_id', $purchaseId)->where('number', $number)
                ->whereNull('deleted_at')->update(['invoice_id' => $invoice, 'updated_at' => $at, 'last_device_id' => null]);
        }
    }

    /**
     * Invoice month and amount of each tracked installment.
     *
     * @return list<array{number: int, month: string, cents: int}>
     */
    private function placement(string $userId, string $id, array $data, ?object $stored): array
    {
        $kept = [];
        $base = null;

        // Same card and date: every installment stays where it is, even if dates changed since.
        if ($stored !== null && $stored->card_id === $data['card_id'] && $stored->purchased_on === $data['purchased_on']) {
            foreach ($this->current($userId, $id) as $item) {
                $kept[(int) $item->number] = $item->reference_month;
                $base ??= CarbonImmutable::parse($item->reference_month, 'UTC')->subMonthsNoOverflow($item->number - 1);
            }
        }

        if ($stored === null && $this->invoiceMonth !== null) {
            // The statement lists this installment on that invoice.
            $base = CarbonImmutable::parse($this->invoiceMonth, 'UTC')->subMonthsNoOverflow($data['first_installment_number'] - 1);
        }

        $base ??= CarbonImmutable::parse($this->firstMonth($userId, $data['card_id'], $data['purchased_on']), 'UTC');
        $amounts = self::split($data['total_cents'], $data['installment_count'] - $data['first_installment_number'] + 1);

        return array_map(function (int $index, int $cents) use ($data, $base, $kept): array {
            $number = $data['first_installment_number'] + $index;

            return ['number' => $number, 'cents' => $cents,
                'month' => $kept[$number] ?? $base->addMonthsNoOverflow($number - 1)->toDateString()];
        }, array_keys($amounts), $amounts);
    }

    /**
     * The invoice of a purchase made on a date: the days of the card say which, and a closing
     * date the person adjusted, on that invoice or on the one before, wins. A date stored when the
     * invoice was created only repeats the days the card had then, so it does not count.
     */
    private function firstMonth(string $userId, string $cardId, string $date): string
    {
        $card = DB::table('credit_cards')->where('user_id', $userId)->where('id', $cardId)->first();
        $month = CarbonImmutable::parse(DB::selectOne('select public.card_reference_month(?, ?, ?::date)::text as month', [
            $card->closing_day, $card->due_day, $date,
        ])->month, 'UTC');
        // After its creation an invoice is only written when its dates are adjusted (InvoiceDatesWriter).
        $closing = fn (CarbonImmutable $of) => DB::table('card_invoices')->where('user_id', $userId)->where('card_id', $cardId)
            ->where('reference_month', $of->toDateString())->whereNull('deleted_at')->whereColumn('updated_at', '<>', 'created_at')
            ->value('closing_date');

        $own = $closing($month);

        if ($own !== null && $date >= $own) {
            return $month->addMonthNoOverflow()->toDateString();
        }

        $previous = $closing($month->subMonthNoOverflow());

        return ($previous !== null && $date < $previous ? $month->subMonthNoOverflow() : $month)->toDateString();
    }


    /**
     * A record that fulfils a plan item counts in its own month. Moved out of the month of the
     * plan, it would leave the item with neither the planned nor the real amount: the item opens again.
     */
    protected function change(string $userId, object $current, array $data, string $updatedAt): void
    {
        parent::change($userId, $current, $data, $updatedAt);

        if ($current->plan_item_id === null || isset($data['deleted_at'])) {
            return;
        }

        $month = DB::table('monthly_plan_items as i')->join('monthly_plans as m', fn ($join) => $join->on('m.id', 'i.plan_id')->on('m.user_id', 'i.user_id'))
            ->where('i.user_id', $userId)->where('i.id', $current->plan_item_id)->value('m.month');

        if ($month !== null && ! $this->countsIn($userId, $current->id, $month)) {
            DB::table($this->table())->where('user_id', $userId)->where('id', $current->id)->update(['plan_item_id' => null]);
        }
    }

    /** A purchase counts through its installments, in the month each invoice is due. */
    private function countsIn(string $userId, string $id, string $month): bool
    {
        return DB::table('card_installments as n')->join('card_invoices as v', fn ($join) => $join->on('v.id', 'n.invoice_id')->on('v.user_id', 'n.user_id'))
            ->where('n.user_id', $userId)->where('n.purchase_id', $id)->whereNull('n.deleted_at')->where('v.reference_month', $month)->exists();
    }

    protected function writeChildren(string $userId, string $id, array $data, string $at): void
    {
        if ($this->moves !== null) {
            $this->move($userId, $id, $this->moves, $at);

            return;
        }

        if (isset($data['deleted_at'])) {
            DB::table('card_installments')->where('user_id', $userId)->where('purchase_id', $id)->whereNull('deleted_at')
                ->update(['deleted_at' => $at, 'updated_at' => $at, 'last_device_id' => null]);

            return;
        }

        $card = DB::table('credit_cards')->where('user_id', $userId)->where('id', $data['card_id'])->first();
        // Placed before anything moves: on an edit the purchase row is already the new one.
        $wanted = $this->placement($userId, $id, $data, $this->stored);
        // Deleted rows too: a number that comes back reuses its row (one per purchase and number).
        $rows = DB::table('card_installments')->where('user_id', $userId)->where('purchase_id', $id)->get()->keyBy('number');

        foreach ($wanted as ['number' => $number, 'month' => $month, 'cents' => $cents]) {
            $invoice = self::invoiceId($card->id, $month);
            // "Create if missing": an existing invoice keeps its dates, even if the card changed.
            DB::table('card_invoices')->insertOrIgnore([
                'id' => $invoice, 'user_id' => $userId, 'card_id' => $card->id, 'reference_month' => $month,
                'created_at' => $at, 'updated_at' => $at,
            ] + self::invoiceDates($month, (int) $card->closing_day, (int) $card->due_day));
            $row = $rows->pull($number);

            if ($row === null) {
                DB::table('card_installments')->insert([
                    'id' => self::installmentId($id, $number), 'user_id' => $userId, 'purchase_id' => $id,
                    'invoice_id' => $invoice, 'number' => $number, 'amount_cents' => $cents,
                    'created_at' => $at, 'updated_at' => $at,
                ]);
            } elseif ($row->deleted_at !== null || $row->invoice_id !== $invoice || (int) $row->amount_cents !== $cents) {
                DB::table('card_installments')->where('user_id', $userId)->where('id', $row->id)->update([
                    'invoice_id' => $invoice, 'amount_cents' => $cents, 'deleted_at' => null,
                    'updated_at' => $at, 'last_device_id' => null,
                ]);
            }
        }

        // The installments the purchase no longer has.
        DB::table('card_installments')->where('user_id', $userId)->whereIn('id', $rows->pluck('id')->all())->whereNull('deleted_at')
            ->update(['deleted_at' => $at, 'updated_at' => $at, 'last_device_id' => null]);
    }

    public function toArray(object $row): array
    {
        $installments = DB::table('card_installments')->where('user_id', $row->user_id)->where('purchase_id', $row->id)
            ->whereNull('deleted_at')->orderBy('number')->get();

        return $this->syncColumns($row) + [
            'card_id' => $row->card_id,
            'category_id' => $row->category_id,
            'kind' => $row->kind,
            'description' => $row->description,
            'purchased_on' => $row->purchased_on,
            'total_cents' => (int) $row->total_cents,
            'installment_count' => (int) $row->installment_count,
            'first_installment_number' => (int) $row->first_installment_number,
            'recurrence_occurrence_id' => $row->recurrence_occurrence_id,
            'plan_item_id' => $row->plan_item_id,
            'installments' => $installments->map(fn (object $item) => $this->syncColumns($item) + [
                'purchase_id' => $item->purchase_id, 'invoice_id' => $item->invoice_id,
                'number' => (int) $item->number, 'amount_cents' => (int) $item->amount_cents,
            ])->all(),
        ];
    }
}
