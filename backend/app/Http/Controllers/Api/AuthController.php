<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Audit;
use App\Support\Monitor;
use App\Support\Settings;
use App\Support\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    /** Step 1: username or email + password. */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        $login = trim($data['login']);
        $key = 'login:'.mb_strtolower($login).'|'.$request->ip();
        $max = (int) Settings::get('security.max_login_attempts', 5);
        $lockMinutes = (int) Settings::get('security.lockout_minutes', 15);

        // Also per account from any address, so rotating IPs doesn't give unlimited guesses (4x the per-IP limit)
        $accountKey = 'login-account:'.mb_strtolower($login);
        $lockedKey = RateLimiter::tooManyAttempts($key, $max) ? $key : (RateLimiter::tooManyAttempts($accountKey, $max * 4) ? $accountKey : null);
        if ($lockedKey) {
            $wait = (int) ceil(RateLimiter::availableIn($lockedKey) / 60);
            Audit::failed('auth.login', [], ['username' => $login, 'reason' => 'locked out'], null, 429);
            Monitor::flag('security', 'login_while_locked', 'Sign-in tried while locked out ('.($lockedKey === $key ? 'this address' : 'this account, from any address').')', ['login' => $login, 'minutes_left' => $wait]);

            return response()->json(['message' => "Too many failed attempts. Try again in {$wait} minute".($wait === 1 ? '' : 's').'.'], 429);
        }

        $user = User::query()->where('username', $login)->orWhere('email', $login)->first();

        // Hash even when there's no such account, so the answer takes as long either way (no username probing by timing)
        $passwordOk = $user ? Hash::check($data['password'], $user->password) : (Hash::make($data['password']) && false);
        if (! $user || ! $passwordOk) {
            RateLimiter::hit($key, $lockMinutes * 60);
            RateLimiter::hit($accountKey, $lockMinutes * 60);
            if (RateLimiter::tooManyAttempts($key, $max)) {
                Monitor::flag('security', 'login_locked', 'Sign-in locked for this address after '.$max.' wrong passwords', ['login' => $login, 'account_exists' => (bool) $user]);
            }
            if (RateLimiter::tooManyAttempts($accountKey, $max * 4)) {
                Monitor::flag('security', 'account_locked', 'Sign-in locked for account "'.$login.'" after '.($max * 4).' wrong passwords from any address (possible password guessing)', ['login' => $login, 'account_exists' => (bool) $user], 'warning', $accountKey);
            }
            Audit::failed('auth.login', $user ? ['type' => 'user', 'id' => $user->id, 'label' => $user->username] : [], ['username' => $login, 'reason' => 'wrong credentials'], $user, 422);

            return response()->json(['message' => 'The username, email or password is incorrect.'], 422);
        }

        if (! $user->is_active) {
            Audit::failed('auth.login', ['type' => 'user', 'id' => $user->id, 'label' => $user->username], ['reason' => 'account disabled'], $user, 403);

            return response()->json(['message' => 'This account is disabled. Ask an administrator to enable it.'], 403);
        }

        RateLimiter::clear($key);
        RateLimiter::clear($accountKey);

        if ($user->hasTwoFactor()) {
            $request->session()->put('2fa.user_id', $user->id);
            $request->session()->put('2fa.expires', now()->addMinutes(5)->timestamp);

            return response()->json(['two_factor' => true]);
        }

        return $this->complete($request, $user, 'password');
    }

    /** Step 2 (when enabled): 6-digit code or a recovery code. */
    public function twoFactor(Request $request, TwoFactor $tf): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:30'],
        ]);
        $id = $request->session()->get('2fa.user_id');
        $expires = (int) $request->session()->get('2fa.expires', 0);
        if (! $id || $expires < now()->timestamp) {
            $request->session()->forget(['2fa.user_id', '2fa.expires']);

            return response()->json(['message' => 'Your sign-in expired. Enter your password again.'], 422);
        }
        $user = User::query()->findOrFail($id);
        $key = '2fa:'.$user->id;
        // 10 wrong codes in an hour ends the sign-in and blocks codes for an hour (6-digit codes can't be worked through slowly)
        $longKey = '2fa-hour:'.$user->id;
        if (RateLimiter::tooManyAttempts($longKey, 10)) {
            $request->session()->forget(['2fa.user_id', '2fa.expires']);
            Audit::failed('auth.two_factor', ['type' => 'user', 'id' => $user->id, 'label' => $user->username], ['reason' => 'too many codes'], $user, 429);

            return response()->json(['message' => 'Too many wrong codes. Two-factor sign-in for this account is paused for an hour.'], 429);
        }
        if (RateLimiter::tooManyAttempts($key, 5)) {
            Audit::failed('auth.two_factor', ['type' => 'user', 'id' => $user->id, 'label' => $user->username], ['reason' => 'too many codes'], $user, 429);

            return response()->json(['message' => 'Too many wrong codes. Wait a minute and try again.'], 429);
        }

        $ok = false;
        $method = 'totp';
        if (! empty($data['code'])) {
            $ok = $tf->verify($user, $user->two_factor_secret, $data['code']);
        } elseif (! empty($data['recovery_code'])) {
            $method = 'recovery code';
            $ok = $tf->useRecoveryCode($user, $data['recovery_code']);
        }

        if (! $ok) {
            RateLimiter::hit($key, 60);
            RateLimiter::hit($longKey, 3600);
            if (RateLimiter::tooManyAttempts($longKey, 10)) {
                Monitor::flag('security', 'two_factor_paused', 'Two-factor sign-in paused for an hour after repeated wrong codes', ['account' => $user->username], 'warning', 'two-factor:'.$user->id);
            }
            Audit::failed('auth.two_factor', ['type' => 'user', 'id' => $user->id, 'label' => $user->username], ['method' => $method], $user, 422);

            return response()->json(['message' => 'That code is not valid. Check your authenticator app and try again.'], 422);
        }

        RateLimiter::clear($key);
        RateLimiter::clear($longKey);
        $request->session()->forget(['2fa.user_id', '2fa.expires']);

        return $this->complete($request, $user, $method);
    }

    public function logout(Request $request): JsonResponse
    {
        Audit::success('auth.logout');
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(static::payload($request->user()));
    }

    private function complete(Request $request, User $user, string $method): JsonResponse
    {
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('last_activity', now()->timestamp);
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();
        Audit::success('auth.login', ['type' => 'user', 'id' => $user->id, 'label' => $user->username], ['method' => $method], $user);

        return response()->json(static::payload($user));
    }

    public static function payload(User $user): array
    {
        $enforced = Settings::twoFactorEnforced();

        return [
            'id' => $user->id,
            'username' => $user->username,
            'email' => $user->email,
            'display_name' => $user->display_name,
            'role' => $user->role,
            'role_label' => config("fitcheck.roles.{$user->role}", $user->role),
            'permissions' => $user->permissions(),
            'two_factor_enabled' => $user->hasTwoFactor(),
            'two_factor_enforced' => $enforced,
            'must_change_password' => $user->must_change_password,
            'needs_profile' => $user->needsProfile(),
            'needs_two_factor' => $enforced && ! $user->hasTwoFactor(),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'session_timeout_minutes' => (int) Settings::get('security.session_timeout_minutes', 30),
            'password_min_length' => (int) Settings::get('security.password_min_length', 8),
        ];
    }
}
