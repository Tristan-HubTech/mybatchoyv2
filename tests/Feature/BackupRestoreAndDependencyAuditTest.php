<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BusinessSetting;
use App\Models\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\TechnicalAuditLog;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserActiveSession;
use App\Services\BackupRestoreService;
use App\Services\MfaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class BackupRestoreAndDependencyAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $sysAdmin;

    private User $owner;

    private User $staff;

    private User $supplierUser;

    private InventoryItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        BusinessSetting::create([
            'business_name' => 'MyBatchoy Defense Store',
            'session_timeout_minutes' => 20,
            'default_minimum_stock_level' => 5,
            'default_reorder_level' => 10,
        ]);

        $sysRole = Role::create(['name' => 'system_admin', 'label' => 'System Admin']);
        $ownerRole = Role::create(['name' => 'owner', 'label' => 'Owner / Admin']);
        $staffRole = Role::create(['name' => 'staff', 'label' => 'Staff']);
        $supplierRole = Role::create(['name' => 'supplier', 'label' => 'Supplier']);

        $supplier = Supplier::create([
            'name' => 'Test Supplier',
            'is_active' => true,
        ]);

        $this->sysAdmin = User::factory()->create([
            'role_id' => $sysRole->id,
            'username' => 'sec_sysadmin',
            'email' => 'sec_sysadmin@example.test',
            'password' => 'StrongPass2026!',
            'is_active' => true,
        ]);

        $this->owner = User::factory()->create([
            'role_id' => $ownerRole->id,
            'username' => 'sec_owner',
            'email' => 'sec_owner@example.test',
            'password' => 'StrongPass2026!',
            'is_active' => true,
        ]);

        $this->staff = User::factory()->create([
            'role_id' => $staffRole->id,
            'username' => 'sec_staff',
            'email' => 'sec_staff@example.test',
            'password' => 'StrongPass2026!',
            'is_active' => true,
        ]);

        $this->supplierUser = User::factory()->create([
            'role_id' => $supplierRole->id,
            'supplier_id' => $supplier->id,
            'username' => 'sec_supplier',
            'email' => 'sec_supplier@example.test',
            'password' => 'StrongPass2026!',
            'is_active' => true,
        ]);

        $category = InventoryCategory::create(['name' => 'Meats']);
        $unit = Unit::create(['name' => 'Kilograms', 'short_name' => 'kg']);

        $this->item = InventoryItem::create([
            'name' => 'Original Pork Belly',
            'sku' => 'PORK-RESTORE-01',
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'current_quantity' => 25,
            'minimum_stock_level' => 5,
            'reorder_level' => 10,
            'is_active' => true,
        ]);
    }

    public function test_owner_backup_export_is_hmac_signed_and_restores_cleanly_while_clearing_other_sessions(): void
    {
        $download = $this->actingAs($this->owner)
            ->post(route('owner.backup.download'), ['current_password' => 'StrongPass2026!'])
            ->assertOk();

        $this->assertNotEmpty($download->headers->get('X-Backup-Checksum'));
        $this->assertNotEmpty($download->headers->get('X-Backup-Signature'));
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));

        $signedSql = $download->streamedContent();
        $this->assertStringContainsString('-- Backup-Scope: business', $signedSql);
        $this->assertStringContainsString('-- Checksum-SHA256: ', $signedSql);
        $this->assertStringContainsString('-- Signature-HMAC-SHA256: ', $signedSql);

        // Mutate business record and simulate another user holding an active session & API token
        $this->item->update(['name' => 'Corrupted After Backup', 'current_quantity' => 1]);
        $this->staff->createToken('StaffPhone');
        UserActiveSession::create([
            'user_id' => $this->staff->id,
            'channel' => 'api',
            'session_hash' => hash('sha256', 'staff-active'),
            'device_info' => 'Staff Phone',
            'logged_in_at' => now(),
            'last_activity_at' => now(),
            'expires_at' => now()->addHour(),
        ]);

        $file = UploadedFile::fake()->createWithContent('mybatchoy_business_backup.sql', $signedSql);

        $this->actingAs($this->owner)
            ->post(route('owner.backup.restore'), [
                'current_password' => 'StrongPass2026!',
                'confirm_restore' => '1',
                'backup_file' => $file,
            ])
            ->assertRedirect(route('owner.backup.index'));

        $restoredItem = InventoryItem::where('sku', 'PORK-RESTORE-01')->firstOrFail();
        $this->assertSame('Original Pork Belly', $restoredItem->name);
        $this->assertEquals(25.0, (float) $restoredItem->current_quantity);

        // Other active sessions and API tokens must be cleared after restore
        $this->assertDatabaseMissing('user_active_sessions', ['user_id' => $this->staff->id]);
        $this->assertSame(0, PersonalAccessToken::where('tokenable_id', $this->staff->id)->count());

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->owner->id,
            'action' => 'database_backup_restored',
        ]);
        $this->assertDatabaseHas('technical_audit_logs', [
            'user_id' => $this->owner->id,
            'category' => 'backup',
            'action' => 'database_backup_restored',
        ]);

        $this->actingAs($this->owner)
            ->get(route('owner.backup.index'))
            ->assertOk()
            ->assertSee('Backup restored');
    }

    public function test_restore_requires_mfa_when_owner_has_mfa_enabled(): void
    {
        $download = $this->actingAs($this->owner)
            ->post(route('owner.backup.download'), ['current_password' => 'StrongPass2026!'])
            ->assertOk();
        $signedSql = $download->streamedContent();

        // Enroll Owner MFA
        $mfa = app(MfaService::class);
        $started = $mfa->startEnrollment($this->owner, request());
        $secret = $started['setup_key'];
        $mfa->verifyEnrollmentCode($this->owner, request(), $started['enrollment_id'], $this->totpCode($secret));
        $mfa->confirmEnrollment($this->owner, request(), $started['enrollment_id'], true, 'copied');
        $this->travel(35)->seconds();

        // Missing or wrong MFA code rejected
        $fileBad = UploadedFile::fake()->createWithContent('backup.sql', $signedSql);
        $this->actingAs($this->owner->fresh())
            ->post(route('owner.backup.restore'), [
                'current_password' => 'StrongPass2026!',
                'mfa_code' => '000000',
                'confirm_restore' => '1',
                'backup_file' => $fileBad,
            ])
            ->assertSessionHasErrors('mfa_code');

        // Valid TOTP code permits verified restore
        $fileOk = UploadedFile::fake()->createWithContent('backup.sql', $signedSql);
        $this->actingAs($this->owner->fresh())
            ->post(route('owner.backup.restore'), [
                'current_password' => 'StrongPass2026!',
                'mfa_code' => $this->totpCode($secret),
                'confirm_restore' => '1',
                'backup_file' => $fileOk,
            ])
            ->assertRedirect(route('owner.backup.index'));
    }

    public function test_restore_rejects_unsigned_tampered_wrong_scope_non_sql_and_disallowed_directives(): void
    {
        $download = $this->actingAs($this->owner)
            ->post(route('owner.backup.download'), ['current_password' => 'StrongPass2026!'])
            ->assertOk();
        $signedSql = $download->streamedContent();

        // 1. Unsigned SQL rejected
        $unsigned = UploadedFile::fake()->createWithContent('unsigned.sql', "DELETE FROM users;\n");
        $this->actingAs($this->owner)
            ->post(route('owner.backup.restore'), [
                'current_password' => 'StrongPass2026!',
                'confirm_restore' => '1',
                'backup_file' => $unsigned,
            ])
            ->assertSessionHasErrors('backup_file');

        // 2. Tampered signed SQL rejected (1-byte modification)
        $tamperedSql = str_replace('Original Pork Belly', 'Hacked Pork Belly', $signedSql);
        $tampered = UploadedFile::fake()->createWithContent('tampered.sql', $tamperedSql);
        $this->actingAs($this->owner)
            ->post(route('owner.backup.restore'), [
                'current_password' => 'StrongPass2026!',
                'confirm_restore' => '1',
                'backup_file' => $tampered,
            ])
            ->assertSessionHasErrors('backup_file');

        // 3. System Admin technical backup rejected on Owner business restore (scope mismatch)
        $this->flushSession();
        $techDownload = $this->actingAs($this->sysAdmin)
            ->post(route('sysadmin.backup.download'), ['current_password' => 'StrongPass2026!'])
            ->assertOk();
        $techFile = UploadedFile::fake()->createWithContent('technical.sql', $techDownload->streamedContent());

        $this->flushSession();
        $this->actingAs($this->owner)
            ->post(route('owner.backup.restore'), [
                'current_password' => 'StrongPass2026!',
                'confirm_restore' => '1',
                'backup_file' => $techFile,
            ])
            ->assertSessionHasErrors('backup_file');

        // 4. Non-.sql file rejected
        $wrongExt = UploadedFile::fake()->createWithContent('evil.php', $signedSql);
        $this->actingAs($this->owner)
            ->post(route('owner.backup.restore'), [
                'current_password' => 'StrongPass2026!',
                'confirm_restore' => '1',
                'backup_file' => $wrongExt,
            ])
            ->assertSessionHasErrors('backup_file');

        // 5. Statement allowlist blocks disallowed SQL directives & ephemeral table inserts even if signed
        $service = app(BackupRestoreService::class);
        $maliciousSigned = $service->signBackupSql(
            "-- Backup-Scope: business\nINSERT INTO `personal_access_tokens` (`id`) VALUES (1);\n",
            BackupRestoreService::SCOPE_BUSINESS
        );
        $this->expectException(ValidationException::class);
        $service->verifySignedBackup($maliciousSigned['sql'], BackupRestoreService::SCOPE_BUSINESS);
    }

    public function test_restore_privileges_are_restricted_to_owner_only(): void
    {
        $dummyFile = UploadedFile::fake()->createWithContent('test.sql', "-- empty\n");

        foreach ([$this->sysAdmin, $this->staff, $this->supplierUser] as $nonOwner) {
            $this->flushSession();
            $this->actingAs($nonOwner)
                ->post(route('owner.backup.restore'), [
                    'current_password' => 'StrongPass2026!',
                    'confirm_restore' => '1',
                    'backup_file' => $dummyFile,
                ])
                ->assertForbidden();
        }

        $this->flushSession();
        $this->actingAs($this->sysAdmin)
            ->get(route('sysadmin.backup'))
            ->assertOk()
            ->assertSee('Restore Privilege Isolation')
            ->assertSee('System Diagnostics')
            ->assertSee('Database Tables Inventory')
            ->assertDontSee('id="verified-restore-form"', false);
    }

    public function test_technical_diagnostics_and_env_details_are_hidden_from_owner_and_present_on_sysadmin_pages(): void
    {
        config(['mail.default' => 'log']);

        // Owner Settings hides Application Health & .env variable names
        $ownerSettings = $this->actingAs($this->owner)
            ->get(route('owner.settings.index'))
            ->assertOk();
        $ownerSettings->assertSee('Business Backup &amp; Recovery', false);
        $ownerSettings->assertDontSee('Application health');
        $ownerSettings->assertDontSee('MAIL_MAILER=');
        $ownerSettings->assertDontSee('MAIL_PASSWORD');
        $ownerSettings->assertDontSee('MOBILE_APK_URL');
        $ownerSettings->assertDontSee('public/downloads/mybatchoy.apk');

        // Owner Backup hides System Diagnostics, PHP/Laravel versions, and raw table list
        $ownerBackup = $this->actingAs($this->owner)
            ->get(route('owner.backup.index'))
            ->assertOk();
        $ownerBackup->assertSee('Business Backup &amp; Recovery', false);
        $ownerBackup->assertDontSee('&amp;amp;', false);
        $ownerBackup->assertDontSee('System Diagnostics');
        $ownerBackup->assertDontSee('Database Tables Inventory');
        $ownerBackup->assertDontSee('Runtime Environment');

        // System Admin Health displays Application Runtime & Outbound Mail / SMTP Transport
        $this->flushSession();
        $sysHealth = $this->actingAs($this->sysAdmin)
            ->get(route('sysadmin.health'))
            ->assertOk();
        $sysHealth->assertSee('Application Health &amp; Diagnostics', false);
        $sysHealth->assertDontSee('&amp;amp;', false);
        $sysHealth->assertSee('Application Runtime &amp; Infrastructure', false);
        $sysHealth->assertSee('Outbound Mail / SMTP Transport');
        $sysHealth->assertSee('MAIL_MAILER=smtp');
        $sysHealth->assertSee('Session storage');
    }

    public function test_dependency_audit_runs_on_sysadmin_security_and_blocks_other_roles(): void
    {
        Http::fake([
            'https://api.osv.dev/v1/querybatch' => Http::response([
                'results' => [
                    [
                        'vulns' => [
                            [
                                'id' => 'GHSA-test-0001',
                                'modified' => '2026-11-01T00:00:00Z',
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        foreach ([$this->owner, $this->staff, $this->supplierUser] as $nonAdmin) {
            $this->flushSession();
            $this->actingAs($nonAdmin)
                ->post(route('sysadmin.security.dependency-audit'))
                ->assertForbidden();
        }

        $this->flushSession();
        $this->actingAs($this->sysAdmin)
            ->post(route('sysadmin.security.dependency-audit'))
            ->assertRedirect(route('sysadmin.security'));

        $this->assertDatabaseHas('technical_audit_logs', [
            'user_id' => $this->sysAdmin->id,
            'category' => 'security',
            'action' => 'dependency_audit_completed',
        ]);

        $this->actingAs($this->sysAdmin)
            ->get(route('sysadmin.security'))
            ->assertOk()
            ->assertSee('Dependency &amp; Vulnerability Management', false)
            ->assertSee('GHSA-test-0001');

        $this->artisan('security:audit-dependencies', ['--offline' => true])
            ->assertExitCode(0);
    }

    private function totpCode(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $cleaned = strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret) ?? '');
        $buffer = 0;
        $bitsLeft = 0;
        $binaryKey = '';

        for ($i = 0, $len = strlen($cleaned); $i < $len; $i++) {
            $val = strpos($alphabet, $cleaned[$i]);
            if ($val === false) {
                continue;
            }
            $buffer = ($buffer << 5) | $val;
            $bitsLeft += 5;
            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $binaryKey .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        $counter = (int) floor(now()->timestamp / 30);
        $hash = hash_hmac('sha1', pack('N*', 0, $counter), $binaryKey, true);
        $offset = ord($hash[19]) & 0x0F;
        $truncated = (
            ((ord($hash[$offset]) & 0x7F) << 24) |
            ((ord($hash[$offset + 1]) & 0xFF) << 16) |
            ((ord($hash[$offset + 2]) & 0xFF) << 8) |
            (ord($hash[$offset + 3]) & 0xFF)
        );

        return str_pad((string) ($truncated % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
