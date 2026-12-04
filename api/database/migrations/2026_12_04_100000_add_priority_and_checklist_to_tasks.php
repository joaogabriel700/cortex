<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A priority and a short list of steps for a task. Only adds columns (one with a constant
 * default, so no row is rewritten) and their checks; nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.tasks ADD COLUMN priority smallint NULL CONSTRAINT tasks_priority_check CHECK (priority BETWEEN 1 AND 3)');
        DB::statement("ALTER TABLE public.tasks ADD COLUMN checklist jsonb NOT NULL DEFAULT '[]'::jsonb"
            ." CONSTRAINT tasks_checklist_check CHECK (jsonb_typeof(checklist) = 'array' AND jsonb_array_length(checklist) <= 20)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE public.tasks DROP COLUMN checklist, DROP COLUMN priority');
    }
};
