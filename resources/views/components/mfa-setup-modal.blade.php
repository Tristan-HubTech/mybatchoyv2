@php
    $mfaUser = $user ?? auth()->user();
    $mfaMandatory = (bool) ($mandatory ?? ($mfaUser?->requiresMfaEnrollment() ?? false));
    $mfaAutoOpen = (bool) ($autoOpen ?? ($mfaMandatory || (request()->boolean('setup_mfa') && !($mfaUser?->hasMfaEnabled()))));
@endphp

@once
    <style>
        .mfa-modal-surface {
            background: #141414;
            border: 1px solid #2A2A2A;
            color: #FFFFFF;
            border-radius: 16px;
            box-shadow: 0 24px 64px rgba(0, 0, 0, 0.65);
        }

        .mfa-stepper {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 10px;
        }

        .mfa-step-pill {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 10px 12px;
            border-radius: 12px;
            background: #1B1B1B;
            border: 1px solid #2A2A2A;
            color: #BDBDBD;
            font-size: 0.85rem;
            font-weight: 500;
            transition: border-color 0.2s ease, background-color 0.2s ease, color 0.2s ease;
        }

        .mfa-step-pill.is-active {
            background: rgba(229, 57, 53, 0.14);
            border-color: #E53935;
            color: #FFFFFF;
            font-weight: 600;
        }

        .mfa-step-pill.is-complete {
            background: rgba(76, 175, 80, 0.14);
            border-color: rgba(76, 175, 80, 0.55);
            color: #FFFFFF;
        }

        .mfa-step-num {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 26px;
            height: 26px;
            border-radius: 999px;
            background: #242424;
            color: #FFFFFF;
            font-size: 0.8rem;
            font-weight: 700;
            flex-shrink: 0;
        }

        .mfa-step-pill.is-active .mfa-step-num {
            background: #E53935;
        }

        .mfa-step-pill.is-complete .mfa-step-num {
            background: #4CAF50;
        }

        .mfa-qr-frame {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 12px;
            background: #FFFFFF;
            border-radius: 12px;
            min-width: 204px;
            min-height: 204px;
        }

        .mfa-manual-key-box {
            background: #111111;
            border: 1px solid #2A2A2A;
            border-radius: 10px;
            padding: 10px 12px;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 0.92rem;
            letter-spacing: 0.08em;
            color: #FFC107;
            word-break: break-all;
        }

        .mfa-backup-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }

        .mfa-backup-code-chip {
            background: #111111;
            border: 1px solid #2F2F2F;
            border-radius: 10px;
            padding: 10px 12px;
            text-align: center;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 1rem;
            font-weight: 700;
            letter-spacing: 0.12em;
            color: #FFFFFF;
        }

        @media (max-width: 575.98px) {
            .mfa-stepper {
                grid-template-columns: 1fr;
            }

            .mfa-backup-grid {
                grid-template-columns: 1fr;
            }
        }

        #mfa-print-sheet {
            display: none;
        }

        @media print {
            body * {
                visibility: hidden !important;
            }

            #mfa-print-sheet,
            #mfa-print-sheet * {
                visibility: visible !important;
            }

            #mfa-print-sheet {
                display: block !important;
                position: fixed;
                inset: 0;
                background: #FFFFFF !important;
                color: #111111 !important;
                padding: 32px;
                z-index: 99999;
                font-family: system-ui, -apple-system, sans-serif;
            }

            #mfa-print-sheet ol {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 10px 24px;
                margin-top: 20px;
                padding-left: 24px;
                font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
                font-size: 15px;
                font-weight: 700;
            }
        }
    </style>
@endonce

<div
    class="modal fade"
    id="mfaSetupModal"
    tabindex="-1"
    aria-labelledby="mfaSetupModalTitle"
    aria-hidden="true"
    data-bs-backdrop="static"
    data-bs-keyboard="false"
    data-start-url="{{ route('profile.mfa.start') }}"
    data-verify-url="{{ route('profile.mfa.verify') }}"
    data-confirm-url="{{ route('profile.mfa.confirm') }}"
    data-cancel-url="{{ route('profile.mfa.cancel') }}"
    data-csrf-token="{{ csrf_token() }}"
    data-mandatory="{{ $mfaMandatory ? 'true' : 'false' }}"
    data-auto-open="{{ $mfaAutoOpen ? 'true' : 'false' }}"
