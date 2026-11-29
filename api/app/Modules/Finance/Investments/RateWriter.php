<?php

namespace App\Modules\Finance\Investments;

use App\Modules\Finance\Support\IdentityWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The fixed annual rate of a product from a date on (decision 44): one for each product and date. */
class RateWriter extends IdentityWriter
{
    protected function table(): string
    {
        return 'investment_rates';
    }

    protected function rules(?object $current): array
    {
        return [
            'product_id' => fn (mixed $v): ?string => is_string($v) && Str::isUuid($v) ? null : 'uuid',
            'effective_from' => Values::date(),
            // A decimal string, "0.1225" = 12.25% a year: greater than -1 and at most 10.
            'annual_rate' => fn (mixed $v): ?string => is_string($v) && preg_match('/^-?\d{1,3}(\.\d{1,6})?$/D', $v) === 1
                ? ((float) $v > -1 && (float) $v <= 10 ? null : 'out_of_range') : 'invalid',
        ];
    }

    protected function identity(): array
    {
        return ['product_id', 'effective_from'];
    }

    protected function identityName(string $userId, array $data): string
    {
        return "rate|{$data['product_id']}|{$data['effective_from']}";
    }

    protected function normalize(array $data): array
    {
        $data['product_id'] = strtolower($data['product_id']);
        // The form the database returns, so a repeated request compares equal.
        $data['annual_rate'] = number_format((float) $data['annual_rate'], 6, '.', '');

        return $data;
    }

    protected function checkReferences(string $userId, string $id, array $data, ?object $current): void
    {
        $this->checkIdentity($data, $current);

        if (! DB::table('investment_products')->where('user_id', $userId)->where('id', $data['product_id'])->whereNull('deleted_at')->exists()) {
            throw new ProblemException('invalid_reference', 422);
        }
    }

    public function toArray(object $row): array
    {
        return $this->syncColumns($row) + [
            'product_id' => $row->product_id,
            'effective_from' => $row->effective_from,
            'annual_rate' => $row->annual_rate,
        ];
    }
}
