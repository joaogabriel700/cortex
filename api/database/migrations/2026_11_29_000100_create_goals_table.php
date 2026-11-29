<?php

use Database\Migrations\Support\FinanceSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support/FinanceSchema.php';

/**
 * Financial goals (decisions 9 and 19). Only adds a table: no existing data is touched.
 * What is saved is typed by the user, or comes from one account or investment, which then
 * cannot count for another open goal.
 */
return new class extends Migration
{
    private const CONTEXT = "(SELECT nullif(current_setting('app.user_id', true), '')::uuid)";

    public function up(): void
    {
        FinanceSchema::createSyncTable('goals', <<<'SQL'
            name varchar(120) NOT NULL CHECK (btrim(name) <> ''),
            unit_price_cents public.cents NOT NULL CHECK (unit_price_cents > 0),
            quantity integer NOT NULL DEFAULT 1 CHECK (quantity BETWEEN 1 AND 9999),
            saved_cents public.cents NOT NULL DEFAULT 0 CHECK (saved_cents >= 0),
            currency char(3) NOT NULL DEFAULT 'BRL' REFERENCES public.currencies (code),
            priority smallint NOT NULL DEFAULT 2 CHECK (priority BETWEEN 1 AND 3),
            link varchar(500) CHECK (link ~* '^https?://'),
            target_date date,
            purchased_at timestamptz,
            account_id uuid,
            investment_product_id uuid,
            CONSTRAINT goals_single_source_check CHECK (num_nonnulls(account_id, investment_product_id) <= 1)
            SQL);

        FinanceSchema::foreign('goals', 'goals_account_fk', 'user_id, account_id', 'accounts', 'user_id, id');
        FinanceSchema::foreign('goals', 'goals_product_fk', 'user_id, investment_product_id', 'investment_products', 'user_id, id');

        foreach (['account_id', 'investment_product_id'] as $source) {
            DB::statement("CREATE UNIQUE INDEX goals_{$source}_uq ON public.goals (user_id, {$source}) "
                ."WHERE {$source} IS NOT NULL AND deleted_at IS NULL AND purchased_at IS NULL");
        }

        // Same rules as the other business tables (migration 20): own rows only, no DELETE.
        DB::statement('REVOKE ALL ON public.goals FROM PUBLIC, app_runtime, app_maintenance');
        DB::statement('ALTER TABLE public.goals ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE public.goals FORCE ROW LEVEL SECURITY');
        DB::statement('CREATE POLICY tenant_isolation ON public.goals TO app_runtime '
            .'USING (user_id = '.self::CONTEXT.') WITH CHECK (user_id = '.self::CONTEXT.')');
        DB::statement('CREATE POLICY maintenance_all ON public.goals TO app_maintenance USING (true) WITH CHECK (true)');
        DB::statement('GRANT SELECT, INSERT, UPDATE ON public.goals TO app_runtime');
        DB::statement('GRANT SELECT, DELETE ON public.goals TO app_maintenance');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS public.goals');
    }
};
