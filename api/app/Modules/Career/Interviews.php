<?php

namespace App\Modules\Career;

use Illuminate\Support\Facades\DB;

/** Interviews of the processes that are not closed. */
class Interviews
{
    /** @return list<object> */
    public static function between(string $userId, string $from, string $to): array
    {
        return DB::table('job_applications')->where('user_id', $userId)->whereNull('deleted_at')->where('stage', '<>', 'closed')
            ->whereBetween('interview_on', [$from, $to])->orderBy('interview_on')->orderByRaw('interview_time NULLS LAST')
            ->orderBy('id')->get(['id', 'company', 'role', 'interview_on', 'interview_time'])->all();
    }
}
