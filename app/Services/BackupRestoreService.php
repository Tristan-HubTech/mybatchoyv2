<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserActiveSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;

class BackupRestoreService
{
    public const SCOPE_BUSINESS = 'business';

    public const SCOPE_TECHNICAL = 'technical';

    public const SCOPE_HEADER_PREFIX = '-- Backup-Scope: ';

    public const CHECKSUM_PREFIX = '-- Checksum-SHA256: ';

    public const SIGNATURE_PREFIX = '-- Signature-HMAC-SHA256: ';

    /**
     * Ephemeral credential, session, cache, and token tables that must never be populated from restore SQL.
     *
     * @var array<int, string>
     */
    public const EPHEMERAL_SECRET_TABLES = [
        'personal_access_tokens',
        'password_resets',
        'password_reset_tokens',
        'owner_mfa_challenges',
        'user_active_sessions',
        'sessions',
        'cache',
        'cache_locks',
    ];

    /**
     * Framework/runtime tables whose DDL must remain untouched during an in-app restore.
     *
     * @var array<int, string>
     */
    private const SKIP_DDL_TABLES = [
        'migrations',
        'sessions',
        'cache',
        'cache_locks',
        'personal_access_tokens',
        'user_active_sessions',
        'password_resets',
        'password_reset_tokens',
        'owner_mfa_challenges',
    ];

    /**
     * Sign an exported SQL backup payload with SHA-256 checksum and HMAC-SHA256 signature.
     *
     * @return array{sql: string, checksum: string, signature: string}
     */
    public function signBackupSql(string $sqlPayload, string $scope): array
    {
        $normalized = $this->normalizeNewlines($sqlPayload);
        if (!str_ends_with($normalized, "\n")) {
            $normalized .= "\n";
        }

        $checksum = hash('sha256', $normalized);
        $signature = $this->computeSignature($scope, $checksum, $normalized);

        $signedSql = $normalized
            . self::CHECKSUM_PREFIX . $checksum . "\n"
            . self::SIGNATURE_PREFIX . $signature . "\n";

        return [
            'sql' => $signedSql,
            'checksum' => $checksum,
            'signature' => $signature,
        ];
    }

    /**
     * Verify signature, checksum, scope header, and strict statement safety rules before restore.
     *
     * @return array{valid: bool, scope: string, checksum: string, statements: array<int, string>, tables: array<int, string>}
     */
    public function verifySignedBackup(string $rawSql, string $expectedScope = self::SCOPE_BUSINESS): array
    {
        if ($rawSql === '' || str_contains($rawSql, "\0")) {
            throw ValidationException::withMessages([
                'backup_file' => ['The uploaded backup file is empty or contains invalid binary bytes.'],
            ]);
        }

        $normalized = $this->normalizeNewlines($rawSql);
        $lines = explode("\n", rtrim($normalized, "\n"));

        if (count($lines) < 4) {
            throw ValidationException::withMessages([
                'backup_file' => ['The uploaded SQL file is missing MyBatchoy integrity headers and cannot be restored.'],
            ]);
        }

        $signatureLine = array_pop($lines);
        $checksumLine = array_pop($lines);

        if (
            !is_string($signatureLine)
            || !is_string($checksumLine)
            || !str_starts_with($signatureLine, self::SIGNATURE_PREFIX)
            || !str_starts_with($checksumLine, self::CHECKSUM_PREFIX)
        ) {
            throw ValidationException::withMessages([
                'backup_file' => ['Unsigned or non-MyBatchoy SQL files are rejected. Only signed MyBatchoy backups may be restored.'],
            ]);
        }

        $providedSignature = trim(substr($signatureLine, strlen(self::SIGNATURE_PREFIX)));
        $providedChecksum = trim(substr($checksumLine, strlen(self::CHECKSUM_PREFIX)));

        if (!preg_match('/^[a-f0-9]{64}$/', $providedSignature) || !preg_match('/^[a-f0-9]{64}$/', $providedChecksum)) {
            throw ValidationException::withMessages([
                'backup_file' => ['Backup integrity signature format is invalid.'],
            ]);
        }

        $payload = implode("\n", $lines) . "\n";

        if (!preg_match('/^-- Backup-Scope:\s*([a-z_]+)\s*$/m', $payload, $scopeMatch)) {
            throw ValidationException::withMessages([
                'backup_file' => ['Backup scope header is missing from the signed payload.'],
            ]);
        }

        $declaredScope = trim((string) $scopeMatch[1]);
        if ($declaredScope !== $expectedScope) {
            throw ValidationException::withMessages([
                'backup_file' => ["Backup scope mismatch: expected [{$expectedScope}] backup, received [{$declaredScope}]."],
            ]);
        }

        $computedChecksum = hash('sha256', $payload);
        $computedSignature = $this->computeSignature($declaredScope, $computedChecksum, $payload);

        if (
            !hash_equals($computedChecksum, $providedChecksum)
            || !hash_equals($computedSignature, $providedSignature)
        ) {
            throw ValidationException::withMessages([
                'backup_file' => ['Backup cryptographic integrity verification failed. The file has been modified or was signed with a different application key.'],
            ]);
        }

        $statements = $this->splitSqlStatements($payload);
        if ($statements === []) {
            throw ValidationException::withMessages([
                'backup_file' => ['No valid SQL statements were found inside the verified backup file.'],
            ]);
        }

        $validatedStatements = [];
        $tablesTouched = [];

        foreach ($statements as $statement) {
            $meta = $this->validateStatement($statement);
            if ($meta['skip']) {
                continue;
            }
            $validatedStatements[] = $statement;
            if ($meta['table'] !== null) {
                $tablesTouched[$meta['table']] = true;
            }
        }

        if ($validatedStatements === []) {
            throw ValidationException::withMessages([
                'backup_file' => ['Backup contained no restorable business data statements.'],
            ]);
        }

        return [
            'valid' => true,
            'scope' => $declaredScope,
            'checksum' => $computedChecksum,
            'statements' => $validatedStatements,
            'tables' => array_keys($tablesTouched),
        ];
    }

