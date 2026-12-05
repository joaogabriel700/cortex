<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Database integrity before real data. Helpers (asUser, row, account...) and inRolledBackSuperuser
| come from FinanceDatabaseTest.php. No cleanup or account deletion job exists yet: those tests
| run the steps of financas.md §4.2 and §4.5 as app_maintenance, to prove the grants and rules.
*/

function importRow(string $u, string $batch, int $number, array $extra = []): string
{
    return row('import_rows', $u, $extra + ['batch_id' => $batch, 'row_number' => $number, 'dedup_key' => "k{$number}"]);
}

/** One row in each of the 17 synced tables. Returns table => id. */
function fullGraph(string $u): array
{
    $ids = [];
    $ids['accounts'] = account($u);
    $ids['categories'] = row('categories', $u, ['kind' => 'expense', 'name' => 'Cat']);
    $ids['credit_cards'] = card($u);
    $ids['card_invoices'] = invoice($u, $ids['credit_cards']);
    $ids['investment_products'] = product($u);
    $ids['investment_rates'] = row('investment_rates', $u, [
        'product_id' => $ids['investment_products'], 'effective_from' => '2026-01-01', 'annual_rate' => 0.1,
    ]);
    $ids['investment_balance_checks'] = row('investment_balance_checks', $u, [
        'product_id' => $ids['investment_products'], 'checked_on' => '2026-02-01', 'balance_cents' => 10,
    ]);
    $ids['recurrences'] = recurrence($u, 'expense', ['account_id' => $ids['accounts']]);
    $ids['recurrence_occurrences'] = occurrence($u, $ids['recurrences']);
    $ids['monthly_plans'] = row('monthly_plans', $u, ['month' => '2026-02-01']);
    $ids['monthly_plan_items'] = row('monthly_plan_items', $u, [
        'plan_id' => $ids['monthly_plans'], 'kind' => 'expense', 'description' => 'Item', 'amount_cents' => 100,
    ]);
    [$ids['card_purchases'], $parts] = purchase($u, $ids['credit_cards'], $ids['card_invoices'], [100, 100]);
    $ids['card_installments'] = $parts[0];
    $ids['transactions'] = entry($u, 'expense', 500, ['account_id' => $ids['accounts'], 'category_id' => $ids['categories']]);
    $ids['budgets'] = row('budgets', $u, ['category_id' => $ids['categories'], 'month' => '2026-02-01', 'amount_cents' => 1]);
    $ids['import_batches'] = row('import_batches', $u, ['source_format' => 'csv', 'file_name' => 'a.csv', 'file_sha256' => str_repeat('a', 64)]);
    $ids['import_rows'] = importRow($u, $ids['import_batches'], 1, ['status' => 'imported', 'transaction_id' => $ids['transactions']]);

    $ids['tasks'] = row('tasks', $u, ['title' => 'Task', 'kind' => 'routine', 'frequency' => 'daily', 'start_on' => '2026-01-01']);
    $ids['courses'] = row('courses', $u, ['name' => 'Course']);
    $ids['concepts'] = row('concepts', $u, ['title' => 'Concept']);
    $ids['concept_links'] = row('concept_links', $u, ['concept_id' => $ids['concepts'], 'course_id' => $ids['courses']]);
    $ids['goals'] = row('goals', $u, ['name' => 'Goal', 'unit_price_cents' => 100]);
    $ids['goal_links'] = row('goal_links', $u, ['goal_id' => $ids['goals'], 'course_id' => $ids['courses']]);
    $ids['job_applications'] = row('job_applications', $u, ['company' => 'Co']);
    $ids['achievements'] = row('achievements', $u, ['title' => 'A', 'happened_on' => '2026-02-01']);
    $ids['ideas'] = row('ideas', $u, ['content' => 'Idea']);
    $ids['attachments'] = row('attachments', $u, ['application_id' => $ids['job_applications'], 'file_name' => 'cv.pdf',
        'media_type' => 'application/pdf', 'size_bytes' => 10, 'sha256' => str_repeat('a', 64), 'storage_key' => $u.'/'.uid7()]);
    $ids['notification_preferences'] = row('notification_preferences', $u, ['id' => $u]);
    $ids['task_checks'] = row('task_checks', $u, ['task_id' => $ids['tasks'], 'done_on' => '2026-02-01']);

    return $ids;
}

