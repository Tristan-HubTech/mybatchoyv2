@extends('layouts.app')

@section('title', 'MFA Verification — MyBatchoy')

@section('content')
<div class="container py-4">
    <div class="row justify-content-center">
        <div class="col-md-7 col-lg-5">
            <div class="eb-auth-card">
                <div class="eb-auth-header">
                    <img src="{{ asset('images/eustace-mascot.jpg') }}" alt="MyBatchoy" class="eb-auth-logo">
                    <h1 class="h4 fw-bold text-white mb-1">Two-Factor Verification</h1>
                    <p class="small mb-0" style="color: #BDBDBD;">
                        Signing in as <strong class="text-white">{{ $challengeUsername }}</strong>
                    </p>
                </div>

                <div class="eb-auth-body">
                    <div class="eb-alert eb-alert-info small py-2 mb-3">
                        Enter the 6-digit code from your authenticator app, or enter one of your single-use backup recovery codes.
                    </div>

                    <x-alert-banner />

                    <form method="POST" action="{{ route('login.mfa.verify') }}" data-safe-submit>
                        @csrf
                        <div class="mb-3">
                            <label for="mfa-challenge-code" class="form-label">Authenticator or Backup Recovery Code</label>
                            <input
                                id="mfa-challenge-code"
                                type="text"
                                name="code"
                                maxlength="32"
                                autocomplete="one-time-code"
                                class="form-control form-control-lg text-center fw-bold @error('code') is-invalid @enderror"
                                style="letter-spacing: 0.14em;"
                                placeholder="123456 or XXXX-XXXX"
                                required
                                autofocus
                            >
                            @error('code')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <button type="submit" class="btn btn-primary w-100 py-2 fw-bold" data-loading-label="Verifying code...">
                            Verify and Sign In
                        </button>
                    </form>
                </div>

                <div class="eb-auth-footer text-center">
                    <form method="POST" action="{{ route('login.mfa.cancel') }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-link text-warning text-decoration-none fw-semibold p-0">
                            &larr; Cancel Sign In
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

