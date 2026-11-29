<?php

namespace App\Modules\Finance\Recurrences;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Daily task: keeps the occurrences of the active recurrences 12 months ahead. */
class ExtendHorizon
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly OccurrenceGenerator $generator,
        private readonly RecurrenceWriter $writer,
    ) {}

    public function __invoke(): void
    {
        // Only the scheduler holds the maintenance credentials, which list the users.
        if (config('database.connections.pgsql_maintenance.password') === null) {
            return;
        }

        foreach (DB::connection('pgsql_maintenance')->table('users')->pluck('id') as $userId) {
            $this->forUser($userId);
        }
    }

    public function forUser(string $userId): void
    {
        $this->tenant->run($userId, function () use ($userId): void {
            $this->writer->lock($userId);
            $today = OccurrenceGenerator::today($userId);

            $active = DB::table('recurrences')->where('user_id', $userId)->whereNull('deleted_at')
                ->where(fn ($query) => $query->whereNull('end_date')->orWhere('end_date', '>=', $today))
                ->get();

            foreach ($active as $recurrence) {
                // From today: an earlier date of a changed rule must not appear again in this month.
                $this->generator->ensure($recurrence, $today, max($today, $recurrence->start_date));
            }
        });
    }
}