function superuser(Closure $callback): mixed
{
    return asRole('postgres', trim((string) file_get_contents('/run/app-secrets/superuser/password')), $callback);
}

/** app_maintenance through SET ROLE: its password is not mounted in the test container. */
function asMaintenance(Closure $callback): mixed
{
    return superuser(function ($connection) use ($callback) {
        $connection->statement('SET ROLE app_maintenance');

        return $callback($connection);
    });
}

/** A write on a second app_runtime session that gives up quickly if it has to wait for a lock. */
function secondWrite(string $u, Closure $write): mixed
{
    $default = DB::getDefaultConnection();

    return asRole('app_runtime', (string) config('database.connections.pgsql.password'), function () use ($u, $write, $default) {
        DB::setDefaultConnection('app_runtime_test');
        try {
            return asUser($u, function () use ($write) {
                DB::statement("SET LOCAL lock_timeout = '500ms'");

                return $write();
            });
        } finally {
            DB::setDefaultConnection($default);
        }
    });
}

/** Keeps a transaction of $u open on the first session while $during runs. Commits at the end. */
function whileHolding(string $u, Closure $write, Closure $during): void
{
    $first = DB::connection();
    $first->beginTransaction();
    try {
        setContext($u);
        $write();
        $during();
        $first->commit();
    } finally {
        if ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
    }
}

// ---------- concurrency

it('serializes the writes of one user and does not block another user', function () {
    [$a, $b] = [newUser(), newUser()];

    whileHolding($a, fn () => account($a), function () use ($a, $b) {
        expect(fn () => secondWrite($a, fn () => account($a)))->toThrow(PDOException::class, '55P03');
        expect(secondWrite($b, fn () => account($b)))->toBeString();
    });

    expect(secondWrite($a, fn () => account($a)))->toBeString();
    asUser($a, function () {
        $versions = DB::table('accounts')->pluck('sync_version')->all();
        expect($versions)->toHaveCount(2)->and(array_unique($versions))->toHaveCount(2);
    });
});

it('does not let two sessions confirm the same occurrence', function () {
    $u = newUser();
    [$account, $o, $card, $invoice] = asUser($u, function () use ($u) {
        $account = account($u);
        $card = card($u);

        return [$account, occurrence($u, recurrence($u, 'expense', ['account_id' => $account])), $card, invoice($u, $card)];
    });
    $buy = fn () => purchase($u, $card, $invoice, [100], ['recurrence_occurrence_id' => $o]);

    whileHolding($u, fn () => entry($u, 'expense', 100, ['account_id' => $account, 'recurrence_occurrence_id' => $o]),
        fn () => expect(fn () => secondWrite($u, $buy))->toThrow(PDOException::class, '55P03'));

    expect(fn () => secondWrite($u, $buy))->toThrow(PDOException::class, 'link_occurrence_twice');
});

it('does not change the currency while another session is writing to the account', function () {
    $u = newUser();
    $account = asUser($u, fn () => account($u));
    $change = fn () => DB::table('accounts')->where('id', $account)->update(['currency' => 'USD']);

    whileHolding($u, fn () => entry($u, 'expense', 1, ['account_id' => $account]),
        fn () => expect(fn () => secondWrite($u, $change))->toThrow(PDOException::class, '55P03'));

    expect(fn () => secondWrite($u, $change))->toThrow(QueryException::class, 'currency_immutable');
});

// ---------- savepoint

it('isolates an invalid item in a savepoint and keeps the constraints deferred afterwards', function () {
    $u = newUser();
    [$card, $invoice] = asUser($u, function () use ($u) {
        $card = card($u);

        return [$card, invoice($u, $card)];
    });
    $item = fn (Closure $write) => DB::transaction(function () use ($write) {
        $write();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });

    asUser($u, function () use ($u, $card, $invoice, $item) {
        expect(fn () => $item(fn () => purchase($u, $card, $invoice, [100], ['total_cents' => 999, 'description' => 'bad'])))
            ->toThrow(PDOException::class, 'purchase_installments_mismatch');
        // A deferred foreign key also stays inside its savepoint.
        expect(fn () => $item(fn () => entry($u, 'expense', 1, ['account_id' => uid7()])))
            ->toThrow(PDOException::class, 'transactions_account_fk');
        // Passes only if the rules are deferred again: the purchase comes before its installments.
        $item(fn () => purchase($u, $card, $invoice, [50, 50], ['description' => 'good']));
    });

    asUser($u, fn () => expect(DB::table('card_purchases')->pluck('description')->all())->toBe(['good'])
        ->and(DB::table('card_installments')->count())->toBe(2)
        ->and(DB::table('transactions')->count())->toBe(0));
});