>
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content mfa-modal-surface">
            <div class="modal-header border-bottom" style="border-color: #2A2A2A !important;">
                <div>
                    <h5 class="modal-title fw-bold mb-1" id="mfaSetupModalTitle">Set Up Multi-Factor Authentication</h5>
                    <p class="small mb-0" style="color: #BDBDBD;">
                        Protect your MyBatchoy account with time-based authenticator codes and single-use backup codes.
                    </p>
                </div>
                <button
                    type="button"
                    class="btn-close btn-close-white {{ $mfaMandatory ? 'd-none' : '' }}"
                    data-mfa-close-btn
                    aria-label="Close MFA Setup"
                ></button>
            </div>

            <div class="modal-body p-4">
                <div class="alert alert-warning py-2 small mb-3 {{ $mfaMandatory ? '' : 'd-none' }}" data-mfa-mandatory-note>
                    Multi-factor authentication setup is required before you can continue accessing your account.
                </div>

                <div class="mfa-stepper mb-4" aria-label="MFA Setup Steps">
                    <div class="mfa-step-pill is-active" data-mfa-step-indicator="1">
                        <span class="mfa-step-num">1</span>
                        <span>Scan QR Code</span>
                    </div>
                    <div class="mfa-step-pill" data-mfa-step-indicator="2">
                        <span class="mfa-step-num">2</span>
                        <span>Verify Authenticator</span>
                    </div>
                    <div class="mfa-step-pill" data-mfa-step-indicator="3">
                        <span class="mfa-step-num">3</span>
                        <span>Backup Recovery Codes</span>
                    </div>
                </div>

                <div class="alert d-none mb-3" data-mfa-alert role="alert"></div>

                <!-- Step 1: Scan QR Code -->
                <div data-mfa-step-panel="1">
                    <div class="row g-4 align-items-center">
                        <div class="col-md-5 text-center">
                            <div class="mfa-qr-frame" id="mfa-qr-container"></div>
                        </div>
                        <div class="col-md-7">
                            <h6 class="fw-bold text-white mb-2">Step 1: Scan with Authenticator App</h6>
                            <p class="small mb-3" style="color: #BDBDBD;">
                                Open Google Authenticator, Microsoft Authenticator, or another compatible TOTP authenticator app and scan this QR code.
                            </p>

                            <div class="mb-3">
                                <label class="form-label small fw-semibold text-white mb-1">Manual Setup Key</label>
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <code class="mfa-manual-key-box flex-grow-1" id="mfa-manual-key"></code>
                                    <button type="button" class="btn btn-sm btn-outline-light" id="mfa-copy-key-btn">
                                        Copy Key
                                    </button>
                                </div>
                                <div id="mfa-key-copy-status" class="small mt-2"></div>
                            </div>

                            <div class="d-flex flex-wrap justify-content-end gap-2 mt-4">
                                <button
                                    type="button"
                                    class="btn btn-outline-light {{ $mfaMandatory ? 'd-none' : '' }}"
                                    data-mfa-cancel-btn
                                >
                                    Cancel
                                </button>
                                <button type="button" class="btn btn-primary" id="mfa-to-step2-btn">
                                    Next: Verify Code
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Step 2: Verify Authenticator -->
                <div class="d-none" data-mfa-step-panel="2">
                    <h6 class="fw-bold text-white mb-2">Step 2: Verify 6-Digit Authenticator Code</h6>
                    <p class="small mb-3" style="color: #BDBDBD;">
                        Enter the current 6-digit code shown in your authenticator app to confirm enrollment before generating backup recovery codes.
                    </p>

                    <form id="mfa-verify-form" novalidate>
                        <div class="mb-3" style="max-width: 320px;">
                            <label for="mfa-verify-code" class="form-label small fw-semibold text-white">Authenticator Code</label>
                            <input
                                id="mfa-verify-code"
                                name="code"
                                type="text"
                                inputmode="numeric"
                                autocomplete="one-time-code"
                                maxlength="6"
                                class="form-control form-control-lg text-center fw-bold"
                                style="background: #111111; border-color: #333333; color: #FFFFFF; letter-spacing: 0.25em;"
                                placeholder="000000"
                                required
                            >
                        </div>

                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-4">
                            <button type="button" class="btn btn-outline-light" id="mfa-back-step1-btn">
                                Back to QR Code
                            </button>
                            <button type="submit" class="btn btn-primary" id="mfa-verify-submit-btn">
                                Verify Authenticator Code
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Step 3: Backup Recovery Codes -->
                <div class="d-none" data-mfa-step-panel="3">
                    <h6 class="fw-bold text-white mb-2">Step 3: Save Your Backup Recovery Codes</h6>
                    <div class="alert alert-warning small py-2 mb-3">
                        <strong>Important:</strong> Save these recovery codes somewhere secure (password manager, encrypted note, or printed sheet). Each backup code can only be used <strong>once</strong>.
                    </div>

                    <div class="mfa-backup-grid mb-3" id="mfa-backup-codes-list" aria-live="polite"></div>

                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <button type="button" class="btn btn-outline-light" id="mfa-copy-backup-btn">
                            Copy Backup Codes
                        </button>
                        <button type="button" class="btn btn-outline-light" id="mfa-print-backup-btn">
                            Print Backup Codes
                        </button>
                    </div>

                    <div id="mfa-ack-status" class="small d-none mb-2" role="status"></div>

                    <div id="mfa-discard-confirm" class="alert alert-danger d-none py-2 px-3 mb-3">
                        <div class="small mb-2">
                            Closing before clicking <strong>Continue</strong> cancels MFA activation and invalidates these backup codes. Discard setup?
                        </div>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-danger" id="mfa-discard-confirm-yes">Yes, Discard Setup</button>
                            <button type="button" class="btn btn-sm btn-outline-light" id="mfa-discard-confirm-no">Keep Setting Up</button>
                        </div>
                    </div>

                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-3 border-top" style="border-color: #2A2A2A !important;">
                        <span class="small" style="color: #BDBDBD;">
                            Copy or print your backup codes first to enable Continue.
                        </span>
                        <button
                            type="button"
                            class="btn btn-primary"
                            id="mfa-continue-btn"
                            disabled
                            aria-disabled="true"
                        >
                            Continue
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

