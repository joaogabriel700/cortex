<?php

namespace App\Modules\Career;

use Illuminate\Support\Facades\DB;

/** Interviews of the processes that are not closed: the first one and the others of each process. */
class Interviews
{
    /** @return list<object> */
    public static function between(string $userId, string $from, string $to): array
    {
        return DB::select(<<<'SQL'
            SELECT id, company, role, interview_on::text AS interview_on, interview_time FROM (
                SELECT a.id, a.company, a.role, a.interview_on, a.interview_time::text AS interview_time
                FROM job_applications a
                WHERE a.user_id = :u1 AND a.deleted_at IS NULL AND a.stage <> 'closed' AND a.interview_on IS NOT NULL
                UNION ALL
                SELECT a.id, a.company, a.role, (i.v->>'on')::date, i.v->>'time'
                FROM job_applications a CROSS JOIN LATERAL jsonb_array_elements(a.more_interviews) AS i(v)
                WHERE a.user_id = :u2 AND a.deleted_at IS NULL AND a.stage <> 'closed'
            ) x
            WHERE interview_on BETWEEN :from AND :to
            ORDER BY interview_on, interview_time NULLS LAST, id
            SQL, ['u1' => $userId, 'u2' => $userId, 'from' => $from, 'to' => $to]);
    }
}
