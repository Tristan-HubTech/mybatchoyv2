@extends('layouts.app')

@section('title', 'My Profile')

@section('content')
@php
    $currentUser = auth()->user();
    $dashRoute = route($currentUser?->dashboardRouteName() ?? 'staff.dashboard');
    $isSupplierUser = $currentUser?->isSupplier() ?? false;
@endphp

<x-page-header
    section="Account"
    title="My Profile"
    subtitle="Update your name, contact details, password, and 2FA security. Your role and username stay protected.">
    <x-slot:actions>
        @if ($isSupplierUser)
            <a href="{{ route('supplier.profile') }}" class="btn btn-outline-warning">Company Contact Profile</a>
        @endif
        <a href="{{ $dashRoute }}" class="btn btn-outline-light">&larr; Back to Dashboard</a>
    </x-slot:actions>
</x-page-header>

<x-alert-banner />

<div class="row g-4">
    <div class="col-xl-4">
        <div class="eb-panel-card h-100">
            <div class="eb-panel-header">
                <div class="eb-panel-title">
                    <span>Account Access</span>
                </div>
                <x-status-badge
                    :variant="$user->is_active ? 'success' : 'neutral'"
                    :label="$user->is_active ? 'Active' : 'Inactive'" />
            </div>
            <div class="eb-panel-body">
                <dl class="row mb-0 small">
                    <dt class="col-5 mb-3" style="color: #BDBDBD;">Role</dt>
                    <dd class="col-7 mb-3 fw-bold text-white">{{ $user->role?->label ?? 'Unassigned' }}</dd>

                    <dt class="col-5 mb-3" style="color: #BDBDBD;">Username</dt>
                    <dd class="col-7 mb-3 font-monospace text-warning">{{ $user->username }}</dd>

                    <dt class="col-5 mb-0" style="color: #BDBDBD;">Account Status</dt>
                    <dd class="col-7 mb-0 text-white">{{ $user->is_active ? 'Active' : 'Inactive' }}</dd>
                </dl>
            </div>
        </div>
    </div>

    <div class="col-xl-8">
        <div class="eb-panel-card mb-4">
            <div class="eb-panel-header">
                <div class="eb-panel-title">
                    <span>Personal Information</span>
                </div>
            </div>
            <div class="eb-panel-body">
                <form method="POST" action="{{ route('profile.update') }}" data-safe-submit>
                    @csrf
                    @method('PUT')
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="profile-name" class="form-label">Full name <span class="text-danger">*</span></label>
                            <input id="profile-name" name="name" class="form-control" value="{{ old('name', $user->name) }}" required maxlength="255">
                        </div>
                        <div class="col-md-6">
                            <label for="profile-email" class="form-label">Email <span class="text-danger">*</span></label>
                            <input id="profile-email" name="email" type="email" class="form-control" value="{{ old('email', $user->email) }}" required maxlength="255">
                        </div>
                        <div class="col-md-6">
                            <label for="profile-phone" class="form-label">Phone</label>
                            <input id="profile-phone" name="phone" class="form-control" value="{{ old('phone', $user->phone) }}" placeholder="e.g., 0917 123 4567" maxlength="32">
                        </div>
                    </div>
                    <div class="mt-4 pt-3 border-top" style="border-color: #2A2A2A !important;">
                        <button class="btn btn-primary px-4" type="submit" data-loading-label="Saving profile...">Save profile</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="eb-panel-card">
            <div class="eb-panel-header">
                <div class="eb-panel-title">
                    <span>Change Password</span>
                </div>
                <div class="d-flex align-items-center gap-2">
                    @if ($user->hasMfaEnabled())
                        <x-status-badge variant="success" label="MFA Protected" />
                    @endif
                    <x-status-badge variant="warning" label="Min 12 chars" />
                </div>
            </div>
            <div class="eb-panel-body">
                <form method="POST" action="{{ route('profile.password') }}" data-password-form data-safe-submit>
                    @csrf
                    @method('PUT')
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label for="current-password" class="form-label">Current password <span class="text-danger">*</span></label>
                            <input id="current-password" name="current_password" type="password" class="form-control" required autocomplete="current-password">
                        </div>
                        <div class="col-md-4">
                            <label for="new-password" class="form-label">New password <span class="text-danger">*</span></label>
                            <input id="new-password" name="password" type="password" class="form-control" required minlength="12" autocomplete="new-password" aria-describedby="password-policy">
                        </div>
                        <div class="col-md-4">
                            <label for="new-password-confirmation" class="form-label">Confirm new password <span class="text-danger">*</span></label>
                            <input id="new-password-confirmation" name="password_confirmation" type="password" class="form-control" required minlength="12" autocomplete="new-password">
                        </div>
                        @if ($user->hasMfaEnabled())
                            <div class="col-md-6">
                                <label for="password-mfa-code" class="form-label">Authenticator or Backup Code <span class="text-danger">*</span></label>
                                <input
                                    id="password-mfa-code"
                                    name="mfa_code"
                                    type="text"
                                    maxlength="32"
                                    class="form-control @error('mfa_code') is-invalid @enderror"
                                    placeholder="123456 or XXXX-XXXX"
                                    autocomplete="one-time-code"
                                    required
                                >
                                @error('mfa_code')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <div class="form-text">Required because Authenticator App MFA is active on your account.</div>
                            </div>
                        @endif
                    </div>
                    <div id="password-policy" class="form-text mt-2">
                        Use at least 12 characters with uppercase and lowercase letters, a number, and a symbol. Your new password must differ from your current one.
                    </div>
                    <div class="mt-4 pt-3 border-top" style="border-color: #2A2A2A !important;">
                        <button class="btn btn-warning px-4" type="submit" data-loading-label="Updating password...">Update password</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="eb-panel-card mt-4" id="mfa-security-card">
            <div class="eb-panel-header">
                <div class="eb-panel-title">
                    <span>Multi-Factor Authentication (2FA)</span>
                </div>
                @if ($user->hasMfaEnabled())
                    <x-status-badge variant="success" label="Active" />
                @elseif ($user->requiresMfaEnrollment())
                    <x-status-badge variant="danger" label="Setup Required" />
                @else
                    <x-status-badge variant="neutral" label="Not Enabled" />
                @endif
            </div>
            <div class="eb-panel-body">
                <p class="small mb-3" style="color: #BDBDBD;">
                    Add an extra layer of account protection using Google Authenticator, Microsoft Authenticator, or another compatible TOTP app along with single-use backup recovery codes.
                </p>

                @if ($user->hasMfaEnabled())
                    <div class="p-3 rounded-3 mb-3" style="background: #141414; border: 1px solid #2A2A2A;">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <div class="fw-semibold text-white">Authenticator App Active</div>
                                <div class="small" style="color: #BDBDBD;">
                                    Remaining backup recovery codes: <strong class="text-white">{{ $user->remainingBackupCodesCount() }}</strong>
                                </div>
                            </div>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-sm btn-outline-warning" data-mfa-regenerate-trigger>
                                    Regenerate Backup Codes
                                </button>
                                @if (!$user->mfa_required)
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-outline-danger"
                                        data-bs-toggle="collapse"
                                        data-bs-target="#profile-disable-mfa-panel"
                                        aria-expanded="false"
                                        aria-controls="profile-disable-mfa-panel"
                                    >
                                        Disable MFA
                                    </button>
                                @endif
                            </div>
                        </div>
                    </div>

                    @if (!$user->mfa_required)
                        <div class="collapse" id="profile-disable-mfa-panel">
                            <form method="POST" action="{{ route('profile.mfa.disable') }}" class="row g-3 p-3 rounded-3" style="background: #141414; border: 1px solid #2A2A2A;" data-safe-submit>
                                @csrf
                                @method('DELETE')
                                <div class="col-md-5">
                                    <label for="profile-disable-mfa-password" class="form-label small">Current Password</label>
                                    <input
                                        id="profile-disable-mfa-password"
                                        name="current_password"
                                        type="password"
                                        class="form-control"
                                        required
                                        autocomplete="current-password"
                                    >
                                </div>
                                <div class="col-md-4">
                                    <label for="profile-disable-mfa-code" class="form-label small">Authenticator or Backup Code</label>
                                    <input
                                        id="profile-disable-mfa-code"
                                        name="mfa_code"
                                        type="text"
                                        maxlength="32"
                                        class="form-control"
                                        placeholder="123456 or XXXX-XXXX"
                                        required
                                    >
                                </div>
                                <div class="col-md-3 d-flex align-items-end">
                                    <button type="submit" class="btn btn-danger w-100" data-loading-label="Disabling...">
                                        Confirm Disable
                                    </button>
                                </div>
                            </form>
                        </div>
                    @endif
                @else
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 p-3 rounded-3" style="background: #141414; border: 1px solid #2A2A2A;">
                        <div class="small" style="color: #BDBDBD;">
                            {{ $user->requiresMfaEnrollment() ? 'Mandatory enrollment must be completed before continuing.' : 'Set up an authenticator app and store your recovery codes securely.' }}
                        </div>
                        <button type="button" class="btn btn-primary" id="profile-open-mfa-setup-btn" data-mfa-setup-trigger>
                            Set Up Authenticator App MFA
                        </button>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>

@include('components.mfa-setup-modal', ['user' => $user])
@endsection