@if ($mfaUser && $mfaUser->hasMfaEnabled())
    <div
        class="modal fade"
        id="mfaRegenerateModal"
        tabindex="-1"
        aria-labelledby="mfaRegenerateModalTitle"
        aria-hidden="true"
        data-bs-backdrop="static"
        data-bs-keyboard="false"
        data-regenerate-url="{{ route('profile.mfa.backup-codes.regenerate') }}"
        data-csrf-token="{{ csrf_token() }}"
        data-account="{{ $mfaUser->username }}"
    >
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content mfa-modal-surface">
                <div class="modal-header border-bottom" style="border-color: #2A2A2A !important;">
                    <h5 class="modal-title fw-bold" id="mfaRegenerateModalTitle">Regenerate Backup Recovery Codes</h5>
                    <button type="button" class="btn-close btn-close-white" data-regen-close-btn aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="alert d-none mb-3" data-regen-alert role="alert"></div>

                    <div data-regen-form-panel>
                        <div class="alert alert-warning small py-2 mb-3">
                            Generating new backup recovery codes will <strong>immediately invalidate</strong> all remaining unused codes.
                        </div>

                        <form id="mfa-regenerate-form" novalidate>
                            <div class="mb-3">
                                <label for="mfa-regen-password" class="form-label small fw-semibold text-white">Current Password</label>
                                <input
                                    id="mfa-regen-password"
                                    type="password"
                                    class="form-control"
                                    style="background: #111111; border-color: #333333; color: #FFFFFF;"
                                    required
                                    autocomplete="current-password"
                                >
                            </div>

                            <div class="mb-3">
                                <label for="mfa-regen-code" class="form-label small fw-semibold text-white">6-Digit Authenticator Code or Current Backup Code</label>
                                <input
                                    id="mfa-regen-code"
                                    type="text"
                                    maxlength="32"
                                    class="form-control"
                                    style="background: #111111; border-color: #333333; color: #FFFFFF;"
                                    placeholder="123456"
                                    required
                                >
                            </div>

                            <div class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" id="mfa-regen-confirm-checkbox">
                                <label class="form-check-label small" for="mfa-regen-confirm-checkbox" style="color: #BDBDBD;">
                                    I understand all existing unused backup recovery codes will stop working immediately.
                                </label>
                            </div>

                            <div class="d-flex justify-content-end gap-2">
                                <button type="submit" class="btn btn-warning" id="mfa-regen-submit-btn">
                                    Regenerate Backup Codes
                                </button>
                            </div>
                        </form>
                    </div>

                    <div class="d-none" data-regen-result-panel>
                        <div class="alert alert-warning small py-2 mb-3">
                            Previous backup codes are now invalid. Save these single-use recovery codes before clicking Continue.
                        </div>

                        <div class="mfa-backup-grid mb-3" id="mfa-regen-codes-list"></div>

                        <div class="d-flex flex-wrap gap-2 mb-3">
                            <button type="button" class="btn btn-outline-light" id="mfa-regen-copy-btn">
                                Copy Backup Codes
                            </button>
                            <button type="button" class="btn btn-outline-light" id="mfa-regen-print-btn">
                                Print Backup Codes
                            </button>
                        </div>

                        <div id="mfa-regen-ack-status" class="small d-none mb-3"></div>

                        <div class="d-flex justify-content-end pt-2 border-top" style="border-color: #2A2A2A !important;">
                            <button type="button" class="btn btn-primary" id="mfa-regen-done-btn" disabled aria-disabled="true">
                                Continue
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endif

<div id="mfa-print-sheet" aria-hidden="true"></div>

@once
    <script src="{{ asset('js/mfa-setup-modal.js') }}" defer></script>
@endonce

