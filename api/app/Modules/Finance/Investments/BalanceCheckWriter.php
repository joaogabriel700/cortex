<?php

namespace App\Modules\Finance\Investments;

use App\Modules\Finance\Support\IdentityWriter;
use App\Modules\Finance\Support\Values;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The real balance the bank shows at the end of a day: it corrects the estimate. */
class BalanceCheckWriter extends IdentityWriter
{
    protected function table(): string
    {
        return 'investment_balance_checks';
    }

    protected function rules(?object $current): array
    {
        return [
            'product_id' => fn (mixed $v): ?string => is_string($v) && Str::isUuid($v) ? null : 'uuid',
            'checked_on' => Values::date(),
            'balance_cents' => Values::integer(0, 9007199254740991),
            'note' => Values::freeText(255, nullable: true),
        ];
    }

    protected function identity(): array
    {
        return ['product_id', 'checked_on'];
    }

    protected function identityName(string $userId, array $data): string
    {
        return "check|{$data['product_id']}|{$data['checked_on']}";
    }

    protected function normalize(array $data): array
    {
        $data['product_id'] = strtolower($data['product_id']);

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
            'checked_on' => $row->checked_on,
            'balance_cents' => (int) $row->balance_cents,
            'note' => $row->note,
        ];
    }
}
