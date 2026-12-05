<?php

use Database\Migrations\Support\FinanceSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support/FinanceSchema.php';

/**
 * The price of a course enters the month plan (decision 10) as one planned expense tied to the
 * course. Only adds a nullable column, its reference and a partial unique index: one live item
 * per course, so it is never planned twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.monthly_plan_items ADD COLUMN course_id uuid NULL');
        DB::statement("ALTER TABLE public.monthly_plan_items ADD CONSTRAINT monthly_plan_items_course_check CHECK (course_id IS NULL OR kind = 'expense')");
        FinanceSchema::foreign('monthly_plan_items', 'monthly_plan_items_course_fk', 'user_id, course_id', 'courses', 'user_id, id');
        DB::statement('CREATE UNIQUE INDEX plan_items_course_uq ON public.monthly_plan_items (user_id, course_id) WHERE course_id IS NOT NULL AND deleted_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS public.plan_items_course_uq');
        DB::statement('ALTER TABLE public.monthly_plan_items DROP CONSTRAINT IF EXISTS monthly_plan_items_course_fk, DROP CONSTRAINT IF EXISTS monthly_plan_items_course_check, DROP COLUMN IF EXISTS course_id');
    }
};