it('A1: a context changed inside a savepoint is refused unless the savepoint is rolled back', function () {
    [$u, $other] = [newUser(), newUser()];
    $category = fn () => row('categories', $u, ['kind' => 'expense', 'name' => 'x']);

    // RELEASE keeps the new context, so the rule queued before it refuses the COMMIT.
    expect(fn () => asUser($u, function () use ($category, $other) {
        $category();
        DB::transaction(fn () => setContext($other));
    }))->toThrow(PDOException::class, 'tenant_context_changed');

    asUser($u, function () use ($category, $other) {
        $category();
        try {
            DB::transaction(function () use ($other) {
                setContext($other);
                throw new RuntimeException('undo');
            });
        } catch (RuntimeException) {
        }
    });

    asUser($u, fn () => expect(DB::table('categories')->count())->toBe(1));
});

// ---------- preconditions of migration 000100 (R1 is in FinanceDatabaseTest)

it('refuses to migrate when a precondition is broken', function (array $sabotage, string $message, bool $asOwner = true) {
    inRolledBackSuperuser(function () use ($sabotage, $message, $asOwner) {
        foreach ($sabotage as $statement) {
            DB::statement($statement);
        }
        if ($asOwner) {
            DB::statement('SET LOCAL ROLE app_owner');
        }
        $migration = require database_path('migrations/2026_11_26_000100_create_cents_domain.php');

        expect(fn () => $migration->up())->toThrow(QueryException::class, $message);
    });
})->with([
    'not run as the owner' => [[], 'rode as migrations como app_owner', false],
    'missing role' => [['ALTER ROLE app_maintenance RENAME TO renamed_role'], 'faltam papeis'],
    'elevated role' => [['ALTER ROLE app_runtime CREATEDB'], 'nenhum papel do app pode ter'],
    'app_auth can log in' => [['ALTER ROLE app_auth LOGIN'], 'app_auth deve ser NOLOGIN'],
    'owner cannot set app_auth' => [['REVOKE app_auth FROM app_owner'], 'falta no init'],
    'runtime is a member' => [['CREATE ROLE intruder', 'GRANT intruder TO app_runtime'], 'nao podem ser membros'],
    'schema of another owner' => [['ALTER SCHEMA public OWNER TO postgres'], 'precisa ser dono'],
    'another user of app_auth' => [['CREATE ROLE intruder', 'GRANT app_auth TO intruder WITH SET TRUE'], 'so app_owner pode usar app_auth'],
    'owner is a member' => [['CREATE ROLE intruder', 'GRANT intruder TO app_owner'], 'app_owner nao pode ser membro'],
    'default privileges' => [['ALTER DEFAULT PRIVILEGES FOR ROLE app_owner GRANT SELECT ON TABLES TO PUBLIC'], 'privilegios padrao'],
]);

// ---------- immutable columns

it('locks id, user_id and created_at on every synced table', function () {
    $locked = array_column(DB::select(<<<'SQL'
        SELECT c.relname FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid
         WHERE t.tgname = c.relname || '_immutable_std'
        SQL), 'relname');
    expect($locked)->toEqualCanonicalizing(SYNC_TABLES);

    [$u, $other] = [newUser(), newUser()];
    $ids = asUser($u, fn () => fullGraph($u));

    foreach (SYNC_TABLES as $table) {
        foreach (['id' => uid7(), 'user_id' => $other, 'created_at' => '2000-01-01'] as $column => $value) {
            expect(fn () => asUser($u, fn () => DB::table($table)->where('id', $ids[$table])->update([$column => $value])))
                ->toThrow(QueryException::class, 'column_immutable', "{$table}.{$column}");
        }
    }
});

