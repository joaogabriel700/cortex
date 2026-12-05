<?php

use App\Auth\TenantUserProvider;
use App\Models\User;
use App\Providers\AuthServiceProvider;
use App\Support\Tenancy\TenantContext;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\Browser;

beforeEach(fn () => Cache::flush()); // rate limit counters live in the cache table

function person(array $attributes = []): User
{
    return User::factory()->createAsTenant($attributes);
}

function stored(User $user): object
{
    return app(TenantContext::class)->run($user->id, fn () => DB::table('users')->where('id', $user->id)->first());
}

function sessionRows(User $user): int
{
    return DB::connection('pgsql_infra')->table('sessions')->where('user_id', $user->id)->count();
}

it('signs in and returns the session of the contract', function () {
    $user = person();
    $browser = new Browser($this);

    $response = $browser->signIn(Str::upper($user->email), UserFactory::PASSWORD);

    $response->assertOk()
        ->assertJsonPath('data.user.id', $user->id)
        ->assertJsonPath('data.user.email', $user->email)
        ->assertJsonPath('data.user.is_demo', false)
        ->assertJsonPath('data.deletion', ['requested_at' => null, 'scheduled_for' => null])
        ->assertJsonPath('data.schema_version', 1)
        ->assertJsonPath('data.sync', ['last_version' => 0, 'purged_through_version' => 0])
        ->assertJsonMissingPath('data.user.password');

    $cookie = collect($response->headers->getCookies())->keyBy->getName();
    expect($cookie->get('cortex_session')->isHttpOnly())->toBeTrue()
        ->and($cookie->get('cortex_session')->getSameSite())->toBe('lax')
        ->and($cookie->keys()->filter(fn ($name) => str_starts_with($name, 'remember_')))->toBeEmpty()
        ->and(sessionRows($user))->toBe(1);

    $browser->get('/api/v1/auth/session')->assertOk()->assertJsonPath('data.user.id', $user->id);
});

it('changes the session id on sign in and destroys the old one', function () {
    $user = person();
    $browser = new Browser($this);
    $browser->get('/sanctum/csrf-cookie');
    $before = $browser->cookies;

    $browser->post('/api/v1/auth/login', ['email' => $user->email, 'password' => UserFactory::PASSWORD])->assertOk();

    expect($browser->cookies['cortex_session'])->not->toBe($before['cortex_session']);

    $stale = new Browser($this);
    $stale->cookies = $before;
    $stale->get('/api/v1/auth/session')->assertUnauthorized();
});

it('answers a wrong password and an unknown e-mail the same way', function () {
    $user = person();

    $wrong = (new Browser($this))->signIn($user->email, 'not-the-password');
    $unknown = (new Browser($this))->signIn('nobody@example.test', 'not-the-password');

    foreach ([$wrong, $unknown] as $response) {
        $response->assertStatus(422)->assertHeader('Content-Type', 'application/problem+json');
    }

    $strip = fn ($response) => collect($response->json())->except('request_id')->all();
    expect($strip($wrong))->toBe($strip($unknown))->toBe([
        'type' => 'urn:cortex:problem:invalid_credentials',
        'title' => 'E-mail ou senha incorretos',
        'status' => 422,
        'code' => 'invalid_credentials',
    ]);
    expect(sessionRows($user))->toBe(0);
});

it('checks a password even when the user does not exist', function () {
    $provider = auth()->createUserProvider('users');

    expect($provider)->toBeInstanceOf(TenantUserProvider::class)
        ->and($provider->passwordMatches(null, 'whatever-password'))->toBeFalse()
        ->and(Hash::info(Cache::get('auth.dummy-hash.'.config('hashing.bcrypt.rounds')))['options']['cost'])
        ->toBe((int) config('hashing.bcrypt.rounds'));
});

