<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BusinessSetting;
use App\Models\InventoryCategory;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserActiveSession;
use App\Services\ActiveSessionManager;
use App\Services\MailTransportGuard;
use App\Services\MfaService;
use App\Services\OwnerMfaService;
use App\Services\PersistentStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SettingsController extends Controller
{
    public function index(Request $request, ActiveSessionManager $sessions)
    {
        $settings = BusinessSetting::firstOrCreate(
            ['id' => 1],
            [
                'business_name' => config('app.name'),
                'session_timeout_minutes' => config('session.lifetime', 20),
            ]
        );

        $sessions->pruneExpiredSessions();
        $activeSessions = UserActiveSession::with('user.role')
            ->whereHas('user.role', fn ($q) => $q->where('name', '!=', 'system_admin'))
            ->orderByDesc('last_activity_at')
            ->get()
            ->map(function (UserActiveSession $record) use ($request): array {
                return [
                    'user_id' => $record->user_id,
                    'username' => $record->user->username,
                    'name' => $record->user->name,
                    'role_label' => $record->user->role?->label ?? ucfirst((string) ($record->user->role?->name ?? 'User')),
                    'device_info' => $record->device_info,
                    'logged_in_at' => $record->logged_in_at,
                    'last_activity_at' => $record->last_activity_at,
                    'status' => $record->isExpired() ? 'Expired' : 'Active',
                    'is_current_user' => (int) $record->user_id === (int) $request->user()?->id,
                ];
            });

        $owner = $request->user();
        $request->session()->forget('_eb_pending_mfa_secret');

        $staffRoleId = Role::where('name', 'staff')->value('id');
        $staffAccounts = $staffRoleId
            ? User::where('role_id', $staffRoleId)->orderBy('name')->get(['id', 'name', 'username', 'email', 'is_active'])
            : collect();
        $staffAccessVerified = $this->hasVerifiedStaffAccessSession($request);

        return view('settings.index', [
            'settings' => $settings,
            'categories' => InventoryCategory::withCount('items')->orderBy('name')->get(),
            'units' => Unit::withCount('items')->orderBy('name')->get(),
            'activeSessions' => $activeSessions,
            'backupCodesRemaining' => $owner ? $owner->remainingBackupCodesCount() : 0,
            'emailMfaAvailable' => MailTransportGuard::isSafeForOtp(),
            'emailMfaReason' => MailTransportGuard::businessUnavailableReason(),
            'staffAccounts' => $staffAccounts,
            'staffAccessVerified' => $staffAccessVerified,
        ]);
    }

    public function sendMfaChallenge(Request $request, OwnerMfaService $mfa)
    {
        $mfa->issueEmailChallenge($request->user(), $request, 'security_verification');

        return redirect()
            ->route('owner.settings.index')
            ->with('success', 'A 6-digit MFA verification code has been sent to your Owner email address.');
    }

    public function configureAuthenticator(Request $request)
    {
        $request->session()->forget('_eb_pending_mfa_secret');

        throw ValidationException::withMessages([
            'code' => ['Direct single-step MFA setup is disabled. Use the 3-step Authenticator Setup Modal to verify your code and confirm backup recovery codes.'],
        ]);
    }

    public function disableAuthenticator(Request $request, OwnerMfaService $mfa, MfaService $mfaService)
    {
        $validated = $request->validate([
            'current_password' => 'required|string',
            'mfa_code' => 'required|string|max:32',
        ]);

        $owner = $request->user();
        if ($owner->mfa_required) {
            throw ValidationException::withMessages([
                'mfa_code' => ['Multi-factor authentication is mandatory for your account and cannot be disabled.'],
            ]);
        }

        $mfa->verifyPasswordAndMfa(
            $owner,
            (string) $validated['current_password'],
            (string) $validated['mfa_code'],
            'security_verification',
            $request
        );

        $mfaService->clearUserMfaState($owner, $request);

        $message = MailTransportGuard::isSafeForOtp()
            ? 'Authenticator App MFA disabled. Email MFA verification remains required for sensitive recovery actions.'
            : 'Authenticator App MFA disabled. Email MFA codes are unavailable until SMTP is configured in .env.';

        return redirect()
            ->route('owner.settings.index')
            ->with('success', $message);
    }

    public function revokeActiveSession(Request $request, User $user, ActiveSessionManager $sessions, OwnerMfaService $mfa)
    {
        abort_if($user->isSystemAdmin(), 403, 'Owners cannot view or revoke System Admin sessions.');

        $validated = $request->validate([
            'current_password' => 'required|string',
            'mfa_code' => 'required|string|max:32',
        ]);

        $mfa->verifyPasswordAndMfa(
            $request->user(),
            (string) $validated['current_password'],
            (string) $validated['mfa_code'],
            'security_verification',
            $request
        );

        $sessions->revokeByOwner($user, $request->user(), $request);

        return redirect()
            ->route('owner.settings.index')
            ->with('success', "Active login session for {$user->username} has been revoked. The account can now sign in again.");
    }

    public function verifyStaffAccessManagement(Request $request, OwnerMfaService $mfa)
    {
        $owner = $request->user();
        $rules = [
            'current_password' => 'required|string',
        ];
        if ($owner?->hasMfaEnabled()) {
            $rules['mfa_code'] = 'required|string|max:32';
        }

        $validated = $request->validate($rules);

        $mfa->verifySensitiveAccess(
            $owner,
            (string) $validated['current_password'],
            $validated['mfa_code'] ?? null,
            'staff_access_management'
        );

        $request->session()->put('_eb_staff_access_verified_at', now()->timestamp);
        $request->session()->put('_eb_staff_access_mfa_state', (bool) $owner?->hasMfaEnabled());

        AuditLog::create([
            'user_id' => $owner->id,
            'action' => 'staff_access_controls_unlocked',
            'model_type' => User::class,
            'model_id' => $owner->id,
            'details' => 'Owner/Admin re-verified credentials to access Staff Access Management controls in Settings.',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()
            ->to(route('owner.settings.index') . '#staff-access-management')
            ->with('success', 'Staff Access Management controls unlocked for 10 minutes.');
    }

    public function lockStaffAccessManagement(Request $request)
    {
        $request->session()->forget(['_eb_staff_access_verified_at', '_eb_staff_access_mfa_state']);

        return redirect()
            ->to(route('owner.settings.index') . '#staff-access-management')
            ->with('success', 'Staff Access Management controls locked.');
    }

    public function storeStaffAccount(Request $request)
    {
        if (!$this->hasVerifiedStaffAccessSession($request)) {
            throw ValidationException::withMessages([
                'staff_access' => ['Re-verify your Owner/Admin password (and MFA code when enabled) before creating staff accounts.'],
            ]);
        }

        $validated = $request->validate([
            'role' => 'prohibited',
            'role_id' => 'prohibited',
            'name' => 'required|string|max:255',
            'username' => 'required|string|max:255|alpha_dash|unique:users,username',
            'email' => 'required|email|max:255|unique:users,email',
            'phone' => 'nullable|string|max:32',
            'password' => ['required', 'string', Password::min(12)->letters()->mixedCase()->numbers()->symbols(), 'confirmed'],
            'is_active' => 'required|boolean',
        ]);

        $staff = DB::transaction(function () use ($validated, $request): User {
            $staffRole = Role::where('name', 'staff')->firstOrFail();

            $staff = User::create([
                'role_id' => $staffRole->id,
                'name' => $validated['name'],
                'username' => $validated['username'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'password' => Hash::make($validated['password']),
                'is_active' => (bool) $validated['is_active'],
            ]);

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'staff_created',
                'model_type' => User::class,
                'model_id' => $staff->id,
                'details' => 'Staff account created from Settings Staff Access Management.',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $staff;
        });

        $request->session()->put('_eb_staff_access_verified_at', now()->timestamp);

        return redirect()
            ->to(route('owner.settings.index') . '#staff-access-management')
            ->with('success', "Staff account created for {$staff->username}.");
    }

    private function hasVerifiedStaffAccessSession(Request $request): bool
    {
        $verifiedAt = (int) $request->session()->get('_eb_staff_access_verified_at', 0);
        if ($verifiedAt <= 0 || (now()->timestamp - $verifiedAt) > 600) {
            return false;
        }

        $owner = $request->user();
        $mfaCurrentlyEnabled = (bool) $owner?->hasMfaEnabled();
        $verifiedMfaState = (bool) $request->session()->get('_eb_staff_access_mfa_state', false);

        return $verifiedMfaState === $mfaCurrentlyEnabled;
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'business_name' => 'required|string|max:150',
            'phone' => 'nullable|string|max:32',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string|max:1000',
            'logo' => 'nullable|file|image|mimes:jpg,jpeg,png,webp|mimetypes:image/jpeg,image/png,image/webp|max:2048',
            'session_timeout_minutes' => 'required|integer|min:5|max:240',
            'default_minimum_stock_level' => 'required|numeric|min:0|max:999999999.999',
            'default_reorder_level' => 'required|numeric|min:0|max:999999999.999',
        ]);

        $settings = BusinessSetting::firstOrNew(['id' => 1]);
        $previousLogo = $settings->logo_path;
        $newLogo = null;
        $mediaDisk = PersistentStorage::mediaDisk();

        if ($request->hasFile('logo')) {
            $storageError = PersistentStorage::assertWritableDisk($mediaDisk, 'Business logo');
            if ($storageError !== null) {
                return back()->withInput()->withErrors([
                    'logo' => $storageError,
                ]);
            }

            $newLogo = $mediaDisk === 'public'
                ? $request->file('logo')->storePublicly('business-logos', $mediaDisk)
                : $request->file('logo')->store('business-logos', $mediaDisk);
            if ($newLogo === false) {
                throw new RuntimeException('The business logo could not be stored.');
            }
        }

        unset($validated['logo']);
        if ($newLogo !== null) {
            $validated['logo_path'] = $newLogo;
        }

        try {
            $settings = DB::transaction(function () use ($validated, $settings, $request): BusinessSetting {
                $settings->fill($validated);
                $settings->save();

                AuditLog::create([
                    'user_id' => $request->user()->id,
                    'action' => 'business_settings_updated',
                    'model_type' => BusinessSetting::class,
                    'model_id' => $settings->id,
                    'details' => 'Business and application settings updated.',
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                return $settings;
            });
        } catch (Throwable $exception) {
            if ($newLogo !== null) {
                try {
                    Storage::disk($mediaDisk)->delete($newLogo);
                } catch (Throwable) {
                }
            }

            throw $exception;
        }

        if ($newLogo !== null && $previousLogo !== null && $previousLogo !== $newLogo) {
            try {
                Storage::disk($mediaDisk)->delete($previousLogo);
            } catch (Throwable) {
            }
        }

        return redirect()->route('owner.settings.index')->with('success', 'Settings saved.');
    }
}
