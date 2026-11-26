@extends('layouts.app')

@section('title', 'Settings')

@section('content')
@php
    $apkMeta = \App\Http\Controllers\AppDownloadController::apkMetadata();
    $apkUrl = \App\Http\Controllers\AppDownloadController::directDownloadUrl(request(), false);
    $qrApkUrl = \App\Http\Controllers\AppDownloadController::directDownloadUrl(request(), true);
@endphp

<x-page-header
    section="Administration"
    title="Settings"
    subtitle="Configure business details, security timeouts, stock alert thresholds, categories, measurement units, and mobile app access.">
    <x-slot:actions>
        <a href="{{ route('owner.backup.index') }}" class="btn btn-outline-warning">Business Backup &amp; Recovery</a>
    </x-slot:actions>
</x-page-header>

<div class="eb-tabs" role="navigation" aria-label="Settings sections">
    <a href="#business-settings" class="eb-tab-link active">Business &amp; Security</a>
    <a href="#inventory-defaults" class="eb-tab-link">Inventory Defaults</a>
    <a href="#categories-units" class="eb-tab-link">Categories &amp; Units</a>
    <a href="#operational-status" class="eb-tab-link">Alerts &amp; Interface</a>
    <a href="#mobile-app-download" class="eb-tab-link">Mobile App APK</a>
</div>

<x-alert-banner />

<form method="POST" action="{{ route('owner.settings.update') }}" enctype="multipart/form-data" data-settings-form data-safe-submit>
    @csrf
    @method('PUT')

    <div class="row g-4 mb-4" id="business-settings">
        <div class="col-lg-6">
            <section class="eb-panel-card h-100" aria-labelledby="business-settings-title">
                <div class="eb-panel-header">
                    <div class="eb-panel-title">
                        <span id="business-settings-title">Business Information</span>
                    </div>
                    <x-status-badge variant="success" label="Editable" />
                </div>
                <div class="eb-panel-body">
                    <div class="mb-3">
                        <label for="business-name" class="form-label">Business name <span class="text-danger">*</span></label>
                        <input id="business-name" name="business_name" class="form-control" value="{{ old('business_name', $settings->business_name) }}" required maxlength="150">
                    </div>
                    <div class="mb-3">
                        <label for="business-phone" class="form-label">Contact number</label>
                        <input id="business-phone" name="phone" class="form-control" value="{{ old('phone', $settings->phone) }}" maxlength="32" autocomplete="tel">
                    </div>
                    <div class="mb-3">
                        <label for="business-email" class="form-label">Business email</label>
                        <input id="business-email" name="email" type="email" class="form-control" value="{{ old('email', $settings->email) }}" maxlength="255" autocomplete="email">
                    </div>
                    <div class="mb-3">
                        <label for="business-address" class="form-label">Business address</label>
                        <textarea id="business-address" name="address" class="form-control" rows="2" maxlength="1000">{{ old('address', $settings->address) }}</textarea>
                    </div>
                    <div>
                        <label for="business-logo" class="form-label">Business logo</label>
                        @if ($logoUrl = $settings->resolveLogoUrl())
                            <div class="mb-2">
                                <img src="{{ $logoUrl }}" alt="Current business logo" class="rounded border p-1" style="border-color: #333333 !important; max-width: 100px; max-height: 72px; object-fit: contain; background: #141414;">
                            </div>
                        @endif
                        <input id="business-logo" name="logo" type="file" class="form-control" accept="image/jpeg,image/png,image/webp">
                        <div class="form-text">Optional. JPEG, PNG, or WebP up to 2 MB.</div>
                    </div>
                </div>
            </section>
        </div>

        <div class="col-lg-6">
            <section class="eb-panel-card h-100" aria-labelledby="security-settings-title">
                <div class="eb-panel-header">
                    <div class="eb-panel-title">
                        <span id="security-settings-title">Security Settings</span>
                    </div>
                    <x-status-badge variant="warning" label="Owner Only" />
                </div>
                <div class="eb-panel-body">
                    <div class="mb-4">
                        <label for="session-timeout" class="form-label">Inactive session timeout (minutes) <span class="text-danger">*</span></label>
                        <input id="session-timeout" name="session_timeout_minutes" type="number" class="form-control" value="{{ old('session_timeout_minutes', $settings->session_timeout_minutes) }}" min="5" max="240" required>
                        <div class="form-text">Automatically logs out idle devices after this duration (5 to 240 minutes).</div>
                    </div>

                    <div class="p-3 rounded-3 mb-3" style="background: #141414; border: 1px solid #2A2A2A;">
                        <div class="fw-bold text-white small mb-2 text-uppercase" style="letter-spacing: 0.05em;">Security Status Overview</div>
                        <div class="d-flex justify-content-between align-items-center gap-3 py-2 border-bottom small" style="border-color: #242424 !important;">
                            <div>
                                <div class="text-white fw-semibold">Single Active Session</div>
                                <div style="color: #BDBDBD;">Only one device or browser can use an account at a time.</div>
                            </div>
                            <x-status-badge variant="success" label="Enabled" />
                        </div>
                        <div class="d-flex justify-content-between align-items-center gap-3 py-2 border-bottom small" style="border-color: #242424 !important;">
                            <span style="color: #BDBDBD;">Login attempt protection</span>
                            <x-status-badge variant="success" label="Enabled (Rate Limited)" />
                        </div>
                        <div class="d-flex justify-content-between align-items-center gap-3 py-2 border-bottom small" style="border-color: #242424 !important;">
                            <span style="color: #BDBDBD;">Owner MFA</span>
                            <x-status-badge
                                :variant="auth()->user()?->mfa_enabled ? 'success' : 'warning'"
                                :label="auth()->user()?->mfa_enabled ? 'Enabled (Authenticator + Email)' : 'Email Security Code Required'"
                            />
                        </div>
                        <div class="d-flex justify-content-between align-items-center gap-3 pt-2 small">
                            <span style="color: #BDBDBD;">Session revocation</span>
                            <span class="text-end text-white">Password changes &amp; Owner recovery invalidate sessions</span>
                        </div>
                    </div>

                    <div class="eb-alert eb-alert-info mb-0 small py-2">
                        <strong>Mandatory Policy:</strong> All Owner and Staff accounts allow one active login at a time. Recover stuck sessions below with password and 6-digit MFA verification.
                    </div>
                </div>
            </section>
        </div>
    </div>

    <div class="eb-panel-card mb-4" id="inventory-defaults">
        <div class="eb-panel-header">
            <div class="eb-panel-title">
                <span id="inventory-settings-title">Inventory Defaults</span>
            </div>
            <span class="small" style="color: #BDBDBD;">Pre-filled when creating new items</span>
        </div>
        <div class="eb-panel-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="default-minimum-stock" class="form-label">Default minimum stock level <span class="text-danger">*</span></label>
                    <input id="default-minimum-stock" name="default_minimum_stock_level" type="number" step="0.001" min="0" class="form-control" value="{{ old('default_minimum_stock_level', $settings->default_minimum_stock_level) }}" required>
                    <div class="form-text">Triggers Low Stock warnings when quantity drops to or below this value.</div>
                </div>
                <div class="col-md-6">
                    <label for="default-reorder-level" class="form-label">Default reorder level <span class="text-danger">*</span></label>
                    <input id="default-reorder-level" name="default_reorder_level" type="number" step="0.001" min="0" class="form-control" value="{{ old('default_reorder_level', $settings->default_reorder_level) }}" required>
                    <div class="form-text">Suggested replenishment trigger for newly registered inventory items.</div>
                </div>
            </div>
            <div class="mt-4 pt-3 border-top d-flex flex-wrap gap-2" style="border-color: #2A2A2A !important;">
                <button class="btn btn-primary px-4" type="submit" data-loading-label="Saving settings...">Save Settings</button>
            </div>
        </div>
    </div>
