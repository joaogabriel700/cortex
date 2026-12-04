<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Contracts\Session\Session;

/**
 * Binds a session to the user's current remember_token. Changing the token (password reset)
 * revokes every session in the same transaction, even if deleting the session rows fails.
 * The token is not used for persistent login. A session also has an absolute limit from sign in
 * (session.absolute_lifetime): using it, or leaving alerts on, never stretches it past that.
 */
class SessionMark
{
    private const KEY = 'auth.mark';

    private const SINCE = 'auth.since';

    /** Keeps the start of a session that goes on (a password change); a new sign in starts again. */
    public static function put(Session $session, User $user): void
    {
        $session->put(self::KEY, self::of($user));
        $session->put(self::SINCE, $session->get(self::SINCE) ?? now()->getTimestamp());
    }

    public static function matches(Session $session, User $user): bool
    {
        $stored = $session->get(self::KEY);

        $valid = is_string($stored)
            && (string) $user->getRememberToken() !== ''
            && hash_equals(self::of($user), $stored);

        // A session from before the limit existed counts from now.
        if ($valid && ! is_int($session->get(self::SINCE))) {
            $session->put(self::SINCE, now()->getTimestamp());
        }

        return $valid && now()->getTimestamp() - $session->get(self::SINCE) < 60 * (int) config('session.absolute_lifetime');
    }

    private static function of(User $user): string
    {
        return hash_hmac('sha256', $user->getAuthIdentifier().'|'.$user->getRememberToken(), (string) config('app.key'));
    }
}