it('locks the columns that identify or classify a record', function () {
    $u = newUser();
    $ids = asUser($u, fn () => fullGraph($u));
    $changes = [
        'card_installments' => ['purchase_id' => uid7(), 'number' => 50],
        'card_invoices' => ['card_id' => uid7(), 'reference_month' => '2027-01-01'],
        'categories' => ['system_key' => 'x.y', 'kind' => 'income'],
        'recurrences' => ['kind' => 'income'],
        'recurrence_occurrences' => ['recurrence_id' => uid7(), 'scheduled_on' => '2027-01-01'],
        'budgets' => ['category_id' => uid7(), 'month' => '2027-01-01', 'currency' => 'USD'],
        'monthly_plans' => ['month' => '2027-01-01', 'currency' => 'USD'],
        'investment_rates' => ['product_id' => uid7(), 'effective_from' => '2027-01-01'],
        'investment_balance_checks' => ['product_id' => uid7(), 'checked_on' => '2027-01-01'],
    ];

    foreach ($changes as $table => $columns) {
        foreach ($columns as $column => $value) {
            $query = fn () => DB::table($table)->where('id', $ids[$table]);
            expect(fn () => asUser($u, fn () => $query()->update([$column => $value])))
                ->toThrow(QueryException::class, 'column_immutable', "{$table}.{$column}");
            // Sending the same value again is not a change.
            expect(asUser($u, fn () => $query()->update([$column => $query()->value($column)])))->toBe(1);
        }
    }

    // The same rule applies through an upsert.
    expect(fn () => asUser($u, fn () => DB::table('budgets')->upsert(
        [['id' => $ids['budgets'], 'user_id' => $u, 'category_id' => $ids['categories'], 'month' => '2027-05-01', 'amount_cents' => 2]],
        ['id'], ['month'],
    )))->toThrow(QueryException::class, 'column_immutable');
});

// ---------- items 4 to 6 of the API contract

it('item 4: an imported row has exactly one of the seven links, of the same user', function () {
    [$u, $other] = [newUser(), newUser()];
    $ids = asUser($u, fn () => fullGraph($u));
    $foreign = asUser($other, fn () => fullGraph($other));
    $links = [
        'transaction_id' => 'transactions', 'card_installment_id' => 'card_installments',
        'balance_check_id' => 'investment_balance_checks', 'investment_product_id' => 'investment_products',
        'monthly_plan_item_id' => 'monthly_plan_items', 'budget_id' => 'budgets', 'monthly_plan_id' => 'monthly_plans',
    ];
    $batch = $ids['import_batches'];
    $number = 10;
    $insert = function (array $values) use ($u, $batch, &$number) {
        $number++;
        $line = $number;

        return fn () => asUser($u, fn () => importRow($u, $batch, $line, $values + ['status' => 'matched']));
    };

    foreach ($links as $column => $table) {
        expect($insert([$column => $ids[$table]])())->toBeString();
        expect($insert([$column => $foreign[$table]]))->toThrow(PDOException::class, '23503', $column);
        expect($insert([$column => $ids[$table], 'status' => 'purged']))->toThrow(QueryException::class, 'import_rows_purged_target_check');
    }
    expect($insert([]))->toThrow(QueryException::class, 'import_rows_done_target_check');
    expect($insert(['budget_id' => $ids['budgets'], 'monthly_plan_id' => $ids['monthly_plans'], 'status' => 'pending']))
        ->toThrow(QueryException::class, 'import_rows_single_target_check');
});

it('item 5: keeps only the last four digits of a card', function () {
    $u = newUser();
    $save = fn (?string $value) => fn () => asUser($u, fn () => card($u, ['last_four' => $value]));

    expect($save(null)())->toBeString()->and($save('0042')())->toBeString();
    foreach (['123', '12a4', '1 34'] as $invalid) {
        expect($save($invalid))->toThrow(QueryException::class, '23514');
    }
    expect($save('4111111111111111'))->toThrow(QueryException::class, '22001');
});

