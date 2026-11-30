<?php

namespace App\Http\Controllers\Finance;

use App\Modules\Finance\Cards\CardWriter;
use App\Modules\Finance\Cards\Invoices;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Modules\Finance\Support\Values;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CardController extends RecordController
{
    public function __construct(CardWriter $writer, private readonly Invoices $invoices)
    {
        parent::__construct($writer);
    }

    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $today = OccurrenceGenerator::today($userId);
        $cards = $this->invoices->cards($userId, $today, $this->includeArchived($request));

        return response()->json(['data' => array_map(function (array $entry) use ($today) {
            ['card' => $card, 'invoices' => $invoices] = $entry;
            $open = collect($invoices)->firstWhere('status', 'open');
            // What was bought, including the installments of later invoices, minus what was paid.
            $used = array_sum(array_column($invoices, 'items_cents')) - array_sum(array_column($invoices, 'paid_cents'));
            $limit = $card->credit_limit_cents === null ? null : (int) $card->credit_limit_cents;

            return $this->writer->toArray($card) + [
                'open_invoice' => $open,
                'days_to_closing' => $open === null ? null
                    : (int) CarbonImmutable::parse($today, 'UTC')->diffInDays(CarbonImmutable::parse($open['closing_date'], 'UTC')),
                'used_limit_cents' => $used,
                'available_limit_cents' => $limit === null ? null : $limit - $used,
                'overdue' => array_values(array_filter($invoices, fn (array $i) => $i['status'] === 'overdue')),
            ];
        }, $cards)]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->record($this->card($request, $id));
    }

    /** Only a card that was never used: otherwise 409, and the person archives it. */
    public function destroy(Request $request, string $id): Response
    {
        $this->writer->delete($request->user()->id, $id, $request->headers->get('If-Match'));

        return response()->noContent();
    }

    /** The invoices of the card, newest first. */
    public function invoices(Request $request, string $id): JsonResponse
    {
        $userId = $request->user()->id;
        $card = $this->card($request, $id);
        $range = [];

        foreach (['from', 'to'] as $name) {
            $month = $request->query($name);

            if ($month !== null && (! is_string($month) || Values::date()("{$month}-01") !== null)) {
                throw Fields::failure([[$name, 'date']]);
            }

            $range[$name] = $month === null ? null : "{$month}-01";
        }

        $all = collect($this->invoices->cards($userId, OccurrenceGenerator::today($userId), true))
            ->first(fn (array $entry) => $entry['card']->id === $card->id)['invoices'];

        return response()->json(['data' => array_values(array_reverse(array_filter($all, fn (array $invoice) => ($range['from'] === null || $invoice['reference_month'] >= $range['from'])
            && ($range['to'] === null || $invoice['reference_month'] <= $range['to']))))]);
    }

    private function card(Request $request, string $id): object
    {
        return $this->writer->find($request->user()->id, $id) ?? throw new ProblemException('not_found', 404);
    }
}
