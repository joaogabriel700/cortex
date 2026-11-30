<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Marks the routines deleted from now on as keeping their missed days in the history. The ones
 * deleted before never showed them, and must not come back as days not done. Only adds a column
 * with a default; no row is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.tasks ADD COLUMN keep_history boolean NOT NULL DEFAULT false');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE public.tasks DROP COLUMN keep_history');
    }
};
