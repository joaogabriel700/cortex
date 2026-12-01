<?php

use Database\Factories\UserFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\Support\Browser;

// owner() and as_() come from AccountsCategoriesTest.

beforeEach(fn () => Cache::flush());

function passwordBody(array $extra = []): array
{
    return $extra + ['current_password' => UserFactory::PASSWORD, 'password' => 'outra-senha-bem-longa', 'password_confirmation' => 'outra-senha-bem-longa'];
}

it('changes the password, keeps this session and ends the others, without logging any password', function () {
    [$user, $browser] = owner($this);
    $elsewhere = new Browser($this);
    $elsewhere->signIn($user->email, UserFactory::PASSWORD)->assertOk();
    [$someone, $theirs] = owner($this);
    $logged = [];
    Log::listen(function ($event) use (&$logged) {
        $logged[] = $event->message.json_encode($event->context);
    });

    $browser->post('/api/v1/account/password', passwordBody(), as_($user))->assertNoContent();

    $browser->get('/api/v1/auth/session')->assertOk();
    $browser->post('/api/v1/accounts', [], as_($user))->assertUnprocessable();
    $elsewhere->get('/api/v1/auth/session')->assertUnauthorized();
    $theirs->get('/api/v1/auth/session')->assertOk();
    (new Browser($this))->signIn($user->email, UserFactory::PASSWORD)->assertUnprocessable();
    (new Browser($this))->signIn($user->email, 'outra-senha-bem-longa')->assertOk();
    (new Browser($this))->signIn($someone->email, UserFactory::PASSWORD)->assertOk();
    expect(implode("\n", $logged))->not->toContain('outra-senha-bem-longa')->not->toContain(UserFactory::PASSWORD);
});

it('requires the current password, limits the guesses and refuses a weak new one', function () {
    [$user, $browser] = owner($this);
    $send = fn (array $body) => $browser->post('/api/v1/account/password', $body, as_($user));

    $send(passwordBody(['password' => 'curta', 'password_confirmation' => 'curta']))->assertUnprocessable()->assertJsonPath('errors.0.code', 'password_policy');
    $send(passwordBody(['password' => UserFactory::PASSWORD]))->assertUnprocessable()->assertJsonPath('errors.0.code', 'same_password');
    $send(passwordBody(['password_confirmation' => 'diferente-bem-longa']))->assertUnprocessable()->assertJsonPath('errors.0.code', 'password_mismatch');

    foreach (range(1, 5) as $ignored) {
        $send(passwordBody(['current_password' => 'errada-errada-errada']))->assertUnprocessable()->assertJsonPath('code', 'current_password_invalid');
    }
    $send(passwordBody())->assertStatus(429);
    (new Browser($this))->signIn($user->email, UserFactory::PASSWORD)->assertOk();

    // A request without a session changes nothing.
    (new Browser($this))->post('/api/v1/account/password', passwordBody())->assertStatus(419);
});

it('refuses the demo account before looking at the password', function () {
    [$user, $browser] = owner($this);
    superuser(fn ($su) => $su->table('users')->where('id', $user->id)->update(['is_demo' => true]));

    $browser->post('/api/v1/account/password', passwordBody(['current_password' => 'errada-errada-errada']), as_($user))
        ->assertForbidden()->assertJsonPath('code', 'demo_account_locked');
});
