<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The interviews of a process after the first one (interview_on stays the first). Only adds a
 * column with a constant default and its check; no row is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE public.job_applications ADD COLUMN more_interviews jsonb NOT NULL DEFAULT '[]'::jsonb"
            ." CONSTRAINT job_applications_more_interviews_check CHECK (jsonb_typeof(more_interviews) = 'array' AND jsonb_array_length(more_interviews) <= 10)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE public.job_applications DROP COLUMN more_interviews');
    }
};