</form>

@php
    $emailMfaAvailable = $emailMfaAvailable ?? \App\Services\MailTransportGuard::isSafeForOtp();
    $emailMfaReason = $emailMfaReason ?? \App\Services\MailTransportGuard::businessUnavailableReason();
@endphp

<!-- Active Sessions & Recovery (Owner Only) -->
<section class="eb-panel-card mb-4" id="active-sessions-card" aria-labelledby="active-sessions-title">
    <div class="eb-panel-header">
        <div class="eb-panel-title">
            <span id="active-sessions-title">Active Login Sessions &amp; Recovery</span>
        </div>
        <x-status-badge variant="success" label="Single Active Session: Enabled" />
    </div>
    <div class="eb-panel-body">
        <p class="small mb-3" style="color: #BDBDBD;">
            View which device or browser is currently signed in for each account. If a device is lost or a browser crashes, verify your Owner password alongside your Authenticator app code, a backup recovery code, or an email security code (when outbound email is enabled) to revoke the stuck session.
        </p>

        @if (!$emailMfaAvailable)
            <div class="alert alert-warning py-2 px-3 small mb-3" id="owner-email-mfa-unavailable-notice" role="status">
                <strong>Email OTP Unavailable:</strong> {{ $emailMfaReason }}
            </div>
        @endif

        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 pb-3 border-bottom" style="border-color: #2A2A2A !important;">
            <div class="small" style="color: #BDBDBD;">
                Recovery verification email: <strong class="text-white">{{ auth()->user()?->email }}</strong>
            </div>
            <div class="d-flex flex-wrap gap-2">
                @if ($emailMfaAvailable)
                    <form method="POST" action="{{ route('owner.settings.mfa.challenge') }}" data-safe-submit>
                        @csrf
                        <button type="submit" class="btn btn-sm btn-outline-warning" data-loading-label="Sending code...">
                            Send 6-Digit MFA Code to Email
                        </button>
                    </form>
                @else
                    <button
                        type="button"
                        class="btn btn-sm btn-outline-secondary"
                        id="owner-email-mfa-disabled-btn"
                        disabled
                        aria-disabled="true"
                        title="Ask your System Administrator to enable outbound email for Email OTP"
                    >
                        Email OTP Unavailable
                    </button>
                @endif
                @if (auth()->user()?->hasMfaEnabled())
                    <button
                        type="button"
                        class="btn btn-sm btn-outline-warning"
                        data-mfa-regenerate-trigger
                    >
                        Regenerate Backup Codes
                    </button>
                    <button
                        type="button"
                        class="btn btn-sm btn-outline-light"
                        data-bs-toggle="collapse"
                        data-bs-target="#owner-mfa-manage-panel"
                        aria-expanded="false"
                        aria-controls="owner-mfa-manage-panel"
                    >
                        Manage Authenticator App MFA
                    </button>
                @else
                    <button
                        type="button"
                        class="btn btn-sm btn-primary"
                        id="owner-open-mfa-setup-btn"
                        data-mfa-setup-trigger
                    >
                        Set up Authenticator App MFA
                    </button>
                @endif
            </div>
        </div>

        @if (auth()->user()?->hasMfaEnabled())
            <div class="collapse mb-4" id="owner-mfa-manage-panel">
                <div class="p-3 rounded-3" style="background: #141414; border: 1px solid #2A2A2A;">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
                        <div>
                            <div class="fw-semibold text-white">Authenticator App MFA is Active</div>
                            <div class="small" style="color: #BDBDBD;">
                                Required on sign-in and sensitive recovery actions. Unused backup codes remaining:
                                <strong class="text-white">{{ $backupCodesRemaining ?? auth()->user()?->remainingBackupCodesCount() }}</strong>
                            </div>
                        </div>
                        <x-status-badge variant="success" label="Configured" />
                    </div>
                    @if (!auth()->user()?->mfa_required)
                        <form method="POST" action="{{ route('owner.settings.mfa.disable') }}" class="row g-2 align-items-end" data-safe-submit>
                            @csrf
                            @method('DELETE')
                            <div class="col-md-4">
                                <label for="disable-mfa-password" class="form-label small">Owner password</label>
                                <input id="disable-mfa-password" name="current_password" type="password" class="form-control form-control-sm" required>
                            </div>
                            <div class="col-md-4">
                                <label for="disable-mfa-code" class="form-label small">MFA or Backup Code</label>
                                <input id="disable-mfa-code" name="mfa_code" type="text" maxlength="32" class="form-control form-control-sm" placeholder="123456 or XXXX-XXXX" required>
                            </div>
                            <div class="col-md-4">
                                <button type="submit" class="btn btn-sm btn-outline-danger w-100">Disable Authenticator MFA</button>
                            </div>
                        </form>
                    @else
                        <div class="small text-warning">
                            Multi-factor authentication is mandatory for your account and cannot be disabled.
                        </div>
                    @endif
                </div>
            </div>
        @endif

        <div class="eb-table-card">
            <div class="table-responsive">
                <table class="table table-dark eb-responsive-table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Account</th>
                            <th>Device / Browser</th>
                            <th>Login Date &amp; Time</th>
                            <th>Last Activity</th>
                            <th>Session Status</th>
                            <th class="text-end">Recovery</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($activeSessions as $activeSession)
                            <tr>
                                <td class="eb-cell-primary" data-label="Account">
                                    <div class="fw-semibold text-white">{{ $activeSession['username'] }}</div>
                                    <div class="small" style="color: #BDBDBD;">
                                        {{ $activeSession['name'] }} &middot; {{ $activeSession['role_label'] }}
                                        @if ($activeSession['is_current_user'])
                                            <span class="text-warning">(This Account)</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="text-white" data-label="Device">{{ $activeSession['device_info'] }}</td>
                                <td class="small" data-label="Login Time" style="color: #BDBDBD;">{{ $activeSession['logged_in_at']->format('M d, Y g:i A') }}</td>
                                <td class="small" data-label="Last Activity" style="color: #BDBDBD;">
                                    {{ $activeSession['last_activity_at']->diffForHumans() }}
                                    <div class="opacity-75">{{ $activeSession['last_activity_at']->format('M d, Y g:i A') }}</div>
                                </td>
                                <td data-label="Status">
                                    <x-status-badge variant="success" :label="$activeSession['status']" />
                                </td>
                                <td class="text-end eb-cell-actions">
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-outline-danger js-revoke-session-btn"
                                        data-bs-toggle="modal"
                                        data-bs-target="#revokeSessionModal"
                                        data-revoke-url="{{ route('owner.settings.sessions.revoke', $activeSession['user_id']) }}"
                                        data-revoke-username="{{ $activeSession['username'] }}"
                                        data-revoke-device="{{ $activeSession['device_info'] }}"
                                    >
                                        Revoke Session
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center py-4 small" style="color: #BDBDBD;">
                                    No active sessions are currently recorded.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</section>

