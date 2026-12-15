<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Central\Tenant;
use App\Models\User;
use App\Support\Present;
use App\Tenancy\LoginDirectory;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantRateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Staff sign-in at the shared link: phone or email + password. The platform
 * login directory says which pharmacy the person belongs to; the password is
 * checked in that pharmacy's own database and a Sanctum bearer token (ability
 * `staff`) comes back with the pharmacy code the POS sends as `X-Tenant`.
 */
class AuthController extends Controller
{
    public const WRONG = 'These credentials do not match our records.';

    /** Staff tokens last one working day. */
    public const TOKEN_MINUTES = 720;

    public function login(Request $request, LoginDirectory $directory, TenantContext $context): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:200'],
            'device_name' => ['nullable', 'string', 'max:60'],
        ]);
        // Platform-wide: the same key before and after the pharmacy is selected.
        $throttleKey = TenantRateLimiter::CENTRAL.'login|'.($directory->normalize($data['login']) ?? Str::lower(trim($data['login']))).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            throw ValidationException::withMessages([
                'login' => 'Too many login attempts. Try again in '.RateLimiter::availableIn($throttleKey).' seconds.',
            ])->status(429);
        }

        $user = $this->attempt($data['login'], $data['password'], $directory, $context);
        if (! $user) {
            RateLimiter::hit($throttleKey, 60);
            throw ValidationException::withMessages(['login' => self::WRONG]);
        }

        RateLimiter::clear($throttleKey);
        $user->forceFill(['last_login_at' => now()])->save();
        AuditLog::record($user->id, 'auth.login', 'user', $user->id, null, $request);
        $token = $user->createToken($data['device_name'] ?? 'pos', ['staff'], now()->addMinutes(self::TOKEN_MINUTES))->plainTextToken;
        $tenant = $context->current();

        return response()->json([
            'token' => $token,
            'tenant' => ['code' => $tenant->code, 'name' => $tenant->name],
            'user' => Present::me($user),
        ]);
    }

    /** The active staff member behind this login with this password, in their pharmacy (now selected), or null. */
    private function attempt(string $login, string $password, LoginDirectory $directory, TenantContext $context): ?User
    {
        $entry = $directory->find($login);
        $hostTenant = $context->current();
        if (! $entry || $entry->kind !== 'staff' || ! $entry->active || ($hostTenant && $hostTenant->id !== $entry->tenant_id)) {
            return null;
        }
        $tenant = $entry->tenant;
        if (! $tenant || ! in_array($tenant->status, Tenant::RUNNABLE, true) && $tenant->status !== 'suspended') {
            return null;
        }
        $context->initialize($tenant);
        $user = User::where('id', $entry->subject_id)->where('is_active', true)->first();

        return $user && Hash::check($password, $user->password) ? $user : null;
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['ok' => true]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(Present::me($request->user()));
    }

    public function changePassword(Request $request): JsonResponse
    {
        // The account page sends current_password; older clients send currentPassword.
        if ($request->has('current_password') && ! $request->has('currentPassword')) {
            $request->merge(['currentPassword' => $request->input('current_password')]);
        }
        $data = $request->validate([
            'currentPassword' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::min(8)],
        ]);
        $user = $request->user();
        if (! Hash::check($data['currentPassword'], $user->password)) {
            throw ValidationException::withMessages(['currentPassword' => 'Current password is incorrect.', 'current' => 'The current password is incorrect.']);
        }
        if (Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'Choose a password different from the current one.']);
        }
        $user->forceFill(['password' => $data['password'], 'must_change_password' => false])->save();
        // Sign out every other session of this user.
        DB::table('sessions')->where('user_id', $user->id)->when($request->hasSession(), fn ($q) => $q->where('id', '!=', $request->session()->getId()))->delete();
        AuditLog::record($user->id, 'auth.password_changed', 'user', $user->id, null, $request);

        return response()->json(['ok' => true]);
    }

    /** My account: profile and recent sign-ins. */
    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();
        $me = Present::me($user);

        return response()->json([
            'name' => $user->name, 'username' => $user->username,
            'email' => str_ends_with((string) $user->email, '@users.invalid') ? '' : (string) $user->email,
            'phone' => (string) $user->phone, 'role' => $me['role'], 'warehouses' => array_column($me['warehouses'], 'name'),
            'signIns' => DB::table('audit_logs')->where('user_id', $user->id)->where('action', 'auth.login')->orderByDesc('id')->limit(10)->get()
                ->map(fn ($l) => ['at' => Carbon::parse($l->created_at)->toIso8601String(), 'device' => mb_substr((string) $l->user_agent, 0, 80), 'ip' => (string) $l->ip, 'ok' => true])->all(),
        ]);
    }

    /** Self-service may change only name, email and phone (never role, branches or status: KI-010). */
    public function saveProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:120', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:20'],
        ]);
        $user->update(['name' => trim($d['name']), 'email' => ($d['email'] ?? null) ?: $user->email, 'phone' => $d['phone'] ?? $user->phone]);
        AuditLog::record($user->id, 'auth.profile_updated', 'user', $user->id, null, $request);

        return $this->profile($request);
    }
}
