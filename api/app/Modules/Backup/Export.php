<?php

namespace App\Modules\Backup;

use Illuminate\Support\Facades\DB;

/**
 * The user's own data (decision 28), read only. Every query filters by user_id on top of RLS.
 * The JSON comes from ONE statement, so all tables are seen at the same instant, and `integrity`
 * is its last key: a cut download does not parse. No password, e-mail, token or session leaves.
 */
class Export
{
    /** Every synced table, in an order a restore could follow. A test compares it with the database. */
    public const TABLES = [
        'accounts', 'categories', 'credit_cards', 'card_invoices', 'investment_products', 'investment_rates',
        'investment_balance_checks', 'recurrences', 'recurrence_occurrences', 'monthly_plans', 'monthly_plan_items',
        'card_purchases', 'card_installments', 'transactions', 'budgets', 'import_batches', 'import_rows',
        'goals', 'tasks', 'task_checks', 'courses', 'concepts', 'concept_links', 'goal_links', 'job_applications',
        'achievements', 'ideas', 'notification_preferences', 'attachments',
    ];

    /** Columns that never leave: the owner, sync internals, the raw lines of imported files and where an attachment is stored (only its list leaves, never its content). */
    private const HIDDEN = "ARRAY['user_id', 'sync_version', 'last_device_id', 'raw', 'storage_key']";

    public const SCHEMA_VERSION = 1;

    public static function json(string $userId): string
    {
        $with = $data = $counts = [];

        // Table names come from the constant above, never from the request.
        foreach (self::TABLES as $table) {
            $with[] = "x_{$table} AS (SELECT coalesce(jsonb_agg(to_jsonb(t) - ".self::HIDDEN." ORDER BY t.id), '[]'::jsonb) AS items, count(*) AS n FROM public.{$table} t WHERE t.user_id = ?)";
        }

        // PostgreSQL takes at most 100 arguments per call: 29 tables are 58.
        foreach (self::TABLES as $table) {
            $data[] = "'{$table}', (SELECT items FROM x_{$table})";
            $counts[] = "'{$table}', (SELECT n FROM x_{$table})";
        }

        $sql = 'WITH '.implode(', ', $with)." SELECT json_build_object(
            'format', 'cortex-backup',
            'schema_version', ".self::SCHEMA_VERSION.",
            'exported_at', to_char(now() AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"'),
            'source_user_id', u.id,
            'profile', json_build_object('name', u.name, 'locale', u.locale, 'timezone', u.timezone, 'default_currency', u.default_currency),
            'data', json_build_object(".implode(', ', $data)."),
            'integrity', json_build_object('complete', true, 'counts', json_build_object(".implode(', ', $counts).'))
        )::text AS document FROM public.users u WHERE u.id = ?';

        return DB::selectOne($sql, array_fill(0, count(self::TABLES) + 1, $userId))->document;
    }

    private const CSV_COLUMNS = [
        'id', 'occurred_on', 'kind', 'description', 'amount_cents', 'currency', 'account', 'counter_account',
        'counter_amount_cents', 'category', 'notes',
    ];

    private const CSV_NUMERIC = ['amount_cents', 'counter_amount_cents'];

    /** Live transactions only, for spreadsheets: ';' separated, UTF-8 with BOM. */
    public static function transactionsCsv(string $userId): string
    {
        $rows = DB::select(<<<'SQL'
            SELECT t.id, t.occurred_on, t.kind, t.description, t.amount_cents, a.currency, a.name AS account,
                   b.name AS counter_account, t.counter_amount_cents, coalesce(c.name, c.system_key) AS category, t.notes
              FROM public.transactions t
              LEFT JOIN public.accounts a ON a.user_id = t.user_id AND a.id = t.account_id
              LEFT JOIN public.accounts b ON b.user_id = t.user_id AND b.id = t.counter_account_id
              LEFT JOIN public.categories c ON c.user_id = t.user_id AND c.id = t.category_id
             WHERE t.user_id = ? AND t.deleted_at IS NULL
             ORDER BY t.occurred_on, t.id
            SQL, [$userId]);

        $lines = [implode(';', self::CSV_COLUMNS)];

        foreach ($rows as $row) {
            $lines[] = implode(';', array_map(
                fn (string $column) => in_array($column, self::CSV_NUMERIC, true) ? (string) $row->{$column} : self::cell((string) $row->{$column}),
                self::CSV_COLUMNS,
            ));
        }

        return "\u{FEFF}".implode("\r\n", $lines)."\r\n";
    }

    /** A text cell a spreadsheet would run as a formula gets an apostrophe. */
    public static function cell(string $value): string
    {
        if (preg_match('/^ *[=+\-@\t\r\n\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $value) === 1) {
            $value = "'".$value;
        }

        return '"'.str_replace('"', '""', $value).'"';
    }
}
