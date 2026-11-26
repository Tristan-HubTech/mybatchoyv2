@extends('layouts.app')

@section('title', 'Application Health')

@section('content')
<x-page-header
    section="System Operations"
    breadcrumb="Health"
    title="Application Health & Diagnostics"
    subtitle="Inspect application runtime, database connectivity, outbound SMTP transport, PHP extensions, storage permissions, and scrubbed application logs.">
    <x-slot:actions>
        <a href="{{ route('sysadmin.dashboard') }}" class="btn btn-outline-light">&larr; Technical Dashboard</a>
        <a href="{{ route('sysadmin.backup') }}" class="btn btn-outline-warning">Technical Backups</a>
    </x-slot:actions>
</x-page-header>

<x-alert-banner />

<div class="row row-cols-1 row-cols-sm-2 row-cols-xl-4 g-3 mb-4">
    <div class="col">
        <x-kpi-card
            label="Database Probe"
            :value="$dbConnected ? 'Online' : 'Offline'"
            :meta="$dbLatencyMs . ' ms query latency'"
            :metaTone="$dbConnected ? 'up' : 'danger'"
            :tone="$dbConnected ? 'green' : 'red'" />
    </div>
    <div class="col">
        <x-kpi-card
            label="Log Stream"
            :value="$logChannel === 'stderr' ? 'Active (stderr)' : ($storageWritable ? 'Writable' : 'Blocked')"
            :meta="$logChannel === 'stderr' ? 'Vercel / stream logs' : 'storage/logs'"
            :metaTone="$storageWritable ? 'up' : 'danger'"
            :tone="$storageWritable ? 'green' : 'red'" />
    </div>
    <div class="col">
        <x-kpi-card
            label="Cache Backend"
            :value="in_array($cacheDriver, ['database', 'redis'], true) ? 'Active (' . $cacheDriver . ')' : ($cacheWritable ? 'Writable' : 'Blocked')"
            :meta="in_array($cacheDriver, ['database', 'redis'], true) ? 'Persistent cache store' : 'storage/framework/cache'"
            :metaTone="$cacheWritable ? 'up' : 'danger'"
            :tone="$cacheWritable ? 'blue' : 'red'" />
    </div>
    <div class="col">
        <x-kpi-card
            label="Log Retention Policy"
            :value="$techSettings->log_retention_days . ' days'"
            meta="Backup retention: {{ $techSettings->backup_retention_days }}d"
            metaTone="neutral"
            tone="amber" />
    </div>
</div>

<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <div class="eb-panel-card h-100" id="sysadmin-runtime-card">
            <div class="eb-panel-header">
                <h2 class="h6 fw-bold mb-0 text-white">Application Runtime &amp; Infrastructure</h2>
                <x-status-badge :variant="$dbConnected ? 'success' : 'danger'" :label="$dbConnected ? 'Connected' : 'Unavailable'" />
            </div>
            <div class="eb-panel-body">
                <dl class="row mb-0 small">
                    <dt class="col-5 mb-2" style="color: #BDBDBD;">Application version</dt>
                    <dd class="col-7 mb-2 text-white fw-semibold">Laravel {{ $systemInfo['laravel_version'] }}</dd>
                    <dt class="col-5 mb-2" style="color: #BDBDBD;">PHP runtime</dt>
                    <dd class="col-7 mb-2 text-white font-monospace">PHP {{ $systemInfo['php_version'] }}</dd>
                    <dt class="col-5 mb-2" style="color: #BDBDBD;">Environment</dt>
                    <dd class="col-7 mb-2 text-white">
                        {{ $systemInfo['environment'] }}
                        <span class="ms-2">
                            <x-status-badge :variant="$systemInfo['app_debug'] ? 'warning' : 'success'" :label="$systemInfo['app_debug'] ? 'APP_DEBUG=true' : 'APP_DEBUG=false'" />
                        </span>
                    </dd>
                    <dt class="col-5 mb-2" style="color: #BDBDBD;">Database engine</dt>
                    <dd class="col-7 mb-2 text-white">{{ $systemInfo['database_driver'] }} &middot; {{ $dbConnected ? 'Connected' : 'Unavailable' }}</dd>
                    <dt class="col-5 mb-0" style="color: #BDBDBD;">Session storage</dt>
                    <dd class="col-7 mb-0 text-white font-monospace">{{ $systemInfo['session_driver'] }}</dd>
                </dl>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="eb-panel-card h-100" id="sysadmin-mail-transport-card">
            <div class="eb-panel-header">
                <h2 class="h6 fw-bold mb-0 text-white">Outbound Mail / SMTP Transport</h2>
                <x-status-badge :variant="$mailOtpAvailable ? 'success' : 'warning'" :label="$mailOtpAvailable ? 'SMTP Ready' : 'SMTP Off'" />
            </div>
            <div class="eb-panel-body">
                <dl class="row mb-3 small">
                    <dt class="col-5 mb-2" style="color: #BDBDBD;">Active mail driver</dt>
                    <dd class="col-7 mb-2 text-white font-monospace">{{ $systemInfo['mail_mailer'] }}</dd>
                    <dt class="col-5 mb-0" style="color: #BDBDBD;">Email OTP &amp; Reset</dt>
                    <dd class="col-7 mb-0 text-white">{{ $mailOtpAvailable ? 'Enabled for live delivery' : 'Disabled (non-delivery driver)' }}</dd>
                </dl>
                @if (!$mailOtpAvailable)
                    <div class="alert alert-warning py-2 px-3 small mb-0">
                        <strong>Technical Setup:</strong> {{ $mailOtpReason }}
                        Configure <code>MAIL_MAILER=smtp</code>, <code>MAIL_HOST</code>, <code>MAIL_PORT</code>, <code>MAIL_USERNAME</code>, <code>MAIL_PASSWORD</code>, and <code>MAIL_FROM_ADDRESS</code> in <code>.env</code>.
                    </div>
                @else
                    <div class="small" style="color: #BDBDBD;">
                        Outbound SMTP transport is configured and ready for password reset codes and Owner Email OTP challenges.
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="eb-panel-card h-100">
            <div class="eb-panel-header">
                <h2 class="h6 fw-bold mb-0 text-white">Required PHP Extensions</h2>
            </div>
            <div class="eb-panel-body">
                <div class="d-flex flex-column gap-2">
                    @foreach ($extStatus as $ext => $loaded)
                        <div class="d-flex justify-content-between align-items-center py-2 border-bottom" style="border-color: #242424 !important;">
                            <span class="font-monospace small text-white">{{ $ext }}</span>
                            <x-status-badge :variant="$loaded ? 'success' : 'danger'" :label="$loaded ? 'Loaded' : 'Missing'" />
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="eb-panel-card h-100">
            <div class="eb-panel-header">
                <h2 class="h6 fw-bold mb-0 text-white">Recent Application Log Tail (Secret-Scrubbed)</h2>
            </div>
            <div class="eb-panel-body">
                @if (empty($logTail))
                    <x-empty-state title="No log entries available" description="No recent laravel.log entries found in storage/logs." />
                @else
                    <pre class="p-3 rounded-3 mb-0 small font-monospace" style="background: #0A0A0A; border: 1px solid #2A2A2A; color: #E0E0E0; max-height: 420px; overflow: auto;">@foreach($logTail as $line){{ $line }}
@endforeach</pre>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection

