<?php

use Database\Migrations\Support\FinanceSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support/FinanceSchema.php';

/**
 * Tasks and routines (decisions 14 to 17). Only adds tables: no existing data is touched.
 * A one time task has a day; a late one is derived, its day is not rewritten. A routine has a
 * frequency and one row in task_checks for each day it was done.
 */
return new class extends Migration
{
    private const CONTEXT = "(SELECT nullif(current_setting('app.user_id', true), '')::uuid)";

    public function up(): void
    {
        FinanceSchema::createSyncTable('tasks', <<<'SQL'
            title varchar(200) NOT NULL CHECK (btrim(title) <> ''),
            area varchar(40),
            kind varchar(7) NOT NULL CHECK (kind IN ('once', 'routine')),
            due_on date,
            completed_on date,
            discarded_at timestamptz,
            frequency varchar(12) CHECK (frequency IN ('daily', 'weekdays', 'days', 'weekly_count')),
            weekdays smallint CHECK (weekdays BETWEEN 1 AND 127),
            times_per_week smallint CHECK (times_per_week BETWEEN 1 AND 7),
            start_on date,
            ended_on date,
            CONSTRAINT tasks_once_check CHECK (kind <> 'once'
                OR (due_on IS NOT NULL AND num_nonnulls(frequency, weekdays, times_per_week, start_on, ended_on) = 0)),
            CONSTRAINT tasks_routine_check CHECK (kind <> 'routine'
                OR (frequency IS NOT NULL AND start_on IS NOT NULL AND num_nonnulls(due_on, completed_on, discarded_at) = 0
                    AND (frequency = 'days') = (weekdays IS NOT NULL)
                    AND (frequency = 'weekly_count') = (times_per_week IS NOT NULL))),
            CONSTRAINT tasks_period_check CHECK (ended_on >= start_on)
            SQL);

        FinanceSchema::createSyncTable('task_checks', <<<'SQL'
            task_id uuid NOT NULL,
            done_on date NOT NULL,
            CONSTRAINT task_checks_day_uq UNIQUE (user_id, task_id, done_on)
            SQL);

        FinanceSchema::foreign('task_checks', 'task_checks_task_fk', 'user_id, task_id', 'tasks', 'user_id, id');

        DB::statement('CREATE INDEX tasks_open_idx ON public.tasks (user_id, due_on) WHERE deleted_at IS NULL');

        // Same rules as the other business tables: own rows only, no DELETE.
        foreach (['tasks', 'task_checks'] as $table) {
            DB::statement("REVOKE ALL ON public.{$table} FROM PUBLIC, app_runtime, app_maintenance");
            DB::statement("ALTER TABLE public.{$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE public.{$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY tenant_isolation ON public.{$table} TO app_runtime "
                .'USING (user_id = '.self::CONTEXT.') WITH CHECK (user_id = '.self::CONTEXT.')');
            DB::statement("CREATE POLICY maintenance_all ON public.{$table} TO app_maintenance USING (true) WITH CHECK (true)");
            DB::statement("GRANT SELECT, INSERT, UPDATE ON public.{$table} TO app_runtime");
            DB::statement("GRANT SELECT, DELETE ON public.{$table} TO app_maintenance");
        }
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS public.task_checks');
        DB::statement('DROP TABLE IF EXISTS public.tasks');
    }
};