it('item 6: a recurrence is deleted only together with its occurrences', function () {
    $u = newUser();
    [$r, $o] = asUser($u, function () use ($u) {
        $r = recurrence($u, 'expense', ['account_id' => account($u)]);

        return [$r, occurrence($u, $r)];
    });

    // Parent first, children after: the rule is judged at COMMIT.
    asUser($u, function () use ($r, $o) {
        softDelete('recurrences', $r);
        softDelete('recurrence_occurrences', $o);
    });
    $revive = fn (string $table, string $id) => DB::table($table)->where('id', $id)->update(['deleted_at' => null]);

    expect(fn () => asUser($u, fn () => $revive('recurrence_occurrences', $o)))
        ->toThrow(PDOException::class, 'recurrence_has_live_occurrences');
    asUser($u, function () use ($revive, $r, $o) {
        $revive('recurrence_occurrences', $o);
        $revive('recurrences', $r);
    });
});

// ---------- cleanup and account deletion as app_maintenance (B1, B2, M5)

it('B1: app_maintenance has only the privileges the jobs need', function () {
    asMaintenance(function ($maintenance) {
        foreach ([
            'update transactions set amount_cents = 1',
            'insert into accounts (id, user_id) values (gen_random_uuid(), gen_random_uuid())',
            'delete from user_sync_state',
            'update import_rows set dedup_key = $$x$$',
            'select password from users',
            'update users set name = $$x$$',
            'select * from deleted_accounts',
            'update deleted_accounts set deleted_at = now()',
            'delete from deleted_accounts',
            'truncate deleted_accounts',
            'truncate transactions',
        ] as $statement) {
            expect(fn () => $maintenance->statement($statement))->toThrow(QueryException::class, 'permission denied', $statement);
        }
    });
});

it('B2: the sync counter cannot go back, and the runtime cannot move the purge cursor', function () {
    $u = newUser();
    asUser($u, fn () => account($u));
    $update = fn (array $values) => fn () => asUser($u, fn () => DB::table('user_sync_state')->where('user_id', $u)->update($values));

    expect($update(['last_version' => 0]))->toThrow(QueryException::class, 'sync_cursor_rollback');
    expect($update(['purged_through_version' => 1]))->toThrow(QueryException::class, 'permission denied');
    expect(fn () => asUser($u, fn () => DB::table('user_sync_state')->where('user_id', $u)->delete()))
        ->toThrow(QueryException::class, 'permission denied');

    asMaintenance(fn ($m) => expect(fn () => $m->update('update user_sync_state set last_version = 0 where user_id = ?', [$u]))
        ->toThrow(QueryException::class, 'sync_cursor_rollback'));
});

