<?php

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// owner() and as_() come from the other tests.

beforeEach(fn () => Cache::flush());

function seededCounts(User $user): array
{
    return app(\App\Support\Tenancy\TenantContext::class)->run($user->id, function () use ($user) {
        $counts = [];

        foreach (['accounts', 'categories', 'transactions', 'credit_cards', 'card_purchases', 'recurrences', 'budgets', 'monthly_plans', 'monthly_plan_items',
            'investment_products', 'goals', 'tasks', 'task_checks', 'courses', 'concepts', 'job_applications', 'achievements', 'ideas'] as $table) {
            $counts[$table] = DB::table($table)->where('user_id', $user->id)->count();
        }

        return $counts;
    });
}

it('fills every module with fictional data, once, through the writers of the app', function () {
    [$user, $browser] = owner($this);

    $this->artisan('cortex:demo:seed', ['email' => $user->email])->expectsOutputToContain('Dados de demonstração criados')->assertSuccessful();
    $first = seededCounts($user);

    expect($first['accounts'])->toBe(3)
        ->and($first['credit_cards'])->toBe(2)
        ->and($first['investment_products'])->toBe(3)
        ->and($first['goals'])->toBeGreaterThanOrEqual(5)
        ->and($first['transactions'])->toBeGreaterThan(60)
        ->and($first['card_purchases'])->toBeGreaterThan(15)
        ->and($first['task_checks'])->toBeGreaterThan(40)
        ->and($first['concepts'])->toBe(6)
        ->and($first['job_applications'])->toBe(7);

    // From the 5th on, the salary of the month is already confirmed by its recurrence.
    if ((int) gmdate('j') >= 5) {
        expect(app(\App\Support\Tenancy\TenantContext::class)->run($user->id, fn () => DB::table('transactions')->where('user_id', $user->id)->whereNotNull('recurrence_occurrence_id')->count()))->toBeGreaterThan(0);
    }

    // Running again adds nothing.
    $this->artisan('cortex:demo:seed', ['email' => $user->email])->expectsOutputToContain('Nada a fazer')->assertSuccessful();
    expect(seededCounts($user))->toBe($first);

    // What the screens read answers, with the data in it.
    $today = $browser->get('/api/v1/today', as_($user))->assertOk()->json('data.blocks');
    expect($today['focus_goal']['data']['name'])->toBe('Reserva de emergência')
        ->and(count($today['study_reviews']['data']))->toBeGreaterThanOrEqual(3);
    expect($browser->get('/api/v1/accounts', as_($user))->assertOk()->json('data'))->not->toBeEmpty();
    $browser->get('/api/v1/goals', as_($user))->assertOk();
    $browser->get('/api/v1/finance/months/'.gmdate('Y-m'), as_($user))->assertOk();
});

it('does not touch another user and refuses the real stack and an unknown user', function () {
    [$user] = owner($this);
    [$other] = owner($this);

    $this->artisan('cortex:demo:seed', ['email' => 'nobody@example.test'])->expectsOutputToContain('Usuário não encontrado')->assertFailed();

    $this->artisan('cortex:demo:seed', ['email' => $user->email])->assertSuccessful();
    expect(seededCounts($other)['accounts'])->toBe(0)->and(seededCounts($other)['goals'])->toBe(0);

    $environment = app()['env'];
    app()['env'] = 'production';

    try {
        $this->artisan('cortex:demo:seed', ['email' => $other->email])->expectsOutputToContain('pilha real')->assertFailed();
    } finally {
        app()['env'] = $environment;
    }

    expect(seededCounts($other)['accounts'])->toBe(0);
});
