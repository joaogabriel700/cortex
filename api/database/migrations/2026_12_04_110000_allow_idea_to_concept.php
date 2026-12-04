<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An idea can also become a concept of Studies. Widens the column (no row is rewritten) and
 * swaps its check for one that also accepts 'concept'; every existing value stays valid.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.ideas DROP CONSTRAINT ideas_converted_to_check');
        DB::statement('ALTER TABLE public.ideas ALTER COLUMN converted_to TYPE varchar(7)');
        DB::statement("ALTER TABLE public.ideas ADD CONSTRAINT ideas_converted_to_check CHECK (converted_to IN ('task', 'goal', 'concept'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE public.ideas DROP CONSTRAINT ideas_converted_to_check');
        DB::statement("ALTER TABLE public.ideas ADD CONSTRAINT ideas_converted_to_check CHECK (converted_to IN ('task', 'goal'))");
    }
};