it('M5: the cleanup purges imported rows and only unlinks the others', function () {
    $u = newUser();
    [$rows, $batch, $account] = asUser($u, function () use ($u) {
        $account = account($u);
        $batch = row('import_batches', $u, ['source_format' => 'csv', 'file_name' => 'a.csv', 'file_sha256' => str_repeat('b', 64)]);
        $rows = [];
        foreach (['imported', 'matched', 'pending', 'duplicate', 'ignored', 'error'] as $i => $status) {
            $tx = entry($u, 'expense', 100, ['account_id' => $account]);
            $rows[$status] = importRow($u, $batch, $i + 1, [
                'status' => $status, 'transaction_id' => $tx, 'account_id' => $account, 'raw' => '{"memo":"x"}',
            ]);
            DB::table('transactions')->where('id', $tx)->update(['deleted_at' => now()->subDays(200)]);
        }

        return [$rows, $batch, $account];
    });

    foreach (['pending', 'duplicate', 'ignored', 'error'] as $status) {
        expect(fn () => asUser($u, fn () => DB::table('import_rows')->where('id', $rows[$status])->update(['status' => 'purged', 'transaction_id' => null])))
            ->toThrow(QueryException::class, 'import_row_never_imported');
    }

    asMaintenance(fn ($m) => $m->transaction(function () use ($m, $u) {
        $m->select('select 1 from user_sync_state where user_id = ? for update', [$u]);
        $old = "select id from transactions where user_id = ? and deleted_at < now() - interval '180 days'";
        $m->update("update import_rows set status = 'purged', transaction_id = null, raw = null, external_id = null,
            description = null, amount_cents = null, occurred_on = null
            where user_id = ? and status in ('imported', 'matched') and transaction_id in ({$old})", [$u, $u]);
        $m->update("update import_rows set transaction_id = null where user_id = ? and transaction_id in ({$old})", [$u, $u]);
        expect($m->delete("delete from transactions where user_id = ? and deleted_at < now() - interval '180 days'", [$u]))->toBe(6);
        $m->update('update user_sync_state set purged_through_version = last_version where user_id = ?', [$u]);
    }));

    asUser($u, function () use ($rows) {
        foreach ($rows as $status => $id) {
            $row = DB::table('import_rows')->where('id', $id)->first();
            $imported = in_array($status, ['imported', 'matched'], true);
            expect($row->status)->toBe($imported ? 'purged' : $status)
                ->and($row->transaction_id)->toBeNull()
                ->and($row->raw === null)->toBe($imported);
        }
    });

    // Reimporting: the purged key still blocks; the key of a former suggestion is free.
    $reimport = fn (int $key) => fn () => asUser($u, fn () => importRow($u, $batch, 20 + $key, [
        'dedup_key' => "k{$key}", 'account_id' => $account, 'status' => 'imported',
        'transaction_id' => entry($u, 'expense', 100, ['account_id' => $account]),
    ]));
    expect($reimport(1))->toThrow(PDOException::class, 'import_dedup_account_uq');
    expect($reimport(3)())->toBeString();
});

it('deletes a due account completely, atomically, without touching another user', function () {
    [$u, $other] = [newUser(), newUser()];
    asUser($u, fn () => fullGraph($u));
    asUser($other, fn () => fullGraph($other));
    $count = fn (string $user) => superuser(fn ($su) => collect([...SYNC_TABLES, 'user_sync_state'])
        ->mapWithKeys(fn ($table) => [$table => $su->table($table)->where('user_id', $user)->count()])->all());
    $kept = $count($other);
    $deleteWithoutFilter = fn () => asMaintenance(fn ($m) => $m->delete('delete from users where id = ?', [$u]));

    // The policy alone protects accounts not requested or still inside the grace period.
    expect($deleteWithoutFilter())->toBe(0);
    asUser($u, fn () => DB::table('users')->where('id', $u)->update(['deletion_requested_at' => now()]));
    expect($deleteWithoutFilter())->toBe(0);
    ownerUpdatesUser($u, "deletion_requested_at = now() - interval '31 days'");
    expect(fn () => asUser($u, fn () => DB::table('users')->where('id', $u)->delete()))->toThrow(QueryException::class, 'permission denied');

    $run = fn (bool $commit) => asMaintenance(function ($m) use ($u, $commit) {
        $m->beginTransaction();
        $m->select('select 1 from user_sync_state where user_id = ? for update', [$u]);
        expect($m->delete("delete from users where id = ? and deletion_requested_at <= now() - interval '30 days'", [$u]))->toBe(1);
        $m->insert('insert into deleted_accounts (user_id) values (?)', [$u]);
        $commit ? $m->commit() : $m->rollBack();
    });
    $recorded = fn () => DB::table('deleted_accounts')->where('user_id', $u)->exists();

    $run(false);
    expect($recorded())->toBeFalse()->and(array_sum($count($u)))->toBeGreaterThan(0);

    $run(true);
    expect($recorded())->toBeTrue()
        ->and(array_sum($count($u)))->toBe(0)
        ->and($count($other))->toBe($kept);
    // Reload after a restore: repeated ids are ignored with INSERT only.
    expect(asMaintenance(fn ($m) => $m->affectingStatement('insert into deleted_accounts (user_id) values (?) on conflict do nothing', [$u])))->toBe(0);
    foreach (['insert into deleted_accounts (user_id) values (gen_random_uuid())', 'delete from deleted_accounts', 'truncate deleted_accounts'] as $statement) {
        expect(fn () => DB::statement($statement))->toThrow(QueryException::class, 'permission denied');
    }
});

// ---------- ported from the model validation (delivery 1: accounts, categories, entries)

it('refuses entries with an invalid shape', function (Closure $write, string $constraint) {
    $u = newUser();
    expect(fn () => asUser($u, function () use ($u, $write) {
        $account = account($u);
        $income = row('categories', $u, ['kind' => 'income', 'name' => 'i']);
        $expense = row('categories', $u, ['kind' => 'expense', 'name' => 'e']);
        $write($u, $account, $income, $expense);
    }))->toThrow(PDOException::class, $constraint);
})->with([
    'expense with income category' => [fn ($u, $a, $in, $out) => entry($u, 'expense', 1, ['account_id' => $a, 'category_id' => $in]), 'transactions_category_fk'],
    'transfer to the same account' => [fn ($u, $a) => entry($u, 'transfer', 1, ['account_id' => $a, 'counter_account_id' => $a]), 'transactions_shape_check'],
    'transfer with category' => [fn ($u, $a, $in, $out) => entry($u, 'transfer', 1, ['account_id' => $a, 'counter_account_id' => account($u), 'category_id' => $out]), '23514'],
    'negative amount' => [fn ($u, $a) => entry($u, 'expense', -1, ['account_id' => $a]), 'transactions_amount_cents_check'],
    'zero amount' => [fn ($u, $a) => entry($u, 'expense', 0, ['account_id' => $a]), 'transactions_amount_cents_check'],
    'amount beyond the safe integer' => [fn ($u, $a) => entry($u, 'expense', 9007199254740992, ['account_id' => $a]), 'cents_check'],
    'income without account' => [fn ($u) => entry($u, 'income', 1), 'transactions_shape_check'],
    'subcategory of another kind' => [fn ($u, $a, $in, $out) => row('categories', $u, ['kind' => 'income', 'name' => 's', 'parent_id' => $out]), 'categories_parent_fk'],
]);

it('refuses references to the records of another user', function (string $column, string $constraint) {
    [$u, $other] = [newUser(), newUser()];
    [$theirAccount, $theirCategory] = asUser($other, fn () => [account($other), row('categories', $other, ['kind' => 'expense', 'name' => 'c'])]);
    $value = $column === 'category_id' ? $theirCategory : $theirAccount;

    expect(fn () => asUser($u, function () use ($u, $column, $value) {
        $kind = $column === 'counter_account_id' ? 'transfer' : 'expense';
        $account = $column === 'account_id' ? $value : account($u);
        entry($u, $kind, 1, [$column => $value] + ['account_id' => $account]);
    }))->toThrow(PDOException::class, $constraint);
})->with([
    ['account_id', 'transactions_account_fk'],
    ['counter_account_id', 'transactions_counter_account_fk'],
    ['category_id', 'transactions_category_fk'],
]);

it('gives each write of a user a new sync_version, ignoring the one sent', function () {
    $u = newUser();
    $account = asUser($u, fn () => account($u, 'BRL', ['sync_version' => 999999]));
    $version = fn () => asUser($u, fn () => (int) DB::table('accounts')->where('id', $account)->value('sync_version'));
    $first = $version();
    asUser($u, fn () => DB::table('accounts')->where('id', $account)->update(['sync_version' => 0, 'name' => 'n']));

    expect($first)->toBeLessThan(999999)->and($version())->toBeGreaterThan($first)->and(lastVersion($u))->toBe($version());
});

it('protects users and the login function', function () {
    [$u, $other] = [newUser(), newUser()];

    expect(DB::table('users')->count())->toBe(0)->and(DB::table('users')->update(['name' => 'x']))->toBe(0);
    asUser($u, fn () => expect(DB::table('users')->pluck('id')->all())->toBe([$u]));

    $lookup = fn (string $email) => array_column(DB::select('select id from auth_lookup_by_email(?)', [$email]), 'id');
    expect($lookup(strtoupper("{$other}@example.test")))->toBe([$other])
        ->and($lookup('%@example.test'))->toBe([]);

    expect(fn () => DB::statement('SET ROLE app_auth'))->toThrow(QueryException::class, 'permission denied');
    foreach (['is_demo' => true, 'id' => uid7()] as $column => $value) {
        expect(fn () => asUser($u, fn () => DB::table('users')->where('id', $u)->update([$column => $value])))
            ->toThrow(QueryException::class, 'permission denied');
    }
});

it('does not let the runtime delete rows, and needs no extension', function () {
    foreach ([...SYNC_TABLES, 'users'] as $table) {
        expect(fn () => DB::statement("delete from {$table}"))->toThrow(QueryException::class, 'permission denied', $table);
    }
    expect(array_column(DB::select('select extname from pg_extension'), 'extname'))->toBe(['plpgsql']);
});
