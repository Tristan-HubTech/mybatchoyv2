<?php

namespace App\Console\Commands;

use App\Services\DependencyAuditService;
use Illuminate\Console\Command;

class AuditDependencies extends Command
{
    protected $signature = 'security:audit-dependencies
        {--offline : Run manifest and lockfile policy checks without querying OSV.dev}
        {--fail-on-vulnerabilities : Exit with code 1 when policy findings or CVE/GHSA advisories exist}';

    protected $description = 'Audit PHP (Composer) and JavaScript/Mobile (npm) manifests and lockfiles for policy issues and known vulnerabilities';

    public function handle(DependencyAuditService $auditService): int
    {
        $online = !$this->option('offline');
        $report = $auditService->runAudit($online);

        $this->info('MyBatchoy Dependency & Vulnerability Audit');
        $this->line('Scanned At: ' . $report['scanned_at']);
        $this->line('Advisory Scan: ' . $report['advisory_scan_status'] . ' (' . $report['advisory_scan_note'] . ')');

        $rows = [];
        foreach ($report['ecosystems'] as $eco) {
            $rows[] = [
                $eco['label'],
                $eco['manifest_present'] ? 'Yes' : 'No',
                $eco['lockfile_present'] ? 'Yes' : 'No',
                (string) $eco['direct_count'],
                (string) $eco['locked_count'],
                (string) $eco['policy_issues'],
            ];
        }

        $this->table(
            ['Ecosystem', 'Manifest', 'Lockfile', 'Direct', 'Locked', 'Policy Findings'],
            $rows
        );

        foreach ($report['policy_findings'] as $finding) {
            $this->warn(sprintf(
                '[%s][%s] %s: %s',
                strtoupper((string) $finding['severity']),
                (string) $finding['ecosystem'],
                (string) $finding['package'],
                (string) $finding['message']
            ));
        }

        foreach ($report['advisories'] as $advisory) {
            $this->error(sprintf(
                '[%s] %s@%s (%s) — %s',
                (string) $advisory['id'],
                (string) $advisory['package'],
                (string) $advisory['version'],
                (string) $advisory['ecosystem'],
                (string) $advisory['url']
            ));
        }

        $blockingPolicyFindings = array_values(array_filter(
            $report['policy_findings'],
            static fn (array $finding): bool => in_array(strtolower((string) ($finding['severity'] ?? '')), ['high', 'medium'], true)
        ));

        $totalIssues = (int) $report['policy_findings_count'] + (int) $report['advisories_count'];
        if ($totalIssues === 0) {
            $this->info('Result: No policy violations or known advisories detected.');
            return self::SUCCESS;
        }

        $this->warn("Result: {$report['policy_findings_count']} policy finding(s), {$report['advisories_count']} advisory finding(s).");

        if ($this->option('fail-on-vulnerabilities') && ((int) $report['advisories_count'] > 0 || count($blockingPolicyFindings) > 0)) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