<div class="modal fade" id="revokeSessionModal" tabindex="-1" aria-labelledby="revokeSessionModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="background: #1B1B1B; border: 1px solid #333333; color: #FFFFFF;">
            <form id="revoke-session-form" method="POST" action="" data-safe-submit>
                @csrf
                <div class="modal-header" style="border-color: #2A2A2A;">
                    <h2 class="modal-title h5 fw-bold text-white" id="revokeSessionModalLabel">Revoke Active Session</h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="small mb-3" style="color: #BDBDBD;">
                        This will sign out <strong id="revoke-target-username" class="text-white">this account</strong> from
                        <strong id="revoke-target-device" class="text-warning">its active device</strong> so the user can sign in again.
                    </p>
                    <div class="mb-3">
                        <label for="revoke-owner-password" class="form-label">Owner/Admin password <span class="text-danger">*</span></label>
                        <input id="revoke-owner-password" name="current_password" type="password" class="form-control" autocomplete="current-password" required>
                    </div>
                    <div class="mb-2">
                        <label for="revoke-mfa-code" class="form-label">MFA verification or backup code <span class="text-danger">*</span></label>
                        <input id="revoke-mfa-code" name="mfa_code" type="text" maxlength="32" class="form-control" placeholder="123456 or XXXX-XXXX" required>
                        <div class="form-text">
                            @if ($emailMfaAvailable)
                                Use your Authenticator app, a backup code, or click &ldquo;Send 6-Digit MFA Code to Email&rdquo; first.
                            @else
                                Enter your 6-digit Authenticator app code or a single-use backup recovery code (Email OTP requires SMTP in .env).
                            @endif
                        </div>
                    </div>
                </div>
                <div class="modal-footer" style="border-color: #2A2A2A;">
                    <button type="button" class="btn btn-outline-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" data-loading-label="Revoking...">Verify &amp; Revoke Session</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const revokeForm = document.getElementById('revoke-session-form');
    const targetUsername = document.getElementById('revoke-target-username');
    const targetDevice = document.getElementById('revoke-target-device');

    document.querySelectorAll('.js-revoke-session-btn').forEach(function (button) {
        button.addEventListener('click', function () {
            if (revokeForm) {
                revokeForm.action = button.getAttribute('data-revoke-url') || '';
            }
            if (targetUsername) {
                targetUsername.textContent = button.getAttribute('data-revoke-username') || 'this account';
            }
            if (targetDevice) {
                targetDevice.textContent = button.getAttribute('data-revoke-device') || 'its active device';
            }
        });
    });
});
</script>

