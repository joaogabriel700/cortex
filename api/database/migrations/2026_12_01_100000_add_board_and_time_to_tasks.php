<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Board and calendar (decisions 49 and 51). Adds optional columns and lets a one time task have
 * no date (the inbox of the board). Every existing row stays valid. Row level security of the
 * table already covers the new columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.tasks '
            .'ADD COLUMN board_stage varchar(5), ADD COLUMN start_time char(5), ADD COLUMN duration_minutes smallint');
        DB::statement('ALTER TABLE public.tasks '
            ."ADD CONSTRAINT tasks_board_stage_check CHECK (board_stage IS NULL OR (board_stage = 'doing' AND kind = 'once')), "
            ."ADD CONSTRAINT tasks_start_time_check CHECK (start_time ~ '^([01][0-9]|2[0-3]):[0-5][0-9]$'), "
            .'ADD CONSTRAINT tasks_duration_check CHECK (duration_minutes IS NULL OR (duration_minutes BETWEEN 5 AND 1440 AND start_time IS NOT NULL))');
        DB::statement('ALTER TABLE public.tasks DROP CONSTRAINT tasks_once_check');
        DB::statement('ALTER TABLE public.tasks ADD CONSTRAINT tasks_once_check CHECK '
            ."(kind <> 'once' OR num_nonnulls(frequency, weekdays, times_per_week, start_on, ended_on) = 0)");
    }

    public function down(): void
    {
        // The date stays optional: tasks without one may exist by now.
        DB::statement('ALTER TABLE public.tasks DROP COLUMN board_stage, DROP COLUMN start_time, DROP COLUMN duration_minutes');
    }
};
