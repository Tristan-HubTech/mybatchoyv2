<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Throwable;

class DependencyAuditService
{
    private const CACHE_KEY = 'security:dependency_audit:latest';

    private const OSV_BATCH_ENDPOINT = 'https://api.osv.dev/v1/querybatch';

    /**
     * Packages explicitly prohibited in frontend root manifest.
     *
     * @var array<int, string>
     */
    private const BANNED_FRONTEND_PACKAGES = ['lodash', 'axios'];

    /**
     * Dev-only PHP packages that must never appear under production "require".
     *
     * @var array<int, string>
     */
    private const DEV_ONLY_PHP_PACKAGES = [
        'phpunit/phpunit',
        'spatie/laravel-ignition',
        'fakerphp/faker',
        'mockery/mockery',
        'nunomaduro/collision',
        'laravel/sail',
    ];

    /**
     * Return the most recently stored audit snapshot (or run an offline policy baseline if none cached).
     *
     * @return array<string, mixed>
     */
    public function latestReport(): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached) && isset($cached['scanned_at'])) {
            return $cached;
        }

        if (!app()->runningUnitTests()) {
            $filePath = $this->reportPath();
            if (is_file($filePath) && is_readable($filePath)) {
                $decoded = json_decode((string) file_get_contents($filePath), true);
                if (is_array($decoded) && isset($decoded['scanned_at'])) {
                    return $decoded;
                }
            }
        }

        return $this->runAudit(false);
    }

    /**
     * Run dependency policy & lockfile inspection plus optional live OSV.dev advisory lookup.
     *
     * @return array<string, mixed>
     */
    public function runAudit(bool $queryOnlineAdvisories = true, ?Request $request = null, ?int $actorId = null): array
    {
        $ecosystems = [
            'composer' => $this->inspectComposer(),
            'npm_web' => $this->inspectNpm(base_path('package.json'), base_path('package-lock.json'), 'Web (npm)'),
            'npm_mobile' => $this->inspectNpm(base_path('mobile/package.json'), base_path('mobile/package-lock.json'), 'Mobile (Expo / npm)'),
        ];

        $policyFindings = [];
        foreach ($ecosystems as $eco) {
            foreach ($eco['policy_findings'] as $finding) {
                $policyFindings[] = $finding;
            }
        }

        // Check production debug baseline in .env.example
        $envExamplePath = base_path('.env.example');
        if (is_file($envExamplePath)) {
            $envContent = (string) file_get_contents($envExamplePath);
            if (!str_contains($envContent, 'APP_DEBUG=false')) {
                $policyFindings[] = [
                    'severity' => 'high',
                    'ecosystem' => 'Configuration',
                    'package' => '.env.example',
                    'message' => 'Production template (.env.example) should explicitly default APP_DEBUG=false.',
                ];
            }
        }

        $advisories = [];
        $advisoryStatus = 'offline';
        $advisoryNote = 'Offline manifest and lockfile policy checks completed.';

        if ($queryOnlineAdvisories) {
            $osvResult = $this->queryOsvAdvisories($ecosystems);
            $advisories = $osvResult['advisories'];
            $advisoryStatus = $osvResult['status'];
            $advisoryNote = $osvResult['note'];
        }

        $totalPackages = array_sum(array_map(static fn (array $eco): int => (int) $eco['locked_count'], $ecosystems));
        $status = (count($advisories) > 0 || count($policyFindings) > 0)
            ? 'attention_required'
            : ($advisoryStatus === 'online' ? 'clean' : 'policy_passed');

        $report = [
            'scanned_at' => now()->toIso8601String(),
            'status' => $status,
            'advisory_scan_status' => $advisoryStatus,
            'advisory_scan_note' => $advisoryNote,
            'total_locked_packages' => $totalPackages,
            'policy_findings_count' => count($policyFindings),
            'advisories_count' => count($advisories),
            'ecosystems' => array_map(static fn (array $eco): array => [
                'label' => $eco['label'],
                'manifest_present' => $eco['manifest_present'],
                'lockfile_present' => $eco['lockfile_present'],
                'direct_count' => $eco['direct_count'],
                'locked_count' => $eco['locked_count'],
                'policy_issues' => count($eco['policy_findings']),
            ], $ecosystems),
            'policy_findings' => $policyFindings,
            'advisories' => $advisories,
        ];

        $this->persistReport($report);

        if ($request !== null || $actorId !== null) {
            TechnicalAuditLogger::record(
                $request,
                $actorId,
                'security',
                'dependency_audit_completed',
                sprintf(
                    'Dependency & vulnerability audit completed (%s): %d locked packages checked, %d policy findings, %d CVE/GHSA advisories.',
                    $advisoryStatus,
                    $totalPackages,
                    count($policyFindings),
                    count($advisories)
                )
            );
        }

        return $report;
    }

    /**
     * @return array<string, mixed>
     */
    private function inspectComposer(): array
    {
        $manifestPath = base_path('composer.json');
        $lockPath = base_path('composer.lock');
        $manifestPresent = is_file($manifestPath);
        $lockPresent = is_file($lockPath);
        $findings = [];
        $directCount = 0;
        $lockedPackages = [];

        if ($manifestPresent) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true) ?: [];
            $require = is_array($manifest['require'] ?? null) ? $manifest['require'] : [];
            $directCount = count($require);

            foreach ($require as $pkg => $constraint) {
                $pkgLower = strtolower((string) $pkg);
                $constraintStr = trim((string) $constraint);

                if (in_array($pkgLower, self::DEV_ONLY_PHP_PACKAGES, true)) {
                    $findings[] = [
                        'severity' => 'high',
                        'ecosystem' => 'PHP (Composer)',
                        'package' => $pkg,
                        'message' => "Development package [{$pkg}] must stay in require-dev, not production require.",
                    ];
                }

                if ($pkgLower !== 'php' && (str_contains($constraintStr, '*') || str_contains(strtolower($constraintStr), 'dev-'))) {
                    $findings[] = [
                        'severity' => 'medium',
                        'ecosystem' => 'PHP (Composer)',
                        'package' => $pkg,
                        'message' => "Unpinned or unstable version constraint [{$constraintStr}] on [{$pkg}].",
                    ];
                }
            }
        }

        if (!$lockPresent) {
            $findings[] = [
                'severity' => 'medium',
                'ecosystem' => 'PHP (Composer)',
                'package' => 'composer.lock',
                'message' => 'composer.lock is missing; dependency versions are not deterministically pinned.',
            ];
        } else {
            $lock = json_decode((string) file_get_contents($lockPath), true) ?: [];
            foreach (is_array($lock['packages'] ?? null) ? $lock['packages'] : [] as $pkg) {
                $name = (string) ($pkg['name'] ?? '');
                $version = ltrim((string) ($pkg['version'] ?? ''), 'v');
                $distUrl = (string) ($pkg['dist']['url'] ?? '');

                if ($name !== '' && $version !== '') {
                    $lockedPackages[] = [
                        'ecosystem' => 'Packagist',
                        'name' => $name,
                        'version' => $version,
                    ];
                }

                if ($distUrl !== '' && str_starts_with(strtolower($distUrl), 'http://')) {
                    $findings[] = [
                        'severity' => 'high',
                        'ecosystem' => 'PHP (Composer)',
                        'package' => $name,
                        'message' => "Insecure HTTP dist URL detected in composer.lock for [{$name}].",
                    ];
                }
            }
        }

        return [
            'label' => 'PHP (Composer)',
            'manifest_present' => $manifestPresent,
            'lockfile_present' => $lockPresent,
            'direct_count' => $directCount,
            'locked_count' => count($lockedPackages),
            'packages' => $lockedPackages,
            'policy_findings' => $findings,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function inspectNpm(string $manifestPath, string $lockPath, string $label): array
    {
        $manifestPresent = is_file($manifestPath);
        $lockPresent = is_file($lockPath);
        $findings = [];
        $directCount = 0;
        $lockedPackages = [];
        $isRootWeb = $label === 'Web (npm)';

        if ($manifestPresent) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true) ?: [];
            $deps = is_array($manifest['dependencies'] ?? null) ? $manifest['dependencies'] : [];
            $devDeps = is_array($manifest['devDependencies'] ?? null) ? $manifest['devDependencies'] : [];
            $directCount = count($deps) + count($devDeps);

            if ($isRootWeb) {
                foreach (self::BANNED_FRONTEND_PACKAGES as $banned) {
                    if (array_key_exists($banned, $deps) || array_key_exists($banned, $devDeps)) {
                        $findings[] = [
                            'severity' => 'medium',
                            'ecosystem' => $label,
                            'package' => $banned,
                            'message' => "Unused risky frontend package [{$banned}] should remain removed from package.json.",
                        ];
                    }
                }
            }

            foreach ($deps as $pkg => $constraint) {
                $constraintStr = trim((string) $constraint);
                if ($constraintStr === '*' || strtolower($constraintStr) === 'latest') {
                    $findings[] = [
                        'severity' => 'medium',
                        'ecosystem' => $label,
                        'package' => (string) $pkg,
                        'message' => "Unpinned dependency constraint [{$constraintStr}] on [{$pkg}].",
                    ];
                }
            }
        }

        if ($manifestPresent && !$lockPresent) {
            $findings[] = [
                'severity' => 'low',
                'ecosystem' => $label,
                'package' => basename($lockPath),
                'message' => basename($lockPath) . ' is missing; install dependencies to lock exact versions.',
            ];
        } elseif ($lockPresent) {
            $lock = json_decode((string) file_get_contents($lockPath), true) ?: [];
            $packagesMap = is_array($lock['packages'] ?? null) ? $lock['packages'] : [];

            foreach ($packagesMap as $pkgPath => $meta) {
                if ($pkgPath === '' || !is_array($meta) || empty($meta['version'])) {
                    continue;
                }
                // Extract package name from node_modules/ path
                $segments = explode('node_modules/', (string) $pkgPath);
                $pkgName = end($segments);
                if (!is_string($pkgName) || $pkgName === '') {
                    continue;
                }

                $lockedPackages[] = [
                    'ecosystem' => 'npm',
                    'name' => $pkgName,
                    'version' => (string) $meta['version'],
                ];

                $resolved = (string) ($meta['resolved'] ?? '');
                if ($resolved !== '' && str_starts_with(strtolower($resolved), 'http://')) {
                    $findings[] = [
                        'severity' => 'high',
                        'ecosystem' => $label,
                        'package' => $pkgName,
                        'message' => "Insecure HTTP registry URL detected for [{$pkgName}].",
                    ];
                }
            }
        }

        return [
            'label' => $label,
            'manifest_present' => $manifestPresent,
            'lockfile_present' => $lockPresent,
            'direct_count' => $directCount,
            'locked_count' => count($lockedPackages),
            'packages' => $lockedPackages,
            'policy_findings' => $findings,
        ];
    }

    /**
     * Query Google's OSV.dev public batch API for known CVE/GHSA advisories on locked packages.
     *
     * @param  array<string, array<string, mixed>>  $ecosystems
     * @return array{status: string, note: string, advisories: array<int, array<string, string>>}
     */
    private function queryOsvAdvisories(array $ecosystems): array
    {
        $uniquePackages = [];
        foreach ($ecosystems as $eco) {
            foreach ($eco['packages'] as $pkg) {
                $key = $pkg['ecosystem'] . '|' . $pkg['name'] . '|' . $pkg['version'];
                $uniquePackages[$key] = $pkg;
            }
        }

        if ($uniquePackages === []) {
            return [
                'status' => 'online',
                'note' => 'No locked packages found to query.',
                'advisories' => [],
            ];
        }

        $packageList = array_values($uniquePackages);
        $advisories = [];

        try {
            // Query in chunks of 250 packages per batch request
            foreach (array_chunk($packageList, 250) as $chunk) {
                $queries = array_map(static fn (array $pkg): array => [
                    'package' => [
                        'name' => $pkg['name'],
                        'ecosystem' => $pkg['ecosystem'],
                    ],
                    'version' => $pkg['version'],
                ], $chunk);

                $response = Http::timeout(8)
                    ->acceptJson()
                    ->post(self::OSV_BATCH_ENDPOINT, ['queries' => $queries]);

                if (!$response->ok()) {
                    return [
                        'status' => 'unavailable',
                        'note' => 'Live OSV advisory service returned HTTP ' . $response->status() . '; local policy checks completed.',
                        'advisories' => [],
                    ];
                }

                $results = $response->json('results');
                if (!is_array($results)) {
                    continue;
                }

                foreach ($results as $idx => $entry) {
                    $vulns = is_array($entry['vulns'] ?? null) ? $entry['vulns'] : [];
                    if ($vulns === [] || !isset($chunk[$idx])) {
                        continue;
                    }

                    $pkg = $chunk[$idx];
                    foreach ($vulns as $vuln) {
                        $id = (string) ($vuln['id'] ?? 'UNKNOWN');
                        $advisories[] = [
                            'id' => $id,
                            'ecosystem' => $pkg['ecosystem'],
                            'package' => $pkg['name'],
                            'version' => $pkg['version'],
                            'modified' => (string) ($vuln['modified'] ?? ''),
                            'url' => 'https://osv.dev/vulnerability/' . rawurlencode($id),
                        ];
                    }
                }
            }

            return [
                'status' => 'online',
                'note' => 'Verified ' . count($packageList) . ' locked packages against OSV.dev advisory database.',
                'advisories' => $advisories,
            ];
        } catch (Throwable) {
            return [
                'status' => 'unavailable',
                'note' => 'Live OSV advisory lookup could not connect; offline manifest & lockfile policy checks completed.',
                'advisories' => [],
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function persistReport(array $report): void
    {
        try {
            Cache::put(self::CACHE_KEY, $report, now()->addDays(7));
        } catch (Throwable) {
        }

        if (app()->runningUnitTests()) {
            return;
        }

        try {
            $path = $this->reportPath();
            $dir = dirname($path);
            if (!is_dir($dir)) {
                File::makeDirectory($dir, 0755, true, true);
            }
            if (is_writable($dir)) {
                File::put($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }
        } catch (Throwable) {
        }
    }

    private function reportPath(): string
    {
        return storage_path('app/security/dependency-audit-latest.json');
    }
}