<!-- Staff Access Management (Owner/Admin Only) -->
<section class="eb-panel-card mb-4" id="staff-access-management" aria-labelledby="staff-access-title">
    <div class="eb-panel-header">
        <div>
            <div class="eb-panel-title" id="staff-access-title">Staff Access Management</div>
            <div class="small" style="color: #BDBDBD;">
                Public registration is disabled. Only Owner/Admin can create Staff accounts after security verification.
            </div>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            @if ($staffAccessVerified)
                <x-status-badge variant="success" label="Unlocked (10 min)" />
                <form method="POST" action="{{ route('owner.settings.staff-access.lock') }}" class="d-inline" data-safe-submit>
                    @csrf
                    <button type="submit" class="btn btn-sm btn-outline-light">Lock Controls</button>
                </form>
            @else
                <x-status-badge variant="warning" label="Verification Required" />
            @endif
        </div>
    </div>
    <div class="eb-panel-body">
        @if ($errors->has('staff_access'))
            <div class="alert alert-danger py-2 small mb-3" role="alert">
                {{ $errors->first('staff_access') }}
            </div>
        @endif

        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 p-3 rounded-3 mb-3" style="background: #141414; border: 1px solid #2A2A2A;">
            <div class="small" style="color: #BDBDBD;">
                <span class="text-white fw-semibold">{{ $staffAccounts->count() }}</span> staff {{ \Illuminate\Support\Str::plural('account', $staffAccounts->count()) }}
                (<span class="text-success fw-semibold">{{ $staffAccounts->where('is_active', true)->count() }} active</span>,
                <span class="text-warning fw-semibold">{{ $staffAccounts->where('is_active', false)->count() }} inactive</span>).
                Accounts created here always use the <span class="text-white fw-semibold">Staff</span> role.
            </div>
            @if (auth()->user()?->mfa_enabled)
                <x-status-badge variant="success" label="Password + MFA Required" />
            @else
                <x-status-badge variant="neutral" label="Password Re-Verification Required" />
            @endif
        </div>

        @if (!$staffAccessVerified)
            <div class="p-3 rounded-3" style="background: #141414; border: 1px solid #2A2A2A;">
                <div class="fw-semibold text-white mb-1">Verify Owner/Admin Identity</div>
                <p class="small mb-3" style="color: #BDBDBD;">
                    Re-enter your Owner/Admin password
                    @if (auth()->user()?->mfa_enabled)
                        and your 6-digit Authenticator MFA code
                    @endif
                    to access sensitive Staff account creation controls.
                </p>

                <form method="POST" action="{{ route('owner.settings.staff-access.verify') }}" class="row g-3 align-items-end" data-safe-submit>
                    @csrf
                    <div class="col-md-5">
                        <label for="staff-access-verify-password" class="form-label small">Owner/Admin password</label>
                        <input
                            id="staff-access-verify-password"
                            name="current_password"
                            type="password"
                            class="form-control @error('current_password') is-invalid @enderror"
                            required
                            autocomplete="current-password"
                        >
                        @error('current_password')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    @if (auth()->user()?->hasMfaEnabled())
                        <div class="col-md-4">
                            <label for="staff-access-verify-mfa" class="form-label small">MFA or Backup Code</label>
                            <input
                                id="staff-access-verify-mfa"
                                name="mfa_code"
                                type="text"
                                maxlength="32"
                                class="form-control @error('mfa_code') is-invalid @enderror"
                                placeholder="123456 or XXXX-XXXX"
                                required
                            >
                            @error('mfa_code')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    @endif

                    <div class="col-md-3">
                        <button type="submit" class="btn btn-primary w-100" data-loading-label="Verifying...">Unlock Staff Controls</button>
                    </div>
                </form>
            </div>
        @else
            <div class="p-3 rounded-3 mb-3" style="background: #141414; border: 1px solid #2A2A2A;">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <div>
                        <div class="fw-semibold text-white">Create Staff Account</div>
                        <div class="small" style="color: #BDBDBD;">Only Owner/Admin can provision new staff accounts. Role assignment is restricted to Staff.</div>
                    </div>
                    <a href="{{ route('owner.staff.index') }}" class="btn btn-sm btn-outline-light">Manage Existing Staff</a>
                </div>

                <form method="POST" action="{{ route('owner.settings.staff-access.create') }}" class="row g-3" data-settings-form data-safe-submit>
                    @csrf
                    <div class="col-md-6">
                        <label for="settings-staff-name" class="form-label small">Full name</label>
                        <input id="settings-staff-name" name="name" type="text" class="form-control @error('name') is-invalid @enderror" value="{{ old('name') }}" required maxlength="255">
                        @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label for="settings-staff-username" class="form-label small">Username</label>
                        <input id="settings-staff-username" name="username" type="text" class="form-control @error('username') is-invalid @enderror" value="{{ old('username') }}" required maxlength="255">
                        @error('username')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label for="settings-staff-email" class="form-label small">Email address</label>
                        <input id="settings-staff-email" name="email" type="email" class="form-control @error('email') is-invalid @enderror" value="{{ old('email') }}" required maxlength="255">
                        @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label for="settings-staff-phone" class="form-label small">Phone (optional)</label>
                        <input id="settings-staff-phone" name="phone" type="text" class="form-control @error('phone') is-invalid @enderror" value="{{ old('phone') }}" maxlength="32">
                        @error('phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label for="settings-staff-password" class="form-label small">Password (12+ chars, mixed, number, symbol)</label>
                        <input id="settings-staff-password" name="password" type="password" class="form-control @error('password') is-invalid @enderror" required autocomplete="new-password">
                        @error('password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label for="settings-staff-password-confirm" class="form-label small">Confirm password</label>
                        <input id="settings-staff-password-confirm" name="password_confirmation" type="password" class="form-control" required autocomplete="new-password">
                    </div>
                    <div class="col-md-4">
                        <label for="settings-staff-status" class="form-label small">Account status</label>
                        <select id="settings-staff-status" name="is_active" class="form-select @error('is_active') is-invalid @enderror" required>
                            <option value="1" @selected(old('is_active', '1') === '1')>Active (Can sign in immediately)</option>
                            <option value="0" @selected(old('is_active') === '0')>Inactive (Disabled until activated)</option>
                        </select>
                        @error('is_active')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12 d-flex flex-wrap align-items-center justify-content-between gap-2 pt-1">
                        <span class="small" style="color: #BDBDBD;">Role: <strong class="text-white">Staff</strong> (Owner/Admin accounts cannot be created here)</span>
                        <button type="submit" class="btn btn-primary" data-loading-label="Creating Staff...">Create Staff Account</button>
                    </div>
                </form>
            </div>

            @if ($staffAccounts->isNotEmpty())
                <div class="eb-table-card">
                    <div class="table-responsive">
                        <table class="table table-dark eb-responsive-table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th>Username</th>
                                    <th>Email</th>
                                    <th>Status</th>
                                    <th class="text-end">Manage</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($staffAccounts as $staffAccount)
                                    <tr>
                                        <td class="text-white fw-semibold eb-cell-primary" data-label="Name">{{ $staffAccount->name }}</td>
                                        <td data-label="Username" style="color: #BDBDBD;">{{ $staffAccount->username }}</td>
                                        <td data-label="Email" style="color: #BDBDBD;">{{ $staffAccount->email }}</td>
                                        <td data-label="Status">
                                            <x-status-badge :variant="$staffAccount->is_active ? 'success' : 'neutral'" :label="$staffAccount->is_active ? 'Active' : 'Inactive'" />
                                        </td>
                                        <td class="text-end eb-cell-actions">
                                            <a href="{{ route('owner.staff.edit', $staffAccount) }}" class="btn btn-sm btn-outline-light">Edit</a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        @endif
    </div>
</section>

<!-- Categories & Units Management -->
<div class="eb-panel-card mb-4" id="categories-units">
    <div class="eb-panel-header">
        <div class="eb-panel-title">
            <span id="categories-title">Categories and measurement units</span>
        </div>
        <span class="small" style="color: #BDBDBD;">Deactivating preserves all historical records</span>
    </div>
    <div class="eb-panel-body">
        <div class="row g-4">
            <div class="col-xl-6">
                <h3 class="h6 fw-bold text-white mb-3">Inventory Categories</h3>
                <form method="POST" action="{{ route('owner.settings.categories.store') }}" class="row g-2 mb-3" data-settings-form data-safe-submit>
                    @csrf
                    <div class="col-sm-5">
                        <label class="visually-hidden" for="new-category-name">New category name</label>
                        <input id="new-category-name" name="name" class="form-control" placeholder="Category name" required maxlength="255">
                    </div>
                    <div class="col-sm-5">
                        <label class="visually-hidden" for="new-category-description">Category description</label>
                        <input id="new-category-description" name="description" class="form-control" placeholder="Description (optional)" maxlength="1000">
                    </div>
                    <div class="col-sm-2">
                        <button class="btn btn-primary w-100" type="submit">Add</button>
                    </div>
                </form>

                @forelse ($categories as $category)
                    <div class="p-3 rounded-3 mb-2" style="background: #141414; border: 1px solid #2A2A2A;">
                        <form method="POST" action="{{ route('owner.settings.categories.update', $category) }}" class="row g-2 align-items-center" data-settings-form data-safe-submit>
                            @csrf
                            @method('PUT')
                            <div class="col-md-5">
                                <label class="visually-hidden" for="category-name-{{ $category->id }}">Category name</label>
                                <input id="category-name-{{ $category->id }}" name="name" class="form-control form-control-sm" value="{{ $category->name }}" required maxlength="255">
                            </div>
                            <div class="col-md-5">
                                <label class="visually-hidden" for="category-description-{{ $category->id }}">Description</label>
                                <input id="category-description-{{ $category->id }}" name="description" class="form-control form-control-sm" value="{{ $category->description }}" placeholder="Optional description" maxlength="1000">
                            </div>
                            <div class="col-md-2">
                                <button class="btn btn-sm btn-outline-light w-100" type="submit" data-loading-label="Saving...">Save</button>
                            </div>
                        </form>
                        <form method="POST"
                              action="{{ route('owner.settings.categories.status', $category) }}"
                              class="mt-2 d-flex align-items-center justify-content-between"
                              data-safe-submit
                              data-confirm-title="Update Category Status?"
                              data-confirm-message="Change the active status of category {{ $category->name }}?"
                              data-confirm-button="Yes, Update"
                              data-confirm-variant="{{ $category->is_active ? 'btn-warning text-dark' : 'btn-primary' }}">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="is_active" value="{{ $category->is_active ? 0 : 1 }}">
                            <x-status-badge :variant="$category->is_active ? 'success' : 'neutral'" :label="$category->is_active ? 'Active' : 'Inactive'" />
                            <button class="btn btn-sm {{ $category->is_active ? 'btn-outline-warning' : 'btn-outline-success' }}" type="submit">
                                {{ $category->is_active ? 'Deactivate' : 'Activate' }}
                            </button>
                        </form>
                    </div>
                @empty
                    <p class="small mb-0" style="color: #BDBDBD;">No categories have been created.</p>
                @endforelse
            </div>

            <div class="col-xl-6">
                <h3 class="h6 fw-bold text-white mb-3">Measurement Units</h3>
                <form method="POST" action="{{ route('owner.settings.units.store') }}" class="row g-2 mb-3" data-settings-form data-safe-submit>
                    @csrf
                    <div class="col-sm-4">
                        <label class="visually-hidden" for="new-unit-name">New unit name</label>
                        <input id="new-unit-name" name="name" class="form-control" placeholder="Unit name" required maxlength="255">
                    </div>
                    <div class="col-sm-3">
                        <label class="visually-hidden" for="new-unit-short-name">Short name</label>
                        <input id="new-unit-short-name" name="short_name" class="form-control" placeholder="Short (kg)" required maxlength="255">
                    </div>
                    <div class="col-sm-3">
                        <label class="visually-hidden" for="new-unit-description">Unit description</label>
                        <input id="new-unit-description" name="description" class="form-control" placeholder="Description" maxlength="1000">
                    </div>
                    <div class="col-sm-2">
                        <button class="btn btn-primary w-100" type="submit">Add</button>
                    </div>
                </form>

                @forelse ($units as $unit)
                    <div class="p-3 rounded-3 mb-2" style="background: #141414; border: 1px solid #2A2A2A;">
                        <form method="POST" action="{{ route('owner.settings.units.update', $unit) }}" class="row g-2 align-items-center" data-settings-form data-safe-submit>
                            @csrf
                            @method('PUT')
                            <div class="col-md-4">
                                <label class="visually-hidden" for="unit-name-{{ $unit->id }}">Unit name</label>
                                <input id="unit-name-{{ $unit->id }}" name="name" class="form-control form-control-sm" value="{{ $unit->name }}" required maxlength="255">
                            </div>
                            <div class="col-md-3">
                                <label class="visually-hidden" for="unit-short-name-{{ $unit->id }}">Short name</label>
                                <input id="unit-short-name-{{ $unit->id }}" name="short_name" class="form-control form-control-sm" value="{{ $unit->short_name }}" required maxlength="255">
                            </div>
                            <div class="col-md-3">
                                <label class="visually-hidden" for="unit-description-{{ $unit->id }}">Description</label>
                                <input id="unit-description-{{ $unit->id }}" name="description" class="form-control form-control-sm" value="{{ $unit->description }}" placeholder="Description" maxlength="1000">
                            </div>
                            <div class="col-md-2">
                                <button class="btn btn-sm btn-outline-light w-100" type="submit" data-loading-label="Saving...">Save</button>
                            </div>
                        </form>
                        <form method="POST"
                              action="{{ route('owner.settings.units.status', $unit) }}"
                              class="mt-2 d-flex align-items-center justify-content-between"
                              data-safe-submit
                              data-confirm-title="Update Unit Status?"
                              data-confirm-message="Change the active status of unit {{ $unit->name }}?"
                              data-confirm-button="Yes, Update"
                              data-confirm-variant="{{ $unit->is_active ? 'btn-warning text-dark' : 'btn-primary' }}">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="is_active" value="{{ $unit->is_active ? 0 : 1 }}">
                            <x-status-badge :variant="$unit->is_active ? 'success' : 'neutral'" :label="$unit->is_active ? 'Active' : 'Inactive'" />
                            <button class="btn btn-sm {{ $unit->is_active ? 'btn-outline-warning' : 'btn-outline-success' }}" type="submit">
                                {{ $unit->is_active ? 'Deactivate' : 'Activate' }}
                            </button>
                        </form>
                    </div>
                @empty
                    <p class="small mb-0" style="color: #BDBDBD;">No measurement units have been created.</p>
                @endforelse
            </div>
        </div>
    </div>
</div>

<!-- Notifications, Appearance, Health, and Mobile App -->
<div class="row g-4" id="operational-status">
    <div class="col-lg-6">
        <section class="eb-panel-card h-100" aria-labelledby="notification-settings-title">
            <div class="eb-panel-header">
                <div class="eb-panel-title">
                    <span id="notification-settings-title">Inventory alerts</span>
                </div>
                <x-status-badge variant="success" label="In-App Active" />
            </div>
            <div class="eb-panel-body">
                <ul class="small mb-0 ps-3" style="color: #BDBDBD; line-height: 1.75;">
                    <li>Low-stock, out-of-stock, and reorder warnings appear immediately on dashboards and the top alert bell using each item's thresholds.</li>
                    <li>Recent 7-day spoilage alerts notify Owner/Admin across all accounts and Staff for their own entries.</li>
                </ul>
            </div>
        </section>
    </div>

    <div class="col-lg-6">
        <section class="eb-panel-card h-100" aria-labelledby="appearance-settings-title">
            <div class="eb-panel-header">
                <div class="eb-panel-title">
                    <span id="appearance-settings-title">Interface preferences</span>
                </div>
                <x-status-badge variant="neutral" label="Eustace Dark UI" />
            </div>
            <div class="eb-panel-body">
                <dl class="row mb-0 small">
                    <dt class="col-5 mb-2" style="color: #BDBDBD;">Theme</dt>
                    <dd class="col-7 mb-2 text-white fw-semibold">Dark theme (Eustace Batchoy Standard)</dd>
                    <dt class="col-5 mb-0" style="color: #BDBDBD;">Sidebar</dt>
                    <dd class="col-7 mb-0" style="color: #BDBDBD;">Collapse state saves automatically in this browser.</dd>
                </dl>
            </div>
        </section>
    </div>

    <div class="col-12" id="mobile-app-download">
        <section class="eb-panel-card" aria-labelledby="mobile-app-title">
            <div class="eb-panel-header">
                <div class="eb-panel-title">
                    <span id="mobile-app-title">Download Android App</span>
                </div>
                @php($externalApkUrl = \App\Http\Controllers\AppDownloadController::validatedExternalApkUrl())
                <x-status-badge
                    :variant="($apkMeta['exists'] || $externalApkUrl) ? 'success' : 'warning'"
                    :label="$apkMeta['exists'] ? ('APK Ready • ' . $apkMeta['size_label']) : ($externalApkUrl ? 'Direct APK URL Active' : 'Upload APK Required')" />
            </div>
            <div class="eb-panel-body">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-4">
                    <div style="max-width: 560px; flex: 1 1 300px;">
                        <p class="small mb-3" style="color: #BDBDBD;">
                            Install the MyBatchoy Android companion app directly from this server — no GitHub account or release page needed. Scanning the QR code or pressing Download starts the <strong>mybatchoy.apk</strong> download automatically.
                        </p>

                        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                            <a href="{{ $apkUrl }}" download="mybatchoy.apk" class="btn btn-primary">
                                Download Android APK
                            </a>
                            @if ($apkMeta['exists'] && $apkMeta['updated_at'])
                                <span class="small" style="color: #BDBDBD;">Updated {{ $apkMeta['updated_at'] }}</span>
                            @endif
                        </div>

                        <form method="POST" action="{{ route('owner.settings.apk.upload') }}" enctype="multipart/form-data" class="p-3 rounded-3" style="background: #141414; border: 1px solid #2C2C2C;" data-settings-form data-safe-submit>
                            @csrf
                            <label for="apk-upload-input" class="form-label small mb-1">
                                {{ $apkMeta['exists'] ? 'Replace Hosted APK File (mybatchoy.apk)' : 'Upload Built Android APK (mybatchoy.apk)' }}
                            </label>
                            <div class="d-flex flex-wrap gap-2 align-items-center">
                                <input id="apk-upload-input" type="file" name="apk_file" accept=".apk,application/vnd.android.package-archive" class="form-control form-control-sm @error('apk_file') is-invalid @enderror" style="max-width: 340px;" required>
                                <button type="submit" class="btn btn-sm btn-warning" data-loading-label="Uploading APK...">
                                    Upload APK
                                </button>
                            </div>
                            @error('apk_file')
                                <div class="text-danger small mt-1">{{ $message }}</div>
                            @enderror
                            <div class="form-text mt-1">
                                Upload your built Android installer package here, or ask your System Administrator to configure an external download link. Direct link: <code>{{ $qrApkUrl }}</code>
                            </div>
                        </form>
                    </div>
                    <div class="text-center mx-auto mx-md-0">
                        <div
                            class="eb-offline-qr rounded bg-white p-2 d-inline-flex align-items-center justify-content-center mx-auto"
                            style="width: 160px; height: 160px;"
                            data-qr-text="{{ $qrApkUrl }}"
                            data-qr-encoded="{{ rawurlencode($qrApkUrl) }}"
                            data-qr-size="160"
                            role="img"
                            aria-label="QR code to auto-download MyBatchoy Android APK"
                        ></div>
                        <div class="small mt-2 fw-semibold text-white">Scan to auto-download APK</div>
                        <div class="small" style="color: #9E9E9E; max-width: 210px; word-break: break-all; font-size: 0.7rem;">{{ $qrApkUrl }}</div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</div>

@include('components.mfa-setup-modal', ['user' => auth()->user()])
@endsection