it('validates the fields, refuses unknown ones and never echoes the password', function () {
    $browser = new Browser($this);
    $browser->get('/sanctum/csrf-cookie');

    $response = $browser->post('/api/v1/auth/login', ['email' => 'x', 'remember' => true], ['Accept-Language' => 'en']);

    $response->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('title', 'Check the submitted data')
        ->assertHeader('Content-Language', 'en');
    expect(collect($response->json('errors'))->pluck('code', 'field')->all())
        ->toBe(['email' => 'email', 'password' => 'required', 'remember' => 'prohibited']);

    $browser->post('/api/v1/auth/login', ['email' => ['a'], 'password' => str_repeat('s3cret-', 40)])
        ->assertStatus(422)->assertDontSee('s3cret-');
});

it('never rewrites the password hash on sign in', function () {
    // A hash with another cost is what would trigger a rehash.
    $hash = password_hash(UserFactory::PASSWORD, PASSWORD_BCRYPT, ['cost' => 5]);
    $user = person();
    app(TenantContext::class)->run($user->id, fn () => DB::table('users')->where('id', $user->id)->update(['password' => $hash]));
    config(['hashing.bcrypt.verify' => false]);

    (new Browser($this))->signIn($user->email, UserFactory::PASSWORD)->assertOk();

    expect(config('hashing.rehash_on_login'))->toBeFalse()
        ->and(stored($user)->password)->toBe($hash);
});

it('fills a missing remember_token once and never replaces it', function () {
    $user = person();
    app(TenantContext::class)->run($user->id, fn () => DB::table('users')->where('id', $user->id)->update(['remember_token' => null]));

    $first = new Browser($this);
    $first->signIn($user->email, UserFactory::PASSWORD)->assertOk();
    $token = stored($user)->remember_token;
    (new Browser($this))->signIn($user->email, UserFactory::PASSWORD)->assertOk();

    expect($token)->not->toBeNull()->and(stored($user)->remember_token)->toBe($token);
    $first->get('/api/v1/auth/session')->assertOk();
});

it('requires the CSRF token on every write', function (array $headers) {
    $user = person();
    $browser = new Browser($this);
    $browser->get('/sanctum/csrf-cookie');
    $credentials = ['email' => $user->email, 'password' => UserFactory::PASSWORD];

    $browser->send('POST', '/api/v1/auth/login', $credentials, $headers)
        ->assertStatus(419)->assertJsonPath('code', 'csrf_token_mismatch');

    expect(sessionRows($user))->toBe(0);

    $browser->post('/api/v1/auth/login', $credentials)->assertOk();
    $browser->send('POST', '/api/v1/auth/logout', [], $headers)->assertStatus(419);
    $browser->get('/api/v1/auth/session')->assertOk();
})->with([
    'no token' => [[]],
    'wrong token' => [['X-XSRF-TOKEN' => 'forged']],
    // The framework alone would let this one through.
    'same origin without a token' => [['Sec-Fetch-Site' => 'same-origin']],
]);

it('gives no session to requests that do not come from the web app', function (?string $origin) {
    $user = person();

    (new Browser($this, $origin))->send('POST', '/api/v1/auth/login', ['email' => $user->email, 'password' => UserFactory::PASSWORD])
        ->assertForbidden()->assertJsonPath('code', 'forbidden');

    $signedIn = new Browser($this);
    $signedIn->signIn($user->email, UserFactory::PASSWORD)->assertOk();
    $foreign = new Browser($this, $origin);
    $foreign->cookies = $signedIn->cookies;
    $foreign->get('/api/v1/auth/session')->assertUnauthorized();
})->with(['no origin' => [null], 'another origin' => ['https://example.com']]);

it('answers 401 without a session, also to a bearer token', function () {
    $this->getJson('/api/v1/auth/session')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'unauthenticated')
        ->assertHeader('Content-Type', 'application/problem+json');

    (new Browser($this))->get('/api/v1/auth/session', ['Authorization' => 'Bearer 1|forged'])->assertUnauthorized();
});

