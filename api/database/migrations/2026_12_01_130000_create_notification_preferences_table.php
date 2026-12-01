<?php

use Database\Migrations\Support\FinanceSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support/FinanceSchema.php';

/** Notification choices per type (decision 25). One row per user, id = user_id; no row means all on. */
return new class extends Migration
{
    public function up(): void
    {
        FinanceSchema::createSyncTable('notification_preferences', <<<'SQL'
            bills boolean NOT NULL DEFAULT true,
            tasks boolean NOT NULL DEFAULT true,
            habits boolean NOT NULL DEFAULT true,
            reviews boolean NOT NULL DEFAULT true,
            interviews boolean NOT NULL DEFAULT true,
            CONSTRAINT notification_preferences_one_per_user CHECK (id = user_id)
            SQL);

        DB::statement('REVOKE ALL ON public.notification_preferences FROM PUBLIC, app_runtime, app_maintenance');
        DB::statement('ALTER TABLE public.notification_preferences ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE public.notification_preferences FORCE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY tenant_isolation ON public.notification_preferences TO app_runtime
                USING (user_id = (SELECT nullif(current_setting('app.user_id', true), '')::uuid))
                WITH CHECK (user_id = (SELECT nullif(current_setting('app.user_id', true), '')::uuid))
            SQL);
        DB::statement('CREATE POLICY maintenance_all ON public.notification_preferences TO app_maintenance USING (true) WITH CHECK (true)');
        DB::statement('GRANT SELECT, INSERT, UPDATE ON public.notification_preferences TO app_runtime');
        DB::statement('GRANT SELECT, DELETE ON public.notification_preferences TO app_maintenance');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS public.notification_preferences');
    }
};
