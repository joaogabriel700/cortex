<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the earlier rules of a routine, so editing it does not rewrite the past. Only adds a
 * column with a default; row level security of the table already covers it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE public.tasks ADD COLUMN rule_history jsonb NOT NULL DEFAULT '[]' "
            ."CONSTRAINT tasks_rule_history_check CHECK (jsonb_typeof(rule_history) = 'array')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE public.tasks DROP COLUMN rule_history');
    }
};
