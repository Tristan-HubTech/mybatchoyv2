<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BusinessSetting;
use App\Models\OwnerMfaChallenge;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\TechnicalAuditLog;
use App\Models\User;
use App\Models\UserActiveSession;
use App\Services\MfaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class MfaEnrollmentAndAuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Role $sysAdminRole;

    private Role $ownerRole;

    private Role $staffRole;

    private Role $supplierRole;

    private Supplier $activeSupplier;

    private User $sysAdmin;

    private User $owner;

    private User $staff;

    private User $supplierUser;

    protected function setUp(): void
    {
        parent::setUp();

        BusinessSetting::create([
            'business_name' => 'MyBatchoy Test Store',
            'session_timeout_minutes' => 20,
            'default_minimum_stock_level' => 10,
            'default_reorder_level' => 20,
        ]);

        $this->sysAdminRole = Role::create(['name' => 'system_admin', 'label' => 'System Admin']);
        $this->ownerRole = Role::create(['name' => 'owner', 'label' => 'Owner / Admin']);
        $this->staffRole = Role::create(['name' => 'staff', 'label' => 'Staff']);
        $this->supplierRole = Role::create(['name' => 'supplier', 'label' => 'Supplier']);

        $this->activeSupplier = Supplier::create([
            'name' => 'Batchoy Noodle Co.',
            'contact_person' => 'Juan',
            'phone' => '09171234567',
            'email' => 'vendor@example.com',
            'is_active' => true,
        ]);

        $this->sysAdmin = User::factory()->create([
            'role_id' => $this->sysAdminRole->id,
            'name' => 'System Admin User',
            'username' => 'sysadmin_mfa',
            'email' => 'sysadmin_mfa@example.com',
            'password' => 'StrongPass2026!',
            'is_active' => true,
        ]);

        $this->owner = User::factory()->create([
            'role_id' => $this->ownerRole->id,
            'name' => 'Owner User',
            'username' => 'owner_mfa',
            'email' => 'owner_mfa@example.com',
            'password' => 'StrongPass2026!',
            'is_active' => true,
        ]);

        $this->staff = User::factory()->create([
            'role_id' => $this->staffRole->id,
            'name' => 'Staff User',
            'username' => 'staff_mfa',
            'email' => 'staff_mfa@example.com',
            'password' => 'StrongPass2026!',
            'is_active' => true,
        ]);

        $this->supplierUser = User::factory()->create([
            'role_id' => $this->supplierRole->id,
            'supplier_id' => $this->activeSupplier->id,
            'name' => 'Supplier User',
            'username' => 'supplier_mfa',
            'email' => 'supplier_mfa@example.com',
            'password' => 'StrongPass2026!',
            'is_active' => true,
        ]);
    }

    public function test_settings_page_does_not_leak_pending_secret_and_modal_replaces_inline_panel(): void
    {
        $response = $this->actingAs($this->owner)->get(route('owner.settings.index'));

        $response->assertOk();
        $response->assertSee('id="owner-open-mfa-setup-btn"', false);
        $response->assertSee('id="mfaSetupModal"', false);
        $response->assertDontSee('id="owner-mfa-setup-panel"', false);
        $response->assertDontSee('otpauth://totp/');
        $this->assertFalse(session()->has('_eb_pending_mfa_secret'));
    }

    public function test_mfa_start_requires_authentication_blocks_foreign_target_and_omits_secrets_from_logs(): void
    {
        // Unauthenticated requests are blocked
        $this->post(route('profile.mfa.start'))->assertRedirect(route('login'));
        $this->postJson('/api/v1/profile/mfa/start')->assertUnauthorized();

        // Cross-user target manipulation attempt is rejected
        $this->actingAs($this->staff)
            ->postJson(route('profile.mfa.start'), ['user_id' => $this->owner->id])
            ->assertForbidden();

        // Legitimate enrollment start returns provisioning data with no-store headers
        $response = $this->actingAs($this->staff)
            ->postJson(route('profile.mfa.start'))
            ->assertOk();

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);

        $setupKey = (string) $response->json('setup_key');
        $otpauthUri = (string) $response->json('otpauth_uri');
        $enrollmentId = (string) $response->json('enrollment_id');

        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $setupKey);
        $this->assertStringStartsWith('otpauth://totp/MyBatchoy%3Astaff_mfa', $otpauthUri);
        $this->assertStringContainsString('secret=' . $setupKey, $otpauthUri);
        $this->assertNotEmpty($enrollmentId);

        // Secrets must never appear in audit logs
        $auditText = AuditLog::pluck('details')->implode(' ')
            . ' '
            . TechnicalAuditLog::pluck('details')->implode(' ');
        $this->assertStringNotContainsString($setupKey, $auditText);
        $this->assertStringNotContainsString('otpauth://', $auditText);
    }

    public function test_verify_rejects_invalid_and_expired_totp_codes_and_rate_limits_brute_force(): void
    {
        $this->actingAs($this->owner);
        $start = $this->postJson(route('profile.mfa.start'))->assertOk();
        $enrollmentId = (string) $start->json('enrollment_id');
        $secret = (string) $start->json('setup_key');

        // Expired code from 5 minutes ago fails
        $expiredCode = $this->totpCode($secret, now()->subMinutes(5)->timestamp);
        $this->postJson(route('profile.mfa.verify'), [
            'enrollment_id' => $enrollmentId,
            'code' => $expiredCode,
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        // Repeated wrong codes trigger rate limiting after 5 attempts
        for ($i = 0; $i < 4; $i++) {
            $this->postJson(route('profile.mfa.verify'), [
                'enrollment_id' => $enrollmentId,
                'code' => '000000',
            ])->assertStatus(422);
        }

        $throttled = $this->postJson(route('profile.mfa.verify'), [
            'enrollment_id' => $enrollmentId,
            'code' => $this->totpCode($secret),
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertStringContainsString('Too many verification attempts', (string) $throttled->json('errors.code.0'));
        $this->assertFalse((bool) $this->owner->fresh()->mfa_enabled);
    }

    public function test_enrollment_stays_inactive_until_backup_acknowledgment_and_stores_only_hashed_codes(): void
    {
        $this->actingAs($this->owner);

        // Legacy direct activation route can no longer enable MFA without 3-step modal flow
        $this->post(route('owner.settings.mfa.configure'), [
            'current_password' => 'StrongPass2026!',
            'code' => '123456',
        ])->assertSessionHasErrors('code');
        $this->assertFalse((bool) $this->owner->fresh()->mfa_enabled);

        $start = $this->postJson(route('profile.mfa.start'))->assertOk();
        $enrollmentId = (string) $start->json('enrollment_id');
        $secret = (string) $start->json('setup_key');

        $verify = $this->postJson(route('profile.mfa.verify'), [
            'enrollment_id' => $enrollmentId,
            'code' => $this->totpCode($secret),
        ])->assertOk();

        $backupCodes = $verify->json('backup_codes');
        $this->assertIsArray($backupCodes);
        $this->assertCount(8, $backupCodes);
        foreach ($backupCodes as $code) {
            $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code);
        }

        // Verification alone MUST NOT activate MFA yet
        $this->assertFalse((bool) $this->owner->fresh()->mfa_enabled);
        $this->assertNull($this->owner->fresh()->mfa_confirmed_at);

        // Unacknowledged or invalid acknowledgment method must be rejected
        $this->postJson(route('profile.mfa.confirm'), [
            'enrollment_id' => $enrollmentId,
            'acknowledged' => false,
            'acknowledgment_method' => 'copied',
        ])->assertStatus(422);

        $this->postJson(route('profile.mfa.confirm'), [
            'enrollment_id' => $enrollmentId,
            'acknowledged' => true,
            'acknowledgment_method' => 'viewed',
        ])->assertStatus(422);

        $this->assertFalse((bool) $this->owner->fresh()->mfa_enabled);

        // Confirmed copy/print activates MFA cleanly
        $confirm = $this->postJson(route('profile.mfa.confirm'), [
            'enrollment_id' => $enrollmentId,
            'acknowledged' => true,
            'acknowledgment_method' => 'copied',
        ])->assertOk();

        $this->assertTrue((bool) $confirm->json('mfa_enabled'));
        $this->assertSame(8, $confirm->json('backup_codes_remaining'));

        $freshOwner = $this->owner->fresh();
        $this->assertTrue($freshOwner->hasMfaEnabled());
        $this->assertNotNull($freshOwner->mfa_confirmed_at);

        // Database must store hashes only, never plaintext backup codes
        $rawColumn = (string) DB::table('users')->where('id', $freshOwner->id)->value('mfa_backup_codes');
        foreach ($backupCodes as $code) {
            $this->assertStringNotContainsString($code, $rawColumn);
        }
        $storedRecords = $freshOwner->mfa_backup_codes;
        $this->assertCount(8, $storedRecords);
        $this->assertTrue(Hash::check(str_replace('-', '', $backupCodes[0]), $storedRecords[0]['hash']));

        // User array/API JSON and audit logs must never expose mfa_secret or backup code hashes/values
        $userArray = $freshOwner->toArray();
        $this->assertArrayNotHasKey('mfa_secret', $userArray);
        $this->assertArrayNotHasKey('mfa_backup_codes', $userArray);

        $me = $this->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame(8, $me->json('user.backup_codes_remaining'));
        $meBody = (string) $me->getContent();
        $this->assertStringNotContainsString($secret, $meBody);
        $this->assertStringNotContainsString($backupCodes[0], $meBody);

        // System Admin backup export must exclude sensitive user backup hashes and secrets
        $this->flushSession();
        auth()->shouldUse('web');
        $sysBackup = $this->actingAs($this->sysAdmin, 'web')
            ->post(route('sysadmin.backup.download'), ['current_password' => 'StrongPass2026!'])
            ->assertOk();
        $sysBackupContent = $sysBackup->streamedContent();
        $this->assertStringNotContainsString($backupCodes[0], $sysBackupContent);
        $this->assertStringNotContainsString($secret, $sysBackupContent);
    }

    public function test_canceling_unconfirmed_enrollment_discards_pending_setup_cleanly(): void
    {
        $this->actingAs($this->staff);
        $start = $this->postJson(route('profile.mfa.start'))->assertOk();
        $enrollmentId = (string) $start->json('enrollment_id');
        $secret = (string) $start->json('setup_key');

        $this->postJson(route('profile.mfa.verify'), [
            'enrollment_id' => $enrollmentId,
            'code' => $this->totpCode($secret),
        ])->assertOk();

        $this->postJson(route('profile.mfa.cancel'), [
            'enrollment_id' => $enrollmentId,
        ])->assertOk();

        $this->assertFalse($this->staff->fresh()->hasMfaEnabled());

        // Cannot confirm an already discarded enrollment
        $this->postJson(route('profile.mfa.confirm'), [
            'enrollment_id' => $enrollmentId,
            'acknowledged' => true,
            'acknowledgment_method' => 'printed',
        ])->assertStatus(422);
    }

    public function test_backup_codes_are_single_use_and_totp_replay_is_rejected(): void
    {
        [$secret, $backupCodes] = $this->enrollUserViaMfaService($this->staff);

        // First login succeeds via TOTP and records used time step
        $firstTotp = $this->totpCode($secret);
        $login1 = $this->postJson('/api/v1/auth/login', [
            'username' => $this->staff->username,
            'password' => 'StrongPass2026!',
            'device_name' => 'Phone A',
        ])->assertOk();

        $verify1 = $this->postJson('/api/v1/auth/mfa/verify', [
            'mfa_token' => $login1->json('mfa_token'),
            'code' => $firstTotp,
            'device_name' => 'Phone A',
        ])->assertOk();

        $this->withToken((string) $verify1->json('token'))
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        // Replaying the exact same TOTP code inside the same 30-second step is rejected
        $login2 = $this->postJson('/api/v1/auth/login', [
            'username' => $this->staff->username,
            'password' => 'StrongPass2026!',
            'device_name' => 'Phone A',
        ])->assertOk();

        $this->postJson('/api/v1/auth/mfa/verify', [
            'mfa_token' => $login2->json('mfa_token'),
            'code' => $firstTotp,
            'device_name' => 'Phone A',
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        // Normalized lowercase backup code (without dash) succeeds once
        $normalizedBackup = strtolower(str_replace('-', '', $backupCodes[0]));
        $verifiedBackup = $this->postJson('/api/v1/auth/mfa/verify', [
            'mfa_token' => $login2->json('mfa_token'),
            'code' => $normalizedBackup,
            'device_name' => 'Phone A',
        ])->assertOk();

        $this->assertSame('backup_code', $verifiedBackup->json('mfa_verified_via'));
        $this->assertSame(7, $this->staff->fresh()->remainingBackupCodesCount());

        // Logout then verify the consumed backup code CANNOT be reused
        $token = (string) $verifiedBackup->json('token');
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();

        $login3 = $this->postJson('/api/v1/auth/login', [
            'username' => $this->staff->username,
            'password' => 'StrongPass2026!',
            'device_name' => 'Phone A',
        ])->assertOk();

        $this->postJson('/api/v1/auth/mfa/verify', [
            'mfa_token' => $login3->json('mfa_token'),
            'code' => $backupCodes[0],
            'device_name' => 'Phone A',
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertSame(7, $this->staff->fresh()->remainingBackupCodesCount());
    }

    public function test_regenerating_backup_codes_requires_explicit_confirmation_and_invalidates_previous_codes(): void
    {
        [$secret, $initialCodes] = $this->enrollUserViaMfaService($this->owner);

        $this->actingAs($this->owner);

        // Missing confirmation checkbox rejects request without touching existing codes
        $this->postJson(route('profile.mfa.backup-codes.regenerate'), [
            'current_password' => 'StrongPass2026!',
            'mfa_code' => $this->totpCode($secret),
            'confirm_invalidate' => false,
        ])->assertStatus(422)->assertJsonValidationErrors('confirm_invalidate');

        // Advance clock to next TOTP window cleanly, confirm regeneration
        $this->travel(35)->seconds();
        $regen = $this->postJson(route('profile.mfa.backup-codes.regenerate'), [
            'current_password' => 'StrongPass2026!',
            'mfa_code' => $this->totpCode($secret),
            'confirm_invalidate' => true,
        ])->assertOk();

        $newCodes = $regen->json('backup_codes');
        $this->assertCount(8, $newCodes);
        $this->assertNotSame($initialCodes, $newCodes);

        // Logout owner so we can test login with old vs new code
        $this->post(route('logout'));

        $this->post(route('login'), [
            'username' => $this->owner->username,
            'password' => 'StrongPass2026!',
        ])->assertRedirect(route('login.mfa'));

        // Old backup code must fail
        $this->post(route('login.mfa.verify'), [
            'code' => $initialCodes[0],
        ])->assertSessionHasErrors('code');
        $this->assertGuest();

        // New backup code must work
        $this->post(route('login.mfa.verify'), [
            'code' => $newCodes[0],
        ])->assertRedirect(route('owner.dashboard'));
        $this->assertAuthenticatedAs($this->owner);
        $this->assertSame(7, $this->owner->fresh()->remainingBackupCodesCount());
    }

    public function test_mandatory_mfa_enrollment_cannot_be_bypassed_on_web_or_api_and_cannot_be_disabled(): void
    {
        $this->staff->forceFill(['mfa_required' => true])->save();

        // Web login forces redirect to profile setup modal and blocks operational pages
        $this->post(route('login'), [
            'username' => $this->staff->username,
            'password' => 'StrongPass2026!',
        ])->assertRedirect(route('profile.show', ['setup_mfa' => 1]));

        $this->get(route('staff.dashboard'))
            ->assertRedirect(route('profile.show', ['setup_mfa' => 1]));

        // Mandatory account cannot cancel MFA enrollment
        $this->postJson(route('profile.mfa.cancel'))->assertStatus(422);

        // Sanctum API login flags mfa_enrollment_required and blocks operational API routes
        $this->post(route('logout'));
        $apiLogin = $this->postJson('/api/v1/auth/login', [
            'username' => $this->staff->username,
            'password' => 'StrongPass2026!',
            'device_name' => 'Mobile Device',
        ])->assertOk();

        $this->assertTrue((bool) $apiLogin->json('mfa_enrollment_required'));
        $token = (string) $apiLogin->json('token');

        $this->withToken($token)
            ->getJson('/api/v1/inventory')
            ->assertStatus(403)
            ->assertJson(['mfa_enrollment_required' => true]);

        // Completing the 3-step enrollment via API unlocks access and prevents disabling
        $start = $this->withToken($token)->postJson('/api/v1/profile/mfa/start')->assertOk();
        $enrollmentId = (string) $start->json('enrollment_id');
        $secret = (string) $start->json('setup_key');

        $this->withToken($token)->postJson('/api/v1/profile/mfa/verify', [
            'enrollment_id' => $enrollmentId,
            'code' => $this->totpCode($secret),
        ])->assertOk();

        $this->withToken($token)->postJson('/api/v1/profile/mfa/confirm', [
            'enrollment_id' => $enrollmentId,
            'acknowledged' => true,
            'acknowledgment_method' => 'printed',
        ])->assertOk();

        $this->withToken($token)->getJson('/api/v1/inventory')->assertOk();

        // Mandatory user cannot disable MFA
        $this->travel(35)->seconds();
        $this->withToken($token)->deleteJson('/api/v1/profile/mfa', [
            'current_password' => 'StrongPass2026!',
            'mfa_code' => $this->totpCode($secret),
        ])->assertStatus(422);
    }

    public function test_all_four_roles_enforce_mfa_challenge_on_web_and_api_and_preserve_session_locking(): void
    {
        $accounts = [
            [$this->sysAdmin, 'sysadmin.dashboard'],
            [$this->owner, 'owner.dashboard'],
            [$this->staff, 'staff.dashboard'],
            [$this->supplierUser, 'supplier.dashboard'],
        ];

        foreach ($accounts as [$user, $expectedRoute]) {
            [$secret] = $this->enrollUserViaMfaService($user);

            // Web login must pause at MFA challenge and NOT create an authenticated session prematurely
            $this->post(route('login'), [
                'username' => $user->username,
                'password' => 'StrongPass2026!',
            ])->assertRedirect(route('login.mfa'));

            $this->assertGuest();
            $this->assertDatabaseMissing('user_active_sessions', ['user_id' => $user->id]);

            // MFA challenge view renders cleanly
            $this->get(route('login.mfa'))
                ->assertOk()
                ->assertSee($user->username);

            // Wrong MFA code stays unauthenticated
            $this->post(route('login.mfa.verify'), ['code' => '999999'])
                ->assertSessionHasErrors('code');
            $this->assertGuest();

            // Valid TOTP completes web login and claims single active session
            $this->post(route('login.mfa.verify'), [
                'code' => $this->totpCode($secret),
            ])->assertRedirect(route($expectedRoute));

            $this->assertAuthenticatedAs($user);
            $this->assertDatabaseHas('user_active_sessions', ['user_id' => $user->id]);

            $this->post(route('logout'))->assertRedirect(route('login'));
        }

        // Single-active-session conflict during API MFA verify must NOT burn a single-use backup code
        [, $staffBackupCodes] = $this->enrollUserViaMfaService($this->staff, true);
        $this->assertSame(8, $this->staff->fresh()->remainingBackupCodesCount());

        // Hold an active session for staff
        $this->post(route('login'), [
            'username' => $this->staff->username,
            'password' => 'StrongPass2026!',
        ])->assertRedirect(route('login.mfa'));

        // Log in on Device 2 via API password step, receive mfa_token
        $device2Challenge = $this->postJson('/api/v1/auth/login', [
            'username' => $this->staff->username,
            'password' => 'StrongPass2026!',
            'device_name' => 'Second Phone',
        ])->assertOk();

        // Finish Device 1 web session using TOTP so staff holds active web session
        $this->post(route('login.mfa.verify'), [
            'code' => $this->totpCode((string) $this->staff->fresh()->mfa_secret),
        ])->assertRedirect(route('staff.dashboard'));

        // Now Device 2 submits backup code while Device 1 is already active -> conflict 422 AND backup code preserved
        $this->postJson('/api/v1/auth/mfa/verify', [
            'mfa_token' => $device2Challenge->json('mfa_token'),
            'code' => $staffBackupCodes[0],
            'device_name' => 'Second Phone',
        ])->assertStatus(422);

        $this->assertSame(8, $this->staff->fresh()->remainingBackupCodesCount());
        $this->assertSame(0, PersonalAccessToken::where('tokenable_id', $this->staff->id)->count());
    }

    public function test_staff_and_supplier_profile_show_mfa_modal_card_without_admin_module_leakage(): void
    {
        $staffProfile = $this->actingAs($this->staff)->get(route('profile.show'));
        $staffProfile->assertOk();
        $staffProfile->assertSee('Multi-Factor Authentication (2FA)');
        $staffProfile->assertSee('id="mfaSetupModal"', false);
        $staffProfile->assertDontSee('Settings');
        $staffProfile->assertDontSee('#6A1B9A');

        $this->flushSession();
        $this->actingAs($this->supplierUser)->get(route('profile.show'))
            ->assertOk()
            ->assertSee('Multi-Factor Authentication (2FA)');
    }

    public function test_password_reset_clears_pending_mfa_challenges_and_disabled_or_unlinked_accounts_cannot_start_mfa_login(): void
    {
        Notification::fake();
        Mail::fake();

        [$secret] = $this->enrollUserViaMfaService($this->owner);

        // Issue API login MFA challenge before resetting password
        $challengeRes = $this->postJson('/api/v1/auth/login', [
            'username' => $this->owner->username,
            'password' => 'StrongPass2026!',
            'device_name' => 'Mobile',
        ])->assertOk();
        $staleMfaToken = (string) $challengeRes->json('mfa_token');

        // Request and submit password reset
        $resetCode = '654321';
        DB::table('password_resets')->insert([
            'email' => $this->owner->email,
            'token' => Hash::make($resetCode),
            'created_at' => now(),
        ]);

        $this->post(route('password.update'), [
            'email' => $this->owner->email,
            'code' => $resetCode,
            'password' => 'BrandNewPass2026!',
            'password_confirmation' => 'BrandNewPass2026!',
        ])->assertRedirect(route('login'));

        // Pre-reset MFA challenge token must be invalidated
        $this->postJson('/api/v1/auth/mfa/verify', [
            'mfa_token' => $staleMfaToken,
            'code' => $this->totpCode($secret),
            'device_name' => 'Mobile',
        ])->assertStatus(422);

        // Deactivated account is rejected before any MFA prompt
        $this->owner->forceFill(['is_active' => false])->save();
        $this->post(route('login'), [
            'username' => $this->owner->username,
            'password' => 'BrandNewPass2026!',
        ])->assertSessionHasErrors('username');
        $this->assertFalse(session()->has('_eb_login_mfa'));

        // Inactive supplier blocks supplier user even with valid password
        $this->activeSupplier->forceFill(['is_active' => false])->save();
        $this->post(route('login'), [
            'username' => $this->supplierUser->username,
            'password' => 'StrongPass2026!',
        ])->assertSessionHasErrors('username');
        $this->assertNull(UserActiveSession::where('user_id', $this->supplierUser->id)->first());
    }

    public function test_settings_surfaces_email_mfa_availability_and_guides_to_offline_authenticator_when_smtp_disabled(): void
    {
        config(['mail.default' => 'log']);

        $res = $this->actingAs($this->owner)->get(route('owner.settings.index'))->assertOk();
        $res->assertSee('id="owner-email-mfa-unavailable-notice"', false);
        $res->assertSee('id="owner-email-mfa-disabled-btn"', false);
        $res->assertDontSee('Send 6-Digit MFA Code to Email');
        $res->assertDontSee('production SMTP mail is not configured');

        $this->post(route('owner.settings.mfa.challenge'))
            ->assertSessionHasErrors('mfa_code');

        Mail::fake();
        config(['mail.default' => 'array']);

        $enabledRes = $this->actingAs($this->owner)->get(route('owner.settings.index'))->assertOk();
        $enabledRes->assertDontSee('id="owner-email-mfa-unavailable-notice"', false);
        $enabledRes->assertSee('Send 6-Digit MFA Code to Email');

        $apiLogin = $this->postJson('/api/v1/auth/login', [
            'username' => $this->owner->username,
            'password' => 'StrongPass2026!',
            'device_name' => 'Tablet',
        ])->assertOk();
        $this->withToken((string) $apiLogin->json('token'))
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('system_info.email_mfa_available', true);
    }

    public function test_password_change_requires_authenticator_or_backup_code_when_mfa_is_enabled_on_web_and_api(): void
    {
        [$secret, $backupCodes] = $this->enrollUserViaMfaService($this->staff);

        // Web profile shows MFA input when MFA is active
        $this->actingAs($this->staff->fresh())
            ->get(route('profile.show'))
            ->assertOk()
            ->assertSee('MFA Protected')
            ->assertSee('id="password-mfa-code"', false);

        // Missing MFA code rejected on Web
        $this->actingAs($this->staff->fresh())
            ->put(route('profile.password'), [
                'current_password' => 'StrongPass2026!',
                'password' => 'UpdatedPass2026!',
                'password_confirmation' => 'UpdatedPass2026!',
            ])
            ->assertSessionHasErrors('mfa_code');

        // Wrong MFA code rejected on Web
        $this->actingAs($this->staff->fresh())
            ->put(route('profile.password'), [
                'current_password' => 'StrongPass2026!',
                'password' => 'UpdatedPass2026!',
                'password_confirmation' => 'UpdatedPass2026!',
                'mfa_code' => '000000',
            ])
            ->assertSessionHasErrors('mfa_code');

        // Valid TOTP code permits Web password change
        $this->actingAs($this->staff->fresh())
            ->put(route('profile.password'), [
                'current_password' => 'StrongPass2026!',
                'password' => 'UpdatedPass2026!',
                'password_confirmation' => 'UpdatedPass2026!',
                'mfa_code' => $this->totpCode($secret),
            ])
            ->assertRedirect(route('profile.show'))
            ->assertSessionHas('success');

        $this->assertTrue(Hash::check('UpdatedPass2026!', $this->staff->fresh()->password));
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->staff->id,
            'action' => 'profile_password_changed',
            'details' => 'Account password changed with Authenticator MFA verification.',
        ]);

        // Single-use backup code also works and decrements remaining count
        $this->actingAs($this->staff->fresh())
            ->put(route('profile.password'), [
                'current_password' => 'UpdatedPass2026!',
                'password' => 'BackupChanged2026!',
                'password_confirmation' => 'BackupChanged2026!',
                'mfa_code' => $backupCodes[0],
            ])
            ->assertRedirect(route('profile.show'))
            ->assertSessionHas('success');

        $this->assertSame(7, $this->staff->fresh()->remainingBackupCodesCount());
        $this->assertTrue(Hash::check('BackupChanged2026!', $this->staff->fresh()->password));

        // API password change also enforces MFA when enabled
        auth()->logout();
        $this->flushSession();
        UserActiveSession::where('user_id', $this->staff->id)->delete();
        $this->travel(35)->seconds();

        $loginChallenge = $this->postJson('/api/v1/auth/login', [
            'username' => $this->staff->username,
            'password' => 'BackupChanged2026!',
            'device_name' => 'StaffPhone',
        ])->assertOk();

        $verifiedLogin = $this->postJson('/api/v1/auth/mfa/verify', [
            'mfa_token' => (string) $loginChallenge->json('mfa_token'),
            'code' => $this->totpCode($secret),
            'device_name' => 'StaffPhone',
        ])->assertOk();
        $apiToken = (string) $verifiedLogin->json('token');
        $this->travel(35)->seconds();

        $this->withToken($apiToken)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'BackupChanged2026!',
                'password' => 'ApiUpdatedPass2026!',
                'password_confirmation' => 'ApiUpdatedPass2026!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['mfa_code']);

        $this->withToken($apiToken)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'BackupChanged2026!',
                'password' => 'ApiUpdatedPass2026!',
                'password_confirmation' => 'ApiUpdatedPass2026!',
                'mfa_code' => $this->totpCode($secret),
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Password changed.');

        $this->assertTrue(Hash::check('ApiUpdatedPass2026!', $this->staff->fresh()->password));
    }

    public function test_owner_staff_password_reset_requires_mfa_when_owner_has_mfa_enabled_on_web_and_api(): void
    {
        [$secret] = $this->enrollUserViaMfaService($this->owner);

        $this->actingAs($this->owner->fresh())
            ->get(route('owner.staff.edit', $this->staff))
            ->assertOk()
            ->assertSee('id="staff-reset-mfa-code"', false);

        // Missing MFA code rejected on Web
        $this->actingAs($this->owner->fresh())
            ->put(route('owner.staff.password', $this->staff), [
                'password' => 'StaffResetPass2026!',
                'password_confirmation' => 'StaffResetPass2026!',
            ])
            ->assertSessionHasErrors('mfa_code');

        // Valid TOTP permits Web staff password reset
        $this->actingAs($this->owner->fresh())
            ->put(route('owner.staff.password', $this->staff), [
                'password' => 'StaffResetPass2026!',
                'password_confirmation' => 'StaffResetPass2026!',
                'mfa_code' => $this->totpCode($secret),
            ])
            ->assertRedirect(route('owner.staff.edit', $this->staff))
            ->assertSessionHas('success');

        $this->assertTrue(Hash::check('StaffResetPass2026!', $this->staff->fresh()->password));
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->owner->id,
            'action' => 'staff_password_reset',
            'details' => 'Staff password reset by an owner (MFA verified).',
        ]);

        // API staff password reset also enforces Owner MFA
        auth()->logout();
        $this->flushSession();
        UserActiveSession::where('user_id', $this->owner->id)->delete();
        $this->travel(35)->seconds();

        $challenge = $this->postJson('/api/v1/auth/login', [
            'username' => $this->owner->username,
            'password' => 'StrongPass2026!',
            'device_name' => 'OwnerTablet',
        ])->assertOk();

        $login = $this->postJson('/api/v1/auth/mfa/verify', [
            'mfa_token' => (string) $challenge->json('mfa_token'),
            'code' => $this->totpCode($secret),
            'device_name' => 'OwnerTablet',
        ])->assertOk();
        $ownerToken = (string) $login->json('token');
        $this->travel(35)->seconds();

        $this->withToken($ownerToken)
            ->putJson("/api/v1/staff/{$this->staff->id}/password", [
                'password' => 'ApiStaffReset2026!',
                'password_confirmation' => 'ApiStaffReset2026!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['mfa_code']);

        $this->withToken($ownerToken)
            ->putJson("/api/v1/staff/{$this->staff->id}/password", [
                'password' => 'ApiStaffReset2026!',
                'password_confirmation' => 'ApiStaffReset2026!',
                'mfa_code' => $this->totpCode($secret),
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Staff password reset.');

        $this->assertTrue(Hash::check('ApiStaffReset2026!', $this->staff->fresh()->password));
    }

    /**
     * Enroll a user through MfaService cleanly and return [secret, backupCodes].
     *
     * @return array{0: string, 1: array<int, string>}
     */
    private function enrollUserViaMfaService(User $user, bool $resetExisting = false): array
    {
        if ($resetExisting) {
            $user->forceFill([
                'mfa_enabled' => false,
                'mfa_secret' => null,
                'mfa_backup_codes' => null,
                'mfa_confirmed_at' => null,
                'mfa_last_totp_step' => null,
            ])->save();
            Cache::forget("mfa:enrollment:user:{$user->id}");
        }

        $service = app(MfaService::class);
        $request = request();
        $started = $service->startEnrollment($user, $request);
        $secret = $started['setup_key'];
        $verified = $service->verifyEnrollmentCode(
            $user,
            $request,
            $started['enrollment_id'],
            $this->totpCode($secret)
        );
        $service->confirmEnrollment($user, $request, $started['enrollment_id'], true, 'copied');
        $this->travel(35)->seconds();

        return [$secret, $verified['backup_codes']];
    }

    private function totpCode(string $secret, ?int $timestamp = null): string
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

        $counter = (int) floor(($timestamp ?? now()->timestamp) / 30);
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
