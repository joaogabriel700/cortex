<?php

use Database\Migrations\Support\FinanceSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support/FinanceSchema.php';

/**
 * Files of a job application (the resume, decision 21) or of a concept (lesson files, decision
 * 20). Only the description is in the database; the file lives in the private app_files volume.
 * New table only.
 */
return new class extends Migration
{
    private const CONTEXT = "(SELECT nullif(current_setting('app.user_id', true), '')::uuid)";

    public function up(): void
    {
        FinanceSchema::createSyncTable('attachments', <<<'SQL'
            application_id uuid,
            concept_id uuid,
            file_name varchar(160) NOT NULL CHECK (btrim(file_name) <> ''),
            media_type varchar(40) NOT NULL CHECK (media_type IN ('application/pdf', 'image/png', 'image/jpeg', 'image/webp', 'image/gif', 'text/html')),
            size_bytes integer NOT NULL CHECK (size_bytes > 0 AND size_bytes <= 5242880),
            sha256 char(64) NOT NULL CHECK (sha256 ~ '^[0-9a-f]{64}$'),
            storage_key varchar(120) NOT NULL CHECK (storage_key ~ '^[0-9a-f-]{36}/[0-9a-f-]{36}$'),
            CONSTRAINT attachments_one_owner_check CHECK (num_nonnulls(application_id, concept_id) = 1)
            SQL);
        FinanceSchema::foreign('attachments', 'attachments_application_fk', 'user_id, application_id', 'job_applications', 'user_id, id');
        FinanceSchema::foreign('attachments', 'attachments_concept_fk', 'user_id, concept_id', 'concepts', 'user_id, id');
        DB::statement('CREATE INDEX attachments_owner_idx ON public.attachments (user_id, application_id, concept_id) WHERE deleted_at IS NULL');

        DB::statement('REVOKE ALL ON public.attachments FROM PUBLIC, app_runtime, app_maintenance');
        DB::statement('ALTER TABLE public.attachments ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE public.attachments FORCE ROW LEVEL SECURITY');
        DB::statement('CREATE POLICY tenant_isolation ON public.attachments TO app_runtime '
            .'USING (user_id = '.self::CONTEXT.') WITH CHECK (user_id = '.self::CONTEXT.')');
        DB::statement('CREATE POLICY maintenance_all ON public.attachments TO app_maintenance USING (true) WITH CHECK (true)');
        DB::statement('GRANT SELECT, INSERT, UPDATE ON public.attachments TO app_runtime');
        DB::statement('GRANT SELECT, DELETE ON public.attachments TO app_maintenance');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS public.attachments');
    }
};
