<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BusinessSetting;
use App\Models\TechnicalSetting;
use App\Models\User;
use App\Services\ActiveSessionManager;
use App\Services\MfaService;
use App\Services\TechnicalAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    private const USERNAME_MAX_ATTEMPTS = 5;

    private const IP_MAX_ATTEMPTS = 30;

    private const DECAY_SECONDS = 900;

    private const LOGIN_MFA_SESSION_KEY = '_eb_login_mfa';

    private const LOGIN_MFA_TTL_SECONDS = 300;

    public function __construct()
    {
        $this->middleware('guest')->except('logout');
    }

    public function showLoginForm(Request $request)
    {
        $request->session()->forget(self::LOGIN_MFA_SESSION_KEY);
        $businessSettings = ActiveSessionManager::hasTable('business_settings') ? BusinessSetting::current() : null;

        return view('auth.login', [
            'businessSettings' => $businessSettings,
        ]);
    }

    public function login(Request $request, ActiveSessionManager $sessions)
    {
        $this->validateLogin($request);

        $identifier = trim((string) $request->input('username'));
        $password = (string) $request->input('password');
        $remember = $request->boolean('remember');
        $usernameKey = $this->usernameRateLimitKey($identifier);
        $ipKey = 'login:ip:' . $request->ip();

        $maxAttempts = self::USERNAME_MAX_ATTEMPTS;
        $decaySeconds = self::DECAY_SECONDS;
        if (ActiveSessionManager::hasTable('technical_settings')) {
            $tech = TechnicalSetting::current();
            $maxAttempts = max(3, (int) $tech->security_lockout_attempts);
            $decaySeconds = max(60, (int) $tech->security_lockout_minutes * 60);
        }

        if (RateLimiter::tooManyAttempts($usernameKey, $maxAttempts)
            || RateLimiter::tooManyAttempts($ipKey, self::IP_MAX_ATTEMPTS)) {
            TechnicalAuditLogger::record($request, null, 'security', 'login_rate_limited', "Web login throttled for identifier [{$identifier}].");
            throw ValidationException::withMessages([
                'username' => ['Too many login attempts. Please try again later.'],
            ]);
        }

        $user = $this->resolveAuthenticatedUser($identifier, $password);
        $supplierBlocked = $user && $this->isSupplierAccessBlocked($user);

        if (!$user || !$user->is_active || $supplierBlocked) {
            RateLimiter::hit($usernameKey, $decaySeconds);
            RateLimiter::hit($ipKey, $decaySeconds);
            TechnicalAuditLogger::record($request, $user?->id, 'security', 'login_failed', "Failed web login attempt for identifier [{$identifier}].");

            throw ValidationException::withMessages([
                'username' => ['These credentials do not match our records.'],
            ]);
        }

        RateLimiter::clear($usernameKey);
        RateLimiter::clear($ipKey);

        if ($user->hasMfaEnabled()) {
            $intended = $request->session()->get('url.intended');
            $request->session()->regenerate(true);
            $request->session()->put(self::LOGIN_MFA_SESSION_KEY, [
                'user_id' => $user->id,
                'remember' => $remember,
                'expires_at' => now()->addSeconds(self::LOGIN_MFA_TTL_SECONDS)->timestamp,
                'intended' => $intended,
            ]);

            TechnicalAuditLogger::record(
                $request,
                $user->id,
                'security',
                'login_mfa_challenge',
                "MFA verification challenge issued for web login of {$user->username}.",
                User::class,
                $user->id
            );

            if ($request->expectsJson()) {
                return response()->json([
                    'mfa_required' => true,
                    'redirect_url' => route('login.mfa'),
                ]);
            }

            return redirect()->route('login.mfa');
        }

        $sessions->claimForWeb($user, $request, function () use ($user, $remember, $request): void {
            Auth::guard('web')->login($user, $remember);
            $request->session()->regenerate();
        });

        $user->update(['last_login_at' => now()]);
        TechnicalAuditLogger::record($request, $user->id, 'security', 'login_success', "User {$user->username} ({$user->roleName()}) logged in via web.");

        if ($user->requiresMfaEnrollment()) {
            return redirect()
                ->route('profile.show', ['setup_mfa' => 1])
                ->with('warning', 'Multi-factor authentication setup is required before accessing the portal.');
        }

        return redirect()->intended($this->redirectTo());
    }

    public function showMfaChallengeForm(Request $request)
    {
        $challenge = $this->resolvePendingMfaChallenge($request);
        if (!$challenge) {
            $request->session()->forget(self::LOGIN_MFA_SESSION_KEY);

            return redirect()->route('login')->withErrors([
                'username' => 'Your MFA verification session expired. Sign in again to continue.',
            ]);
        }

        $businessSettings = ActiveSessionManager::hasTable('business_settings') ? BusinessSetting::current() : null;

        return view('auth.mfa-challenge', [
            'businessSettings' => $businessSettings,
            'challengeUsername' => $challenge['user']->username,
        ]);
    }

    public function verifyMfaChallenge(Request $request, ActiveSessionManager $sessions, MfaService $mfa)
    {
        $validated = $request->validate([
            'code' => 'required|string|max:32',
        ]);

        $challenge = $this->resolvePendingMfaChallenge($request);
        if (!$challenge) {
            $request->session()->forget(self::LOGIN_MFA_SESSION_KEY);

            return redirect()->route('login')->withErrors([
                'username' => 'Your MFA verification session expired. Sign in again to continue.',
            ]);
        }

        /** @var User $user */
        $user = $challenge['user'];
        $remember = (bool) $challenge['remember'];
        $intended = $challenge['intended'] ?? null;

        if (!$user->hasMfaEnabled()) {
            $request->session()->forget(self::LOGIN_MFA_SESSION_KEY);

            return redirect()->route('login')->withErrors([
                'username' => 'MFA state changed. Sign in again to continue.',
            ]);
        }

        $mfaResult = DB::transaction(function () use ($mfa, $user, $request, $validated, $sessions, $remember): array {
            $verified = $mfa->verifyCodeOrBackupCode($user, $request, (string) $validated['code'], 'login', 'code');

            $sessions->claimForWeb($user, $request, function () use ($user, $remember, $request): void {
                Auth::guard('web')->login($user, $remember);
                $request->session()->regenerate();
            });

            return $verified;
        });

        $request->session()->forget(self::LOGIN_MFA_SESSION_KEY);
        $user->forceFill(['last_login_at' => now()])->save();

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'login_mfa_verified',
            'model_type' => User::class,
            'model_id' => $user->id,
            'details' => "Web login completed after MFA ({$mfaResult['method']}).",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        TechnicalAuditLogger::record(
            $request,
            $user->id,
            'security',
            'login_success',
            "User {$user->username} ({$user->roleName()}) logged in via web with MFA ({$mfaResult['method']})."
        );

        $redirect = is_string($intended) && $intended !== ''
            ? redirect()->to($intended)
            : redirect()->route($user->dashboardRouteName());

        if ($mfaResult['method'] === 'backup_code') {
            $remaining = $mfaResult['remaining_backup_codes'];
            $redirect->with(
                'warning',
                "Signed in using a single-use backup recovery code. {$remaining} backup recovery " . ($remaining === 1 ? 'code remains' : 'codes remain') . '.'
            );
        }

        return $redirect;
    }

    public function cancelMfaChallenge(Request $request)
    {
        $request->session()->forget(self::LOGIN_MFA_SESSION_KEY);

        return redirect()->route('login');
    }

    public function logout(Request $request, ActiveSessionManager $sessions)
    {
        $user = $request->user() ?? Auth::guard('web')->user();
        if ($user) {
            TechnicalAuditLogger::record($request, $user->id, 'security', 'logout', "User {$user->username} logged out from web.");
            $sessions->releaseForWeb($user, $request);
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    protected function validateLogin(Request $request): void
    {
        $request->validate([
            'username' => 'required|string|max:255',
            'password' => 'required|string',
        ]);
    }

    private function resolveAuthenticatedUser(string $identifier, string $password): ?User
    {
        if (filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false) {
            $emailUser = User::with('role', 'supplier')
                ->where('email', mb_strtolower($identifier))
                ->first();

            if ($emailUser && Hash::check($password, $emailUser->getAuthPassword())) {
                return $emailUser;
            }
        }

        $usernameUser = User::with('role', 'supplier')
            ->where('username', $identifier)
            ->first();

        if ($usernameUser && Hash::check($password, $usernameUser->getAuthPassword())) {
            return $usernameUser;
        }

        return null;
    }

    /**
     * @return array{user: User, remember: bool, intended: mixed}|null
     */
    private function resolvePendingMfaChallenge(Request $request): ?array
    {
        $pending = $request->session()->get(self::LOGIN_MFA_SESSION_KEY);
        if (!is_array($pending)) {
            return null;
        }

        $expiresAt = (int) ($pending['expires_at'] ?? 0);
        if ($expiresAt < now()->timestamp) {
            return null;
        }

        $userId = (int) ($pending['user_id'] ?? 0);
        if ($userId <= 0) {
            return null;
        }

        $user = User::with('role', 'supplier')->whereKey($userId)->first();
        if (!$user || !$user->is_active || $this->isSupplierAccessBlocked($user)) {
            return null;
        }

        return [
            'user' => $user,
            'remember' => (bool) ($pending['remember'] ?? false),
            'intended' => $pending['intended'] ?? null,
        ];
    }

    private function isSupplierAccessBlocked(User $user): bool
    {
        if (!$user->isSupplier()) {
            return false;
        }

        return !$user->supplier_id || !$user->supplier()->where('is_active', true)->exists();
    }

    private function usernameRateLimitKey(string $username): string
    {
        return 'login:username:' . hash('sha256', mb_strtolower(trim($username)));
    }

    protected function redirectTo(): string
    {
        $user = Auth::guard('web')->user();

        return route($user ? $user->dashboardRouteName() : 'login');
    }
}