it('answers the 401 Problem to a client that does not ask for JSON', function (?string $accept) {
    $this->call('GET', '/api/v1/auth/session', server: ['HTTP_ACCEPT' => $accept])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'unauthenticated')
        ->assertHeader('Content-Type', 'application/problem+json');
})->with(['no Accept header' => [null], 'a browser Accept header' => ['text/html']]);

it('renames only the signed-in user, never the e-mail', function () {
    $user = person();
    $other = person();
    $browser = new Browser($this);
    $browser->signIn($user->email, UserFactory::PASSWORD)->assertOk();
    $latch = ['X-Cortex-User' => $user->id];
    $patch = fn (array $body, array $headers) => $browser->send('PATCH', '/api/v1/account/profile', $body, $headers + $browser->csrf());

    $patch(['name' => 'Novo Nome'], $latch)->assertOk()->assertJsonPath('data.user.name', 'Novo Nome');
    $patch(['name' => '  '], $latch)->assertUnprocessable();
    $patch(['name' => str_repeat('a', 121)], $latch)->assertUnprocessable();
    $patch(['name' => 'X', 'email' => 'x@example.com'], $latch)->assertUnprocessable();
    $patch(['name' => 'X'], ['X-Cortex-User' => $other->id])->assertStatus(409);

    $browser->get('/api/v1/auth/session')->assertJsonPath('data.user.name', 'Novo Nome')->assertJsonPath('data.user.email', $user->email);
    $second = new Browser($this);
    $second->signIn($other->email, UserFactory::PASSWORD)->assertOk()->assertJsonPath('data.user.name', $other->name);
});

it('ends a session after 14 days without use, and 14 days after sign in even if used every day', function () {
    $user = person();
    $browser = new Browser($this);
    $browser->signIn($user->email, UserFactory::PASSWORD)->assertOk();

    expect(config('session.lifetime'))->toBe(14 * 24 * 60)->and(config('session.absolute_lifetime'))->toBe(14 * 24 * 60)
        ->and(config('session.expire_on_close'))->toBeFalse();

    // Used every day, as the alerts do: still signed in on day 13.
    foreach (range(1, 13) as $ignored) {
        $this->travel(1)->days();
        $browser->get('/api/v1/notifications')->assertOk();
    }
    $this->travel(24 * 60 - 5)->minutes();
    $browser->get('/api/v1/auth/session')->assertOk();
    $this->travel(10)->minutes();
    $browser->get('/api/v1/auth/session')->assertUnauthorized();
    $browser->get('/api/v1/notifications')->assertUnauthorized();

    // Signing in again starts a new period; a gap longer than 14 days also ends it.
    $browser->signIn($user->email, UserFactory::PASSWORD)->assertOk();
    $browser->get('/api/v1/auth/session')->assertOk();
    $this->travel(14 * 24 * 60 + 5)->minutes();
    $browser->get('/api/v1/auth/session')->assertUnauthorized();
});

it('signs out only the current device', function () {
    $user = person();
    [$laptop, $phone] = [new Browser($this), new Browser($this)];
    $laptop->signIn($user->email, UserFactory::PASSWORD)->assertOk();
    $phone->signIn($user->email, UserFactory::PASSWORD)->assertOk();
    $token = stored($user)->remember_token;
    $oldCookies = $laptop->cookies;

    $laptop->post('/api/v1/auth/logout')->assertNoContent();

    $laptop->get('/api/v1/auth/session')->assertUnauthorized();
    $replay = new Browser($this);
    $replay->cookies = $oldCookies;
    $replay->get('/api/v1/auth/session')->assertUnauthorized();
    $phone->get('/api/v1/auth/session')->assertOk();
    expect(stored($user)->remember_token)->toBe($token)->and(sessionRows($user))->toBe(1);
});

