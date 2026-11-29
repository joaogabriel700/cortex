<?php

use Database\Migrations\Support\FinanceSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support/FinanceSchema.php';

/**
 * Goals beyond money (decision 19), career (21 and 22) and the idea inbox (17). The goals that
 * exist keep every value: money only stops being mandatory. Everything else is new tables.
 */
return new class extends Migration
{
    private const CONTEXT = "(SELECT nullif(current_setting('app.user_id', true), '')::uuid)";

    private const TABLES = ['goal_links', 'job_applications', 'achievements', 'ideas'];

    public function up(): void
    {
        DB::statement('ALTER TABLE public.goals ALTER COLUMN unit_price_cents DROP NOT NULL');

        // What counts for a goal besides money: tasks (one time or routine) and courses.
        FinanceSchema::createSyncTable('goal_links', <<<'SQL'
            goal_id uuid NOT NULL,
            task_id uuid,
            course_id uuid,
            CONSTRAINT goal_links_one_target_check CHECK (num_nonnulls(task_id, course_id) = 1)
            SQL);
        FinanceSchema::foreign('goal_links', 'goal_links_goal_fk', 'user_id, goal_id', 'goals', 'user_id, id');
        FinanceSchema::foreign('goal_links', 'goal_links_task_fk', 'user_id, task_id', 'tasks', 'user_id, id');
        FinanceSchema::foreign('goal_links', 'goal_links_course_fk', 'user_id, course_id', 'courses', 'user_id, id');

        FinanceSchema::createSyncTable('job_applications', <<<'SQL'
            company varchar(160) NOT NULL CHECK (btrim(company) <> ''),
            role varchar(160),
            stage varchar(10) NOT NULL DEFAULT 'applied' CHECK (stage IN ('applied', 'test', 'interview', 'offer', 'closed')),
            link varchar(500) CHECK (link ~* '^https?://'),
            applied_on date,
            interview_on date,
            interview_time char(5) CHECK (interview_time ~ '^([01][0-9]|2[0-3]):[0-5][0-9]$'),
            salary varchar(80),
            contacts varchar(1000),
            resume_name varchar(160),
            resume_link varchar(500) CHECK (resume_link ~* '^https?://'),
            notes varchar(5000),
            CONSTRAINT job_applications_time_check CHECK (interview_time IS NULL OR interview_on IS NOT NULL)
            SQL);

        FinanceSchema::createSyncTable('achievements', <<<'SQL'
            happened_on date NOT NULL,
            title varchar(160) NOT NULL CHECK (btrim(title) <> ''),
            context varchar(2000),
            action varchar(2000),
            result varchar(2000),
            tags jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(tags) = 'array')
            SQL);

        FinanceSchema::createSyncTable('ideas', <<<'SQL'
            content varchar(2000) NOT NULL CHECK (btrim(content) <> ''),
            converted_to varchar(4) CHECK (converted_to IN ('task', 'goal')),
            converted_id uuid,
            CONSTRAINT ideas_converted_check CHECK ((converted_to IS NULL) = (converted_id IS NULL))
            SQL);

        // Same rules as the other business tables: own rows only, no DELETE.
        foreach (self::TABLES as $table) {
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
        foreach (array_reverse(self::TABLES) as $table) {
            DB::statement("DROP TABLE IF EXISTS public.{$table}");
        }
        // The column stays optional: goals without money may exist by now.
    }
};
