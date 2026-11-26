<?php

namespace App\Http\Controllers;

use App\Services\MfaService;
use App\Services\OwnerMfaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MfaController extends Controller
{
    public function start(Request $request, MfaService $mfa): JsonResponse
    {
        $user = $request->user();
        $this->rejectForeignTarget($request, $user->id);

        $data = $mfa->startEnrollment($user, $request);

        return response()
            ->json([
                'message' => 'Scan the QR code with your authenticator app, then verify the 6-digit code.',
                'enrollment_id' => $data['enrollment_id'],
                'setup_key' => $data['setup_key'],
                'otpauth_uri' => $data['otpauth_uri'],
                'issuer' => $data['issuer'],
                'account' => $data['account'],
                'mandatory' => $user->requiresMfaEnrollment(),
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    public function verify(Request $request, MfaService $mfa): JsonResponse
    {
        $user = $request->user();
        $this->rejectForeignTarget($request, $user->id);

        $validated = $request->validate([
            'enrollment_id' => 'required|string|max:100',
            'code' => 'required|string|max:16',
            'current_password' => 'nullable|string',
        ]);

        $result = $mfa->verifyEnrollmentCode(
            $user,
            $request,
            (string) $validated['enrollment_id'],
            (string) $validated['code'],
            isset($validated['current_password']) ? (string) $validated['current_password'] : null
        );

        return response()
            ->json([
                'message' => 'Authenticator verified. Copy or print your single-use backup recovery codes before continuing.',
                'enrollment_id' => $result['enrollment_id'],
                'backup_codes' => $result['backup_codes'],
                'mfa_enabled' => false,
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    public function confirm(Request $request, MfaService $mfa): JsonResponse
    {
        $user = $request->user();
        $this->rejectForeignTarget($request, $user->id);

        $validated = $request->validate([
            'enrollment_id' => 'required|string|max:100',
            'acknowledged' => 'required|boolean',
            'acknowledgment_method' => 'required|string|in:copied,printed',
        ]);

        $updated = $mfa->confirmEnrollment(
            $user,
            $request,
            (string) $validated['enrollment_id'],
            (bool) $validated['acknowledged'],
            (string) $validated['acknowledgment_method']
        );

        if ($request->hasSession()) {
            $request->session()->flash('success', 'Multi-factor authentication is now enabled for your account.');
        }

        return response()
            ->json([
                'message' => 'Multi-factor authentication is now enabled for your account.',
                'mfa_enabled' => $updated->hasMfaEnabled(),
                'mfa_confirmed_at' => $updated->mfa_confirmed_at?->toIso8601String(),
                'backup_codes_remaining' => $updated->remainingBackupCodesCount(),
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    public function cancel(Request $request, MfaService $mfa): JsonResponse
    {
        $user = $request->user();
        $this->rejectForeignTarget($request, $user->id);

        if ($user->requiresMfaEnrollment()) {
            return response()->json([
                'message' => 'Multi-factor authentication setup is required for your account and cannot be skipped.',
                'mandatory' => true,
            ], 422);
        }

        $enrollmentId = $request->input('enrollment_id');
        $mfa->cancelEnrollment(
            $user,
            $request,
            is_string($enrollmentId) && $enrollmentId !== '' ? $enrollmentId : null
        );

        return response()->json([
            'message' => 'MFA enrollment cancelled. No changes were saved.',
            'mfa_enabled' => $user->fresh()->hasMfaEnabled(),
        ]);
    }

    public function regenerateBackupCodes(Request $request, MfaService $mfa): JsonResponse
    {
        $user = $request->user();
        $this->rejectForeignTarget($request, $user->id);

        $validated = $request->validate([
            'current_password' => 'required|string',
            'mfa_code' => 'required|string|max:32',
            'confirm_invalidate' => 'required|accepted',
        ], [
            'confirm_invalidate.accepted' => 'You must confirm that existing unused backup codes will be permanently invalidated.',
        ]);

        $codes = $mfa->regenerateBackupCodes(
            $user,
            $request,
            (string) $validated['current_password'],
            (string) $validated['mfa_code'],
            true
        );

        return response()
            ->json([
                'message' => 'New backup recovery codes generated. Previous unused codes are no longer valid.',
                'backup_codes' => $codes,
                'backup_codes_remaining' => count($codes),
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    public function disable(Request $request, MfaService $mfa, OwnerMfaService $ownerMfa): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $this->rejectForeignTarget($request, $user->id);

        $validated = $request->validate([
            'current_password' => 'required|string',
            'mfa_code' => 'required|string|max:32',
        ]);

        if ($user->mfa_required) {
            throw ValidationException::withMessages([
                'mfa' => ['Multi-factor authentication is mandatory for your account and cannot be disabled.'],
            ]);
        }

        if ($user->isOwner()) {
            $ownerMfa->verifyPasswordAndMfa(
                $user,
                (string) $validated['current_password'],
                (string) $validated['mfa_code'],
                'security_verification',
                $request
            );
            $mfa->clearUserMfaState($user, $request);
        } else {
            $mfa->disableMfa(
                $user,
                $request,
                (string) $validated['current_password'],
                (string) $validated['mfa_code']
            );
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => 'Multi-factor authentication has been disabled for your account.',
                'mfa_enabled' => false,
            ]);
        }

        return back()->with('success', 'Multi-factor authentication has been disabled for your account.');
    }

    private function rejectForeignTarget(Request $request, int $authenticatedUserId): void
    {
        foreach (['user_id', 'target_user_id', 'account_id', 'user'] as $field) {
            if ($request->has($field) && (int) $request->input($field) !== $authenticatedUserId) {
                abort(403, 'You cannot enroll or modify MFA settings for another user.');
            }
        }
    }
}