it('revokes every session when remember_token changes, even if the rows remain', function () {
    $user = person();
    $browser = new Browser($this);
    $browser->signIn($user->email, UserFactory::PASSWORD)->assertOk();

    app(TenantContext::class)->run($user->id, fn () => DB::table('users')->where('id', $user->id)->update(['remember_token' => Str::random(60)]));

    expect(sessionRows($user))->toBe(1);
    $browser->get('/api/v1/auth/session')->assertUnauthorized();
});

it('ends the previous session when another user signs in on the same device', function () {
    [$first, $second] = [person(), person()];
    $browser = new Browser($this);
    $browser->signIn($first->email, UserFactory::PASSWORD)->assertOk();

    $browser->post('/api/v1/auth/login', ['email' => $second->email, 'password' => UserFactory::PASSWORD])->assertOk();

    $browser->get('/api/v1/auth/session')->assertJsonPath('data.user.id', $second->id);
    expect(sessionRows($first))->toBe(0);
});

it('limits sign in to 5 attempts a minute per e-mail and address', function () {
    $user = person();
    $browser = new Browser($this);

    foreach ([$user->email, Str::upper($user->email), " {$user->email} ", $user->email, $user->email] as $email) {
        $browser->signIn($email, 'not-the-password')->assertStatus(422);
    }

    $blocked = $browser->signIn($user->email, UserFactory::PASSWORD);
    $blocked->assertStatus(429)->assertJsonPath('code', 'too_many_requests')->assertHeader('Retry-After');

    // Another address is not blocked by it.
    (new Browser($this, ip: '203.0.113.9'))->signIn($user->email, UserFactory::PASSWORD)->assertOk();

    $this->travel(61)->seconds();
    $browser->signIn($user->email, UserFactory::PASSWORD)->assertOk();
});

it('limits sign in to 20 attempts a minute per address', function () {
    $browser = new Browser($this, ip: '198.51.100.7');

    foreach (range(1, 20) as $i) {
        $browser->signIn("nobody{$i}@example.test", 'not-the-password')->assertStatus(422);
    }

    $browser->signIn('nobody21@example.test', 'not-the-password')->assertStatus(429);
});

it('counts a whole IPv6 /64 as one address', function () {
    expect(AuthServiceProvider::network('2001:db8:1:2:aaaa::1'))->toBe(AuthServiceProvider::network('2001:db8:1:2:ffff::9'))
        ->and(AuthServiceProvider::network('2001:db8:1:3::1'))->not->toBe(AuthServiceProvider::network('2001:db8:1:2::1'))
        ->and(AuthServiceProvider::network('::ffff:203.0.113.5'))->toBe('203.0.113.5')
        ->and(AuthServiceProvider::network('203.0.113.5'))->toBe('203.0.113.5');
});

