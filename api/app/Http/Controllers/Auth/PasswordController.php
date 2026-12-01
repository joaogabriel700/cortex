<?php

namespace App\Http\Controllers\Auth;

use App\Auth\PasswordPolicy;
use App\Auth\SessionMark;
use App\Http\Controllers\Controller;
use App\Support\Http\Fields;
use App\Support\Http\ProblemException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Changing the password inside the app (decision 54). Runs inside the tenant transaction: the new
 * hash and the new remember_token, which revokes every other session (SessionMark), are written
 * together. No password goes to a log, an error or an answer.
 */
class PasswordController extends Controller
{
    private const MAX_FAILURES = 5;

    private const WINDOW_SECONDS = 900;

    public function update(Request $request): Response
    {
        $user = $request->user();

        // The demo account is shared: refused before the password is even checked.
        if ($user->is_demo) {
            throw new ProblemException('demo_account_locked', 403);
        }

        $text = fn (mixed $v): ?string => is_string($v) && $v !== '' && strlen($v) <= 800 ? null : 'required';
        $data = Fields::check($request->json()->all(), [
            'current_password' => $text, 'password' => $text, 'password_confirmation' => $text,
        ]);

        // Per user, kept outside the transaction. The attempt is counted BEFORE the password is
        // looked at, in one atomic step, so parallel requests cannot all pass the check.
        $limit = "password-check:{$user->id}";

        if (RateLimiter::hit($limit, self::WINDOW_SECONDS) > self::MAX_FAILURES) {
            return response()->json(
                ['type' => 'urn:cortex:problem:too_many_requests', 'title' => __('problems.too_many_requests'), 'status' => 429, 'code' => 'too_many_requests'],
                429, ['Content-Type' => 'application/problem+json', 'Retry-After' => RateLimiter::availableIn($limit)],
            );
        }

        if (! Hash::check($data['current_password'], $user->password)) {
            throw new ProblemException('current_password_invalid', 422);
        }

        // Only wrong current passwords stay counted.
        RateLimiter::clear($limit);

        $errors = match (true) {
            ! PasswordPolicy::allows($data['password']) => [['password', 'password_policy']],
            hash_equals($data['current_password'], $data['password']) => [['password', 'same_password']],
            ! hash_equals($data['password'], $data['password_confirmation']) => [['password_confirmation', 'password_mismatch']],
            default => [],
        };

        if ($errors !== []) {
            throw Fields::failure($errors);
        }

        // The model hashes it.
        $user->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save();
        DB::table('password_reset_tokens')->whereRaw('lower(email) = ?', [mb_strtolower($user->email)])->delete();

        // This session stays, with a new id and the new mark.
        $request->session()->regenerate(true);
        SessionMark::put($request->session(), $user);

        // Cleanup only: the new remember_token already revoked the other sessions.
        try {
            DB::connection('pgsql_infra')->table('sessions')->where('user_id', $user->id)
                ->where('id', '<>', $request->session()->getId())->delete();
        } catch (PDOException $e) {
            Log::warning('session cleanup failed after password change', ['sqlstate' => (string) $e->getCode()]);
        }

        return response()->noContent();
    }
}
