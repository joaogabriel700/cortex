<?php

namespace App\Modules\Finance\Cards;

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
 * (the leftover cents go to the first tracked one) and creates the invoices. A purchase is not
 * edited: it is deleted and made again.
 */
class CardPurchaseWriter extends RecordWriter
{
    use ConfirmsOccurrence;

    /** Namespace of the deterministic ids (sync.md §6). */
    private const ID_NAMESPACE = 'bea5d7e4-d920-42eb-a455-3d5ac8f6abca';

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
            'plan_item_id' => Values::onlyNull(),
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
    }

    protected function writeChildren(string $userId, string $id, array $data, string $at): void
    {
        if (isset($data['deleted_at'])) {
            DB::table('card_installments')->where('user_id', $userId)->where('purchase_id', $id)->whereNull('deleted_at')
                ->update(['deleted_at' => $at, 'updated_at' => $at, 'last_device_id' => null]);

            return;
        }

        $card = DB::table('credit_cards')->where('user_id', $userId)->where('id', $data['card_id'])->first();
        $first = DB::selectOne('select public.card_reference_month(?, ?, ?::date)::text as month', [
            $card->closing_day, $card->due_day, $data['purchased_on'],
        ])->month;
        $amounts = self::split($data['total_cents'], $data['installment_count'] - $data['first_installment_number'] + 1);

        foreach ($amounts as $index => $cents) {
            $number = $data['first_installment_number'] + $index;
            $month = CarbonImmutable::parse($first, 'UTC')->addMonthsNoOverflow($number - 1)->toDateString();
            $invoice = self::invoiceId($card->id, $month);
            // "Create if missing": an existing invoice keeps its dates, even if the card changed.
            DB::table('card_invoices')->insertOrIgnore([
                'id' => $invoice, 'user_id' => $userId, 'card_id' => $card->id, 'reference_month' => $month,
                'created_at' => $at, 'updated_at' => $at,
            ] + self::invoiceDates($month, (int) $card->closing_day, (int) $card->due_day));
            DB::table('card_installments')->insert([
                'id' => self::installmentId($id, $number), 'user_id' => $userId, 'purchase_id' => $id,
                'invoice_id' => $invoice, 'number' => $number, 'amount_cents' => $cents,
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }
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