it('exposes only the routes built so far', function () {
    $routes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1'))
        ->map(fn ($route) => $route->methods()[0].' '.$route->uri());

    expect($routes->sort()->values()->all())->toBe(collect([
        'DELETE api/v1/card-purchases/{id}', 'GET api/v1/card-invoices/{id}', 'GET api/v1/card-purchases/{id}',
        'GET api/v1/cards', 'GET api/v1/cards/{id}', 'GET api/v1/cards/{id}/invoices',
        'POST api/v1/card-purchases', 'POST api/v1/cards', 'PUT api/v1/cards/{id}',
        'DELETE api/v1/cards/{id}', 'PUT api/v1/card-invoices/{id}', 'PUT api/v1/card-purchases/{id}',
        'DELETE api/v1/budgets/{id}', 'GET api/v1/budgets', 'GET api/v1/finance/months/{month}', 'POST api/v1/budgets/copy',
        'PUT api/v1/budgets/{id}',
        'POST api/v1/imports/sheet/inspect', 'POST api/v1/imports/sheet',
        'GET api/v1/attachments', 'POST api/v1/attachments', 'GET api/v1/attachments/{id}/file', 'DELETE api/v1/attachments/{id}',
        'POST api/v1/courses/{id}/plan',
        'POST api/v1/simulations/compound', 'GET api/v1/goals/{id}/projection',
        'GET api/v1/monthly-plan-items/{id}/candidates', 'PUT api/v1/monthly-plan-items/{id}/fulfilment', 'DELETE api/v1/monthly-plan-items/{id}/fulfilment',
        'GET api/v1/monthly-plans/{month}', 'PUT api/v1/monthly-plans/{month}', 'POST api/v1/monthly-plan-items', 'PUT api/v1/monthly-plan-items/{id}', 'DELETE api/v1/monthly-plan-items/{id}',
        'POST api/v1/card-purchases/{id}/anticipate',
        'GET api/v1/notifications', 'PATCH api/v1/notification-preferences',
        'GET api/v1/backup/export',
        'POST api/v1/account/password',
        'GET api/v1/job-applications', 'POST api/v1/job-applications', 'PUT api/v1/job-applications/{id}', 'DELETE api/v1/job-applications/{id}', 'GET api/v1/achievements', 'POST api/v1/achievements', 'PUT api/v1/achievements/{id}', 'DELETE api/v1/achievements/{id}', 'GET api/v1/ideas', 'POST api/v1/ideas', 'PUT api/v1/ideas/{id}', 'DELETE api/v1/ideas/{id}',
        'POST api/v1/ideas/{id}/convert',
        'GET api/v1/courses', 'POST api/v1/courses', 'PUT api/v1/courses/{id}', 'DELETE api/v1/courses/{id}',
        'GET api/v1/concepts', 'POST api/v1/concepts', 'PUT api/v1/concepts/{id}', 'DELETE api/v1/concepts/{id}',
        'POST api/v1/concepts/{id}/review',
        'GET api/v1/tasks', 'GET api/v1/tasks/calendar', 'GET api/v1/tasks/day', 'GET api/v1/tasks/routines', 'POST api/v1/tasks', 'PUT api/v1/tasks/{id}',
        'PUT api/v1/tasks/{id}/done', 'DELETE api/v1/tasks/{id}',
        'GET api/v1/imports', 'POST api/v1/imports', 'POST api/v1/imports/inspect', 'DELETE api/v1/imports/{id}',
        'GET api/v1/goals', 'POST api/v1/goals', 'PUT api/v1/goals/{id}', 'DELETE api/v1/goals/{id}',
        'GET api/v1/investment-products', 'POST api/v1/investment-products', 'GET api/v1/investment-products/{id}',
        'PUT api/v1/investment-products/{id}', 'PUT api/v1/investment-rates/{id}', 'DELETE api/v1/investment-rates/{id}',
        'PUT api/v1/investment-balance-checks/{id}', 'DELETE api/v1/investment-balance-checks/{id}',
        'GET api/v1/today', 'PUT api/v1/recurrence-occurrences/{id}', 'DELETE api/v1/recurrences/{id}',
        'DELETE api/v1/transactions/{id}',
        'GET api/v1/accounts', 'GET api/v1/accounts/{id}', 'GET api/v1/auth/session', 'GET api/v1/categories',
        'GET api/v1/recurrence-occurrences', 'GET api/v1/recurrences', 'GET api/v1/recurrences/{id}',
        'GET api/v1/transactions', 'GET api/v1/transactions/{id}',
        'PATCH api/v1/account/profile',
        'POST api/v1/accounts', 'POST api/v1/auth/login', 'POST api/v1/auth/logout', 'POST api/v1/categories',
        'POST api/v1/recurrence-occurrences/{id}/confirm', 'POST api/v1/recurrences', 'POST api/v1/transactions',
        'PUT api/v1/accounts/{id}', 'PUT api/v1/categories/{id}', 'PUT api/v1/recurrences/{id}',
        'PUT api/v1/transactions/{id}',
    ])->sort()->values()->all());
});
