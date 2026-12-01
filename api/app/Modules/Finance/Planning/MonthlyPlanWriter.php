<?php

namespace App\Modules\Finance\Planning;

use App\Modules\Finance\Support\IdentityWriter;
use App\Modules\Finance\Support\Values;

/** The plan of a month: the informed opening balance and a note. One per user, month and currency. */
class MonthlyPlanWriter extends IdentityWriter
{
    public static function id(string $userId, string $month, string $currency): string
    {
        return self::uuid5("plan|{$userId}|{$month}|{$currency}");
    }

    protected function table(): string
    {
        return 'monthly_plans';
    }

    protected function rules(?object $current): array
    {
        $cents = Values::cents();

        return [
            // Month and currency come from the address, already validated.
            'month' => Values::date(),
            'currency' => Values::text(3),
            'opening_available_cents' => fn (mixed $v): ?string => $v === null ? null : $cents($v),
            'note' => Values::freeText(255, nullable: true),
        ];
    }

    protected function identity(): array
    {
        return ['month', 'currency'];
    }

    protected function identityName(string $userId, array $data): string
    {
        return "plan|{$userId}|{$data['month']}|{$data['currency']}";
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        $this->checkIdentity($data, $current);
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'month' => $row->month,
            'currency' => $row->currency,
            'opening_available_cents' => $row->opening_available_cents === null ? null : (int) $row->opening_available_cents,
            'note' => $row->note,
        ];
    }
}
