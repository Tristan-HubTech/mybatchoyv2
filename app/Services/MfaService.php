<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class MfaService
{
    public const BACKUP_CODE_COUNT = 8;

    private const ENROLLMENT_TTL_SECONDS = 900;

    private const MAX_ATTEMPTS = 5;

    private const IP_MAX_ATTEMPTS = 20;

    private const DECAY_SECONDS = 300;

    private const RECOVERY_CHARSET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly TotpService $totp)
    {
    }

    /**
     * Begin a new TOTP enrollment session for the authenticated user without activating MFA.
     *
     * @return array{enrollment_id: string, setup_key: string, otpauth_uri: string, issuer: string, account: string}
     */
    public function startEnrollment(User $user, Request $request): array
    {
        if ($user->hasMfaEnabled()) {
            throw ValidationException::withMessages([
                'mfa' => ['Multi-factor authentication is already enabled on this account.'],
            ]);
        }

        $enrollmentId = Str::random(32);
        $secret = $this->totp->generateSecret(32);
        $uri = $this->totp->provisioningUri($user, $secret, 'MyBatchoy');

        $payload = [
            'enrollment_id' => $enrollmentId,
            'user_id' => $user->id,
            'secret_encrypted' => Crypt::encryptString($secret),
            'verified' => false,
            'verified_step' => null,
            'backup_code_hashes' => [],
            'started_at' => now()->timestamp,
            'expires_at' => now()->addSeconds(self::ENROLLMENT_TTL_SECONDS)->timestamp,
        ];

        Cache::put($this->enrollmentCacheKey($user->id), $payload, now()->addSeconds(self::ENROLLMENT_TTL_SECONDS));

        TechnicalAuditLogger::record(
            $request,
            $user->id,
            'security',
            'mfa_enrollment_started',
            "User {$user->username} initiated Authenticator MFA setup.",
            User::class,
            $user->id
        );

        return [
            'enrollment_id' => $enrollmentId,
            'setup_key' => $secret,
            'otpauth_uri' => $uri,
            'issuer' => 'MyBatchoy',
            'account' => $user->username,
        ];
    }

    /**
     * Step 2: Verify the 6-digit authenticator code and generate single-use backup recovery codes.
     * Keeps MFA inactive until Step 3 backup-code acknowledgment completes.
     *
     * @return array{enrollment_id: string, backup_codes: array<int, string>}
     */
    public function verifyEnrollmentCode(
        User $user,
        Request $request,
        string $enrollmentId,
        string $code,
        ?string $currentPassword = null
    ): array {
        if ($user->hasMfaEnabled()) {
            throw ValidationException::withMessages([
                'mfa' => ['Multi-factor authentication is already active for this account.'],
            ]);
        }

        $userKey = "mfa-enroll-verify:user:{$user->id}";
        $ipKey = 'mfa-enroll-verify:ip:' . $request->ip();

        if (RateLimiter::tooManyAttempts($userKey, self::MAX_ATTEMPTS)
            || RateLimiter::tooManyAttempts($ipKey, self::IP_MAX_ATTEMPTS)) {
            $seconds = max(RateLimiter::availableIn($userKey), RateLimiter::availableIn($ipKey));
            TechnicalAuditLogger::record(
                $request,
                $user->id,
                'security',
                'mfa_enrollment_rate_limited',
                "MFA enrollment verification throttled for {$user->username}.",
                User::class,
                $user->id
            );

            throw ValidationException::withMessages([
                'code' => ["Too many verification attempts. Please wait {$seconds} seconds before trying again."],
            ]);
        }

        if ($currentPassword !== null && $currentPassword !== '' && !Hash::check($currentPassword, $user->getAuthPassword())) {
            RateLimiter::hit($userKey, self::DECAY_SECONDS);
            RateLimiter::hit($ipKey, self::DECAY_SECONDS);

            throw ValidationException::withMessages([
                'current_password' => ['The current password entered is incorrect.'],
            ]);
        }

        $state = $this->resolveValidEnrollmentState($user, $enrollmentId);
        if (!$state) {
            throw ValidationException::withMessages([
                'code' => ['Your MFA setup session has expired or was reset. Reopen setup and scan the QR code again.'],
            ]);
        }

        $secret = $this->decryptEnrollmentSecret($state);
        if ($secret === null) {
            Cache::forget($this->enrollmentCacheKey($user->id));

            throw ValidationException::withMessages([
                'code' => ['Unable to validate your enrollment secret. Restart MFA setup.'],
            ]);
        }

        $matchedStep = $this->totp->verifyCodeWithStep($secret, $code, 1);
        if ($matchedStep === null) {
            RateLimiter::hit($userKey, self::DECAY_SECONDS);
            RateLimiter::hit($ipKey, self::DECAY_SECONDS);

            TechnicalAuditLogger::record(
                $request,
                $user->id,
                'security',
                'mfa_enrollment_verify_failed',
                "Invalid or expired authenticator verification code during MFA setup for {$user->username}.",
                User::class,
                $user->id
            );

            throw ValidationException::withMessages([
                'code' => ['Invalid or expired 6-digit authenticator code. Check your authenticator clock and try again.'],
            ]);
        }

        RateLimiter::clear($userKey);
        RateLimiter::clear($ipKey);

        [$plainCodes, $hashedRecords] = $this->generateBackupCodeSet(self::BACKUP_CODE_COUNT);

        $state['verified'] = true;
        $state['verified_step'] = $matchedStep;
        $state['backup_code_hashes'] = $hashedRecords;
        $state['expires_at'] = now()->addSeconds(self::ENROLLMENT_TTL_SECONDS)->timestamp;

        Cache::put($this->enrollmentCacheKey($user->id), $state, now()->addSeconds(self::ENROLLMENT_TTL_SECONDS));

        TechnicalAuditLogger::record(
            $request,
            $user->id,
            'security',
            'mfa_enrollment_verified',
            "Authenticator verification succeeded for {$user->username}; awaiting backup code confirmation.",
            User::class,
            $user->id
        );

        return [
            'enrollment_id' => $enrollmentId,
            'backup_codes' => $plainCodes,
        ];
    }

    /**
     * Step 3: Verify user acknowledgment (copy or print) and activate MFA with hashed backup codes.
     */
    public function confirmEnrollment(
        User $user,
        Request $request,
        string $enrollmentId,
        bool $acknowledged,
        ?string $acknowledgmentMethod
    ): User {
        if (!$acknowledged || !in_array($acknowledgmentMethod, ['copied', 'printed'], true)) {
            throw ValidationException::withMessages([
                'acknowledged' => ['You must copy or print your backup recovery codes before completing MFA setup.'],
            ]);
        }

        $state = $this->resolveValidEnrollmentState($user, $enrollmentId);
        if (
            !$state
            || empty($state['verified'])
            || !is_array($state['backup_code_hashes'])
            || count($state['backup_code_hashes']) < 1
        ) {
            throw ValidationException::withMessages([
                'enrollment' => ['MFA verification or backup recovery codes are incomplete. Complete all setup steps first.'],
            ]);
        }

        $secret = $this->decryptEnrollmentSecret($state);
        if ($secret === null) {
            throw ValidationException::withMessages([
                'enrollment' => ['Pending MFA setup state is invalid. Please restart MFA setup.'],
            ]);
        }

        $backupHashes = $state['backup_code_hashes'];
        $verifiedStep = isset($state['verified_step']) ? (int) $state['verified_step'] : null;

        DB::transaction(function () use ($user, $secret, $backupHashes, $verifiedStep, $acknowledgmentMethod, $request): void {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($lockedUser->hasMfaEnabled()) {
                throw ValidationException::withMessages([
                    'mfa' => ['Multi-factor authentication is already enabled on this account.'],
                ]);
            }

            $lockedUser->forceFill([
                'mfa_enabled' => true,
                'mfa_secret' => $secret,
                'mfa_backup_codes' => $backupHashes,
                'mfa_confirmed_at' => now(),
                'mfa_last_totp_step' => $verifiedStep,
            ])->save();

            AuditLog::create([
                'user_id' => $lockedUser->id,
                'action' => 'mfa_enabled',
                'model_type' => User::class,
                'model_id' => $lockedUser->id,
                'details' => "Authenticator MFA enabled with backup codes acknowledged via {$acknowledgmentMethod}.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            TechnicalAuditLogger::record(
                $request,
                $lockedUser->id,
                'security',
                'mfa_enabled',
                "User {$lockedUser->username} completed MFA enrollment (backup codes {$acknowledgmentMethod}).",
                User::class,
                $lockedUser->id
            );
        });

        Cache::forget($this->enrollmentCacheKey($user->id));
        if ($request->hasSession()) {
            $request->session()->forget('_eb_pending_mfa_secret');
        }

        $user->refresh()->loadMissing(['role', 'supplier']);

        return $user;
    }

    public function cancelEnrollment(User $user, Request $request, ?string $enrollmentId = null): void
    {
        $key = $this->enrollmentCacheKey($user->id);
        $state = Cache::get($key);
        if ($enrollmentId !== null && is_array($state) && isset($state['enrollment_id'])) {
            if (!hash_equals((string) $state['enrollment_id'], $enrollmentId)) {
                return;
            }
        }

        Cache::forget($key);
        if ($request->hasSession()) {
            $request->session()->forget('_eb_pending_mfa_secret');
        }
    }

    /**
     * Verify either a 6-digit TOTP authenticator code or a single-use backup recovery code.
     *
     * @return array{method: string, remaining_backup_codes: int}
     */
    public function verifyCodeOrBackupCode(
        User $user,
        Request $request,
        string $rawCode,
        string $purpose = 'login',
        string $errorField = 'code'
    ): array {
        $userKey = "mfa-verify:user:{$user->id}:{$purpose}";
        $ipKey = "mfa-verify:ip:{$purpose}:" . $request->ip();

        if (RateLimiter::tooManyAttempts($userKey, self::MAX_ATTEMPTS)
            || RateLimiter::tooManyAttempts($ipKey, self::IP_MAX_ATTEMPTS)) {
            $seconds = max(RateLimiter::availableIn($userKey), RateLimiter::availableIn($ipKey));
            TechnicalAuditLogger::record(
                $request,
                $user->id,
                'security',
                'mfa_verify_rate_limited',
                "MFA verification throttled ({$purpose}) for {$user->username}.",
                User::class,
                $user->id
            );

            throw ValidationException::withMessages([
                $errorField => ["Too many MFA verification attempts. Please wait {$seconds} seconds before trying again."],
            ]);
        }

        if (!$user->hasMfaEnabled()) {
            throw ValidationException::withMessages([
                $errorField => ['Multi-factor authentication is not configured for this account.'],
            ]);
        }

        $compact = preg_replace('/\s+/', '', trim($rawCode)) ?? '';

        if (preg_match('/^\d{6}$/', $compact)) {
            $matchedStep = $this->totp->verifyCodeWithStep(
                (string) $user->mfa_secret,
                $compact,
                1,
                $user->mfa_last_totp_step
            );

            if ($matchedStep !== null) {
                $user->forceFill(['mfa_last_totp_step' => $matchedStep])->save();
                RateLimiter::clear($userKey);
                RateLimiter::clear($ipKey);

                return [
                    'method' => 'totp',
                    'remaining_backup_codes' => $user->remainingBackupCodesCount(),
                ];
            }
        }

        if ($this->tryConsumeBackupCode($user, $request, $rawCode, $purpose)) {
            RateLimiter::clear($userKey);
            RateLimiter::clear($ipKey);

            return [
                'method' => 'backup_code',
                'remaining_backup_codes' => $user->fresh()->remainingBackupCodesCount(),
            ];
        }

        RateLimiter::hit($userKey, self::DECAY_SECONDS);
        RateLimiter::hit($ipKey, self::DECAY_SECONDS);

        TechnicalAuditLogger::record(
            $request,
            $user->id,
            'security',
            'mfa_verify_failed',
            "Invalid or already-used MFA/backup code ({$purpose}) for {$user->username}.",
            User::class,
            $user->id
        );

        throw ValidationException::withMessages([
            $errorField => ['The authentication or backup recovery code is invalid, already used, or expired.'],
        ]);
    }

    /**
     * Attempt to consume a single-use backup recovery code safely inside a row lock.
     */
    public function tryConsumeBackupCode(User $user, Request $request, string $rawCode, string $purpose = 'login'): bool
    {
        $normalized = $this->normalizeRecoveryCode($rawCode);
        if (strlen($normalized) < 8 || !preg_match('/^[A-Z0-9]{8,16}$/', $normalized)) {
            return false;
        }

        $consumed = DB::transaction(function () use ($user, $normalized, $request, $purpose): bool {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->first();
            if (!$lockedUser || !$lockedUser->hasMfaEnabled()) {
                return false;
            }

            $codes = $lockedUser->mfa_backup_codes;
            if (!is_array($codes) || $codes === []) {
                return false;
            }

            $matchedIndex = null;
            foreach ($codes as $idx => $entry) {
                if (!is_array($entry) || empty($entry['hash']) || !empty($entry['used_at'])) {
                    continue;
                }
                if (Hash::check($normalized, (string) $entry['hash'])) {
                    $matchedIndex = $idx;
                    break;
                }
            }

            if ($matchedIndex === null) {
                return false;
            }

            $codes[$matchedIndex]['used_at'] = now()->toIso8601String();
            $lockedUser->forceFill(['mfa_backup_codes' => array_values($codes)])->save();
            $remaining = $lockedUser->remainingBackupCodesCount();

            AuditLog::create([
                'user_id' => $lockedUser->id,
                'action' => 'mfa_backup_code_used',
                'model_type' => User::class,
                'model_id' => $lockedUser->id,
                'details' => "Single-use MFA backup recovery code consumed during {$purpose}. {$remaining} remaining.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            TechnicalAuditLogger::record(
                $request,
                $lockedUser->id,
                'security',
                'mfa_backup_code_used',
                "Backup recovery code used for {$lockedUser->username} ({$purpose}); {$remaining} unused codes remaining.",
                User::class,
                $lockedUser->id
            );

            return true;
        });

        if ($consumed) {
            $user->refresh();
        }

        return $consumed;
    }

    /**
     * Regenerate backup codes only after explicit confirmation, password, and MFA verification.
     *
     * @return array<int, string>
     */
    public function regenerateBackupCodes(
        User $user,
        Request $request,
        string $currentPassword,
        string $mfaCode,
        bool $confirmInvalidate
    ): array {
        if (!$user->hasMfaEnabled()) {
            throw ValidationException::withMessages([
                'mfa' => ['Enable Authenticator MFA before generating backup recovery codes.'],
            ]);
        }

        if (!$confirmInvalidate) {
            throw ValidationException::withMessages([
                'confirm_invalidate' => ['Confirm that you want to invalidate your existing backup recovery codes before generating new ones.'],
            ]);
        }

        $rateKey = "mfa-regen:user:{$user->id}";
        if (RateLimiter::tooManyAttempts($rateKey, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($rateKey);
            throw ValidationException::withMessages([
                'current_password' => ["Too many attempts. Try again in {$seconds} seconds."],
            ]);
        }

        if (!Hash::check($currentPassword, $user->getAuthPassword())) {
            RateLimiter::hit($rateKey, self::DECAY_SECONDS);
            throw ValidationException::withMessages([
                'current_password' => ['The current password entered is incorrect.'],
            ]);
        }

        $this->verifyCodeOrBackupCode($user, $request, $mfaCode, 'regenerate_backup_codes', 'mfa_code');
        RateLimiter::clear($rateKey);

        [$plainCodes, $hashedRecords] = $this->generateBackupCodeSet(self::BACKUP_CODE_COUNT);

        DB::transaction(function () use ($user, $hashedRecords, $request): void {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill([
                'mfa_backup_codes' => $hashedRecords,
            ])->save();

            AuditLog::create([
                'user_id' => $locked->id,
                'action' => 'mfa_backup_codes_regenerated',
                'model_type' => User::class,
                'model_id' => $locked->id,
                'details' => 'MFA backup recovery codes were regenerated and previous unused codes invalidated.',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            TechnicalAuditLogger::record(
                $request,
                $locked->id,
                'security',
                'mfa_backup_codes_regenerated',
                "Backup recovery codes regenerated for {$locked->username}.",
                User::class,
                $locked->id
            );
        });

        return $plainCodes;
    }

    /**
     * Disable MFA after validating password + MFA code (refuses when mandatory).
     */
    public function disableMfa(
        User $user,
        Request $request,
        string $currentPassword,
        string $mfaCode
    ): void {
        if ($user->mfa_required) {
            throw ValidationException::withMessages([
                'mfa' => ['Multi-factor authentication is required for your account and cannot be disabled.'],
            ]);
        }

        if (!$user->hasMfaEnabled()) {
            throw ValidationException::withMessages([
                'mfa' => ['Multi-factor authentication is not currently active on this account.'],
            ]);
        }

        $rateKey = "mfa-disable:user:{$user->id}";
        if (RateLimiter::tooManyAttempts($rateKey, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($rateKey);
            throw ValidationException::withMessages([
                'mfa_code' => ["Too many attempts. Try again in {$seconds} seconds."],
            ]);
        }

        if (!Hash::check($currentPassword, $user->getAuthPassword())) {
            RateLimiter::hit($rateKey, self::DECAY_SECONDS);
            throw ValidationException::withMessages([
                'current_password' => ['The current password entered is incorrect.'],
            ]);
        }

        $this->verifyCodeOrBackupCode($user, $request, $mfaCode, 'disable_mfa', 'mfa_code');
        RateLimiter::clear($rateKey);

        $this->clearUserMfaState($user, $request);
    }

    public function clearUserMfaState(User $user, Request $request): void
    {
        DB::transaction(function () use ($user, $request): void {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill([
                'mfa_enabled' => false,
                'mfa_secret' => null,
                'mfa_backup_codes' => null,
                'mfa_confirmed_at' => null,
                'mfa_last_totp_step' => null,
            ])->save();

            AuditLog::create([
                'user_id' => $locked->id,
                'action' => 'mfa_disabled',
                'model_type' => User::class,
                'model_id' => $locked->id,
                'details' => 'Authenticator MFA and backup recovery codes were disabled.',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            TechnicalAuditLogger::record(
                $request,
                $locked->id,
                'security',
                'mfa_disabled',
                "Authenticator MFA disabled for {$locked->username}.",
                User::class,
                $locked->id
            );
        });

        Cache::forget($this->enrollmentCacheKey($user->id));
        $user->refresh();
    }

    public function normalizeRecoveryCode(string $rawCode): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim($rawCode)) ?? '');
    }

    /**
     * Generate N cryptographically secure human-readable backup codes and their hashed DB payloads.
     *
     * @return array{0: array<int, string>, 1: array<int, array{hash: string, used_at: null}>}
     */
    private function generateBackupCodeSet(int $count): array
    {
        $charsetLen = strlen(self::RECOVERY_CHARSET);
        $plainCodes = [];
        $hashedRecords = [];

        while (count($plainCodes) < $count) {
            $raw = '';
            for ($i = 0; $i < 8; $i++) {
                $raw .= self::RECOVERY_CHARSET[random_int(0, $charsetLen - 1)];
            }

            $formatted = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
            if (in_array($formatted, $plainCodes, true)) {
                continue;
            }

            $plainCodes[] = $formatted;
            $hashedRecords[] = [
                'hash' => Hash::make($raw),
                'used_at' => null,
            ];
        }

        return [$plainCodes, $hashedRecords];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveValidEnrollmentState(User $user, string $enrollmentId): ?array
    {
        if (trim($enrollmentId) === '') {
            return null;
        }

        $state = Cache::get($this->enrollmentCacheKey($user->id));
        if (!is_array($state)) {
            return null;
        }

        if ((int) ($state['user_id'] ?? 0) !== (int) $user->id) {
            return null;
        }

        if (!hash_equals((string) ($state['enrollment_id'] ?? ''), $enrollmentId)) {
            return null;
        }

        if ((int) ($state['expires_at'] ?? 0) < now()->timestamp) {
            Cache::forget($this->enrollmentCacheKey($user->id));

            return null;
        }

        return $state;
    }

    private function decryptEnrollmentSecret(array $state): ?string
    {
        $encrypted = (string) ($state['secret_encrypted'] ?? '');
        if ($encrypted === '') {
            return null;
        }

        try {
            $decrypted = Crypt::decryptString($encrypted);

            return $decrypted !== '' ? $decrypted : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function enrollmentCacheKey(int $userId): string
    {
        return "mfa:enrollment:user:{$userId}";
    }
}