    /**
     * Execute a verified Owner business SQL backup restore with strict rate limiting and audit logging.
     *
     * @return array{checksum: string, statements_executed: int, tables_restored: array<int, string>}
     */
    public function restoreBusinessBackup(string $rawSql, User $actor, Request $request): array
    {
        if (!$actor->isOwner()) {
            abort(403, 'Only an authorized Owner account can restore business database backups.');
        }

        $rateKey = "backup-restore:user:{$actor->id}";
        $ipKey = 'backup-restore:ip:' . $request->ip();

        if (RateLimiter::tooManyAttempts($rateKey, 3) || RateLimiter::tooManyAttempts($ipKey, 6)) {
            $seconds = max(RateLimiter::availableIn($rateKey), RateLimiter::availableIn($ipKey));
            throw ValidationException::withMessages([
                'backup_file' => ["Too many restore attempts. Please wait {$seconds} seconds before trying again."],
            ]);
        }

        RateLimiter::hit($rateKey, 900);
        RateLimiter::hit($ipKey, 900);

        $verified = $this->verifySignedBackup($rawSql, self::SCOPE_BUSINESS);
        $driver = DB::connection()->getDriverName();
        $executed = 0;

        try {
            if ($driver === 'sqlite') {
                DB::unprepared('PRAGMA foreign_keys=OFF;');
            } else {
                DB::unprepared('SET FOREIGN_KEY_CHECKS=0;');
            }

            foreach ($verified['statements'] as $statement) {
                DB::unprepared($statement . ';');
                $executed++;
            }
        } finally {
            try {
                if ($driver === 'sqlite') {
                    DB::unprepared('PRAGMA foreign_keys=ON;');
                } else {
                    DB::unprepared('SET FOREIGN_KEY_CHECKS=1;');
                }
            } catch (\Throwable) {
            }
        }

        // Invalidate all other users' active sessions and API tokens post-restore.
        if (ActiveSessionManager::hasTable('user_active_sessions')) {
            UserActiveSession::where('user_id', '!=', $actor->id)->delete();
        }
        if (ActiveSessionManager::hasTable('personal_access_tokens')) {
            PersonalAccessToken::where('tokenable_id', '!=', $actor->id)->delete();
        }

        $shortChecksum = substr($verified['checksum'], 0, 16);
        $details = sprintf(
            'Verified signed business SQL backup restored (%d statements across %d tables, sha256:%s...).',
            $executed,
            count($verified['tables']),
            $shortChecksum
        );

        AuditLog::create([
            'user_id' => $actor->id,
            'action' => 'database_backup_restored',
            'model_type' => User::class,
            'model_id' => $actor->id,
            'details' => $details,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        TechnicalAuditLogger::record(
            $request,
            $actor->id,
            'backup',
            'database_backup_restored',
            $details,
            User::class,
            $actor->id
        );

        return [
            'checksum' => $verified['checksum'],
            'statements_executed' => $executed,
            'tables_restored' => $verified['tables'],
        ];
    }

    /**
     * Validate a single SQL statement against the strict backup restore allowlist.
     *
     * @return array{skip: bool, table: ?string}
     */
    private function validateStatement(string $statement): array
    {
        $trimmed = trim($statement);
        if ($trimmed === '') {
            return ['skip' => true, 'table' => null];
        }

        $withoutStrings = $this->stripQuotedLiterals($trimmed);
        $forbiddenPattern = '/\b(INTO\s+OUTFILE|INTO\s+DUMPFILE|LOAD\s+DATA|LOAD_FILE|GRANT|REVOKE|CREATE\s+USER|ALTER\s+USER|DROP\s+USER|ATTACH\s+DATABASE|DETACH\s+DATABASE|CREATE\s+TRIGGER|CREATE\s+PROCEDURE|CREATE\s+FUNCTION|CREATE\s+EVENT)\b/i';
        if (preg_match($forbiddenPattern, $withoutStrings)) {
            throw ValidationException::withMessages([
                'backup_file' => ['Backup contains a disallowed SQL directive and was rejected for security.'],
            ]);
        }

        if (preg_match('/^(?:PRAGMA\s+foreign_keys\s*=\s*(?:ON|OFF)|SET\s+FOREIGN_KEY_CHECKS\s*=\s*[01])$/i', $trimmed)) {
            return ['skip' => true, 'table' => null];
        }

        if (preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\s+[`"]?([A-Za-z0-9_]+)[`"]?$/i', $trimmed, $m)) {
            $table = strtolower($m[1]);
            return [
                'skip' => in_array($table, self::SKIP_DDL_TABLES, true),
                'table' => $table,
            ];
        }

        if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"]?([A-Za-z0-9_]+)[`"]?\s*\(/i', $trimmed, $m)) {
            $table = strtolower($m[1]);
            return [
                'skip' => in_array($table, self::SKIP_DDL_TABLES, true),
                'table' => $table,
            ];
        }

        if (preg_match('/^INSERT\s+INTO\s+[`"]?([A-Za-z0-9_]+)[`"]?\s*\(/i', $trimmed, $m)) {
            $table = strtolower($m[1]);
            if (in_array($table, self::EPHEMERAL_SECRET_TABLES, true)) {
                throw ValidationException::withMessages([
                    'backup_file' => ["Backup attempted to inject rows into restricted session/token table [{$table}]."],
                ]);
            }
            if (in_array($table, self::SKIP_DDL_TABLES, true)) {
                return ['skip' => true, 'table' => $table];
            }

            return ['skip' => false, 'table' => $table];
        }

        throw ValidationException::withMessages([
            'backup_file' => ['Backup contains an unrecognized SQL statement outside the verified restore allowlist.'],
        ]);
    }

    /**
     * Quote-aware SQL statement splitter that preserves escaped single quotes and ignores SQL comments.
     *
     * @return array<int, string>
     */
    private function splitSqlStatements(string $sql): array
    {
        $statements = [];
        $current = '';
        $length = strlen($sql);
        $inSingleQuote = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = 0; $i < $length; $i++) {
            $ch = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                }
                continue;
            }

            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                }
                continue;
            }

            if (!$inSingleQuote && !$inBacktick) {
                if ($ch === '-' && $next === '-') {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
                if ($ch === '/' && $next === '*') {
                    $inBlockComment = true;
                    $i++;
                    continue;
                }
            }

            if ($ch === "'" && !$inBacktick) {
                if ($inSingleQuote) {
                    // Handle SQL-standard doubled single quote '' and backslash-escaped \'
                    if ($next === "'") {
                        $current .= "''";
                        $i++;
                        continue;
                    }
                    $inSingleQuote = false;
                } else {
                    $inSingleQuote = true;
                }
                $current .= $ch;
                continue;
            }

            if ($inSingleQuote && $ch === '\\' && $next !== '') {
                $current .= $ch . $next;
                $i++;
                continue;
            }

            if ($ch === '`' && !$inSingleQuote) {
                $inBacktick = !$inBacktick;
                $current .= $ch;
                continue;
            }

            if ($ch === ';' && !$inSingleQuote && !$inBacktick) {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $current = '';
                continue;
            }

            $current .= $ch;
        }

        $tail = trim($current);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }

    private function stripQuotedLiterals(string $sql): string
    {
        return (string) preg_replace("/'(?:\\\\.|''|[^'\\\\])*'/", "''", $sql);
    }

    private function computeSignature(string $scope, string $checksum, string $normalizedPayload): string
    {
        $key = (string) config('app.key', '');
        if ($key === '') {
            throw new RuntimeException('Application encryption key (APP_KEY) is required to sign or verify backups.');
        }

        return hash_hmac('sha256', $scope . "\n" . $checksum . "\n" . $normalizedPayload, $key);
    }

    private function normalizeNewlines(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }
}
