<?php

use Database\Migrations\Support\FinanceSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support/FinanceSchema.php';

/**
 * Studies (decisions 10 and 20): courses, concepts and the links between them. Only adds
 * tables: no existing data is touched. Sources, tags and flashcards live inside the concept.
 */
return new class extends Migration
{
    private const CONTEXT = "(SELECT nullif(current_setting('app.user_id', true), '')::uuid)";

    private const TABLES = ['courses', 'concepts', 'concept_links'];

    public function up(): void
    {
        FinanceSchema::createSyncTable('courses', <<<'SQL'
            name varchar(160) NOT NULL CHECK (btrim(name) <> ''),
            area varchar(40),
            platform varchar(80),
            link varchar(500) CHECK (link ~* '^https?://'),
            price_cents public.cents CHECK (price_cents >= 0),
            currency char(3) NOT NULL DEFAULT 'BRL' REFERENCES public.currencies (code),
            priority smallint NOT NULL DEFAULT 2 CHECK (priority BETWEEN 1 AND 3),
            stage varchar(12) NOT NULL DEFAULT 'wishlist' CHECK (stage IN ('wishlist', 'in_progress', 'paused', 'done'))
            SQL);

        FinanceSchema::createSyncTable('concepts', <<<'SQL'
            title varchar(160) NOT NULL CHECK (btrim(title) <> ''),
            note text NOT NULL DEFAULT '' CHECK (char_length(note) <= 20000),
            sources jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(sources) = 'array'),
            tags jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(tags) = 'array'),
            cards jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(cards) = 'array'),
            level varchar(8) NOT NULL DEFAULT 'want' CHECK (level IN ('want', 'studying', 'mastered')),
            review_step smallint NOT NULL DEFAULT 0 CHECK (review_step BETWEEN 0 AND 20),
            review_on date,
            last_reviewed_on date
            SQL);

        // A link goes from a concept to one course or to one other concept.
        FinanceSchema::createSyncTable('concept_links', <<<'SQL'
            concept_id uuid NOT NULL,
            course_id uuid,
            related_id uuid,
            CONSTRAINT concept_links_one_target_check CHECK (num_nonnulls(course_id, related_id) = 1),
            CONSTRAINT concept_links_not_itself_check CHECK (related_id <> concept_id)
            SQL);

        FinanceSchema::foreign('concept_links', 'concept_links_concept_fk', 'user_id, concept_id', 'concepts', 'user_id, id');
        FinanceSchema::foreign('concept_links', 'concept_links_course_fk', 'user_id, course_id', 'courses', 'user_id, id');
        FinanceSchema::foreign('concept_links', 'concept_links_related_fk', 'user_id, related_id', 'concepts', 'user_id, id');

        DB::statement('CREATE INDEX concepts_review_idx ON public.concepts (user_id, review_on) WHERE deleted_at IS NULL');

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
    }
};
