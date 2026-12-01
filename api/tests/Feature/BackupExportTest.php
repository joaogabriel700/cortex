<?php

use App\Modules\Backup\Export;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// owner() and as_() come from AccountsCategoriesTest; fullGraph(), entry() from the database tests.

beforeEach(fn () => Cache::flush());

it('exports every table that holds user data', function () {
    $tables = array_column(DB::select(<<<'SQL'
        SELECT c.relname AS name FROM pg_class c
          JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = 'public'
          JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'user_id' AND NOT a.attisdropped
         WHERE c.relkind = 'r' AND c.relname NOT IN ('sessions', 'deleted_accounts', 'user_sync_state')
        SQL), 'name');

    expect(collect(Export::TABLES)->sort()->values()->all())->toBe(collect($tables)->sort()->values()->all());
});

it('gives each user only their own data, without secrets, ending with the integrity block', function () {
    [$user, $browser] = owner($this);
    [$other, $theirs] = owner($this);
    $mine = asUser($user->id, fn () => fullGraph($user->id));
    $foreign = asUser($other->id, fn () => fullGraph($other->id));
    $hash = $user->password;

    $response = $browser->get('/api/v1/backup/export?format=json', as_($user))->assertOk();
    $text = $response->baseResponse->getContent();
    $file = json_decode($text, true, 32, JSON_THROW_ON_ERROR);

    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment; filename="cortex-backup-')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(array_key_last($file))->toBe('integrity')
        ->and($file['source_user_id'])->toBe($user->id)
        ->and(array_keys($file['profile']))->toBe(['name', 'locale', 'timezone', 'default_currency'])
        ->and(array_keys($file['data']))->toBe(Export::TABLES);

    foreach (Export::TABLES as $table) {
        expect($file['data'][$table])->toHaveCount($file['integrity']['counts'][$table], $table);
        expect(collect($file['data'][$table])->pluck('id'))->toContain($mine[$table]);

        foreach ($file['data'][$table] as $item) {
            expect(array_intersect(array_keys($item), ['user_id', 'sync_version', 'raw', 'password']))->toBe([]);
        }
    }

    foreach ([$other->id, $other->email, $user->email, $hash, $user->remember_token ?: 'remember_token', UserFactory::PASSWORD, ...array_values($foreign)] as $secret) {
        // Default records have ids derived from the user, so none is shared by the two files.
        expect(str_contains($text, (string) $secret))->toBeFalse();
    }
});

it('exports live transactions as CSV, with formulas neutralized, and only of the owner', function () {
    [$user, $browser] = owner($this);
    [$other] = owner($this);
    asUser($user->id, function () use ($user) {
        $account = account($user->id);
        entry($user->id, 'expense', 1234, ['account_id' => $account, 'description' => '=1+1;"x" y', 'notes' => '  @cmd']);
        entry($user->id, 'income', 99, ['account_id' => $account, 'description' => 'apagado', 'deleted_at' => now()]);
    });
    asUser($other->id, fn () => entry($other->id, 'expense', 1, ['account_id' => account($other->id), 'description' => 'segredo alheio']));

    $csv = $browser->get('/api/v1/backup/export?format=csv', as_($user))->assertOk()->baseResponse->getContent();

    expect($csv)->toContain('"\'=1+1;""x"" y"')->toContain('"\'  @cmd"')->toContain(';1234;')
        ->not->toContain('apagado')->not->toContain('segredo alheio')
        ->and(substr_count(trim($csv), "\r\n"))->toBe(1)
        ->and(Export::cell('-5'))->toBe('"\'-5"')->and(Export::cell('＝A1'))->toBe('"\'＝A1"')->and(Export::cell('a=b'))->toBe('"a=b"');
});

it('needs a session, the screen account and a known format', function () {
    [$user, $browser] = owner($this);
    [$other] = owner($this);

    (new Tests\Support\Browser($this))->get('/api/v1/backup/export?format=json')->assertUnauthorized();
    $browser->get('/api/v1/backup/export?format=json')->assertUnprocessable();
    $browser->get('/api/v1/backup/export?format=json', as_($other))->assertStatus(409);
    $browser->get('/api/v1/backup/export?format=xml', as_($user))->assertUnprocessable();
});
