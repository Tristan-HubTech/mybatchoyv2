<?php

namespace Tests\Feature;

use App\Models\BusinessSetting;
use App\Models\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\StockAdjustmentRequest;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Services\MfaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OwnerSupplierAndStaffAuditFixTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $staff;

    private User $supplierUser;

    private User $sysAdmin;

    private Supplier $supplier;

    private InventoryItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        BusinessSetting::create([
            'business_name' => 'Eustace Batchoy',
            'session_timeout_minutes' => 30,
            'default_minimum_stock_level' => 5,
            'default_reorder_level' => 10,
        ]);

        $sysRole = Role::create(['name' => 'system_admin', 'label' => 'System Admin']);
        $ownerRole = Role::create(['name' => 'owner', 'label' => 'Owner / Admin']);
        $staffRole = Role::create(['name' => 'staff', 'label' => 'Staff']);
        $supplierRole = Role::create(['name' => 'supplier', 'label' => 'Supplier']);

        $this->supplier = Supplier::create([
            'name' => 'Molo Noodles Supplier',
            'is_active' => true,
        ]);

        $this->owner = User::factory()->create([
            'role_id' => $ownerRole->id,
            'username' => 'audit_owner',
            'email' => 'audit_owner@example.test',
            'password' => 'StrongPass2026!',
            'is_active' => true,
        ]);

        $this->staff = User::factory()->create([
            'role_id' => $staffRole->id,
            'username' => 'audit_staff',
            'email' => 'audit_staff@example.test',
            'password' => 'StrongPass2026!',
            'is_active' => true,
        ]);

        $this->supplierUser = User::factory()->create([
            'role_id' => $supplierRole->id,
            'supplier_id' => $this->supplier->id,
            'username' => 'audit_supplier_user',
            'email' => 'audit_supplier_user@example.test',
            'password' => 'StrongPass2026!',
            'is_active' => true,
        ]);

        $this->sysAdmin = User::factory()->create([
            'role_id' => $sysRole->id,
            'username' => 'audit_sysadmin',
            'email' => 'audit_sysadmin@example.test',
            'password' => 'StrongPass2026!',
            'is_active' => true,
        ]);

        $category = InventoryCategory::create(['name' => 'Noodles']);
        $unit = Unit::create(['name' => 'Kilograms', 'short_name' => 'kg']);

        $this->item = InventoryItem::create([
            'name' => 'Fresh Miki',
            'sku' => 'MIKI-AUDIT-01',
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'current_quantity' => 15,
            'minimum_stock_level' => 5,
            'reorder_level' => 10,
            'is_active' => true,
        ]);
    }

    public function test_profile_back_link_routes_every_role_to_their_own_dashboard_without_403(): void
    {
        $this->actingAs($this->supplierUser)
            ->get(route('profile.show'))
            ->assertOk()
            ->assertSee(route('supplier.dashboard'), false)
            ->assertSee(route('supplier.profile'), false)
            ->assertDontSee(route('staff.dashboard'), false);

        $this->flushSession();
        $this->actingAs($this->sysAdmin)
            ->get(route('profile.show'))
            ->assertOk()
            ->assertSee(route('sysadmin.dashboard'), false)
            ->assertDontSee(route('staff.dashboard'), false);
    }

    public function test_role_scoped_onboarding_guides_and_clean_owner_dashboard_and_reports(): void
    {
        // Supplier gets Supplier Portal Guide (never Staff/Kitchen inventory steps)
        $supDash = $this->actingAs($this->supplierUser)
            ->get(route('supplier.dashboard'))
            ->assertOk();
        $supDash->assertSee('Welcome to the Eustace Batchoy Supplier Portal');
        $supDash->assertSee('Review Assigned Purchase Orders');
        $supDash->assertDontSee('Remove Stock When Used in Kitchen');

        // System Admin does not render business onboarding guide
        $this->flushSession();
        $this->actingAs($this->sysAdmin)
            ->get(route('sysadmin.dashboard'))
            ->assertOk()
            ->assertDontSee('id="firstTimeGuideBanner"', false)
            ->assertDontSee('id="openHelpGuideBtn"', false);

        // Owner dashboard shows Pending Business Actions instead of technical System Status
        $this->flushSession();
        $ownerDash = $this->actingAs($this->owner)
            ->get(route('owner.dashboard'))
            ->assertOk();
        $ownerDash->assertSee('Pending Business Actions');
        $ownerDash->assertDontSee('<span>System Status</span>', false);
        $ownerDash->assertDontSee('Database<br>Connected', false);

        // Owner reports no longer double-escapes &rarr;
        $reports = $this->actingAs($this->owner)
            ->get(route('owner.reports.index'))
            ->assertOk();
        $reports->assertSee('View All →');
        $reports->assertDontSee('&amp;rarr;', false);

        // Owner settings removes negative notices & SMTP Off jargon
        $settings = $this->actingAs($this->owner)
            ->get(route('owner.settings.index'))
            ->assertOk();
        $settings->assertDontSee('(SMTP Off)');
        $settings->assertDontSee('Expiration notifications are unavailable');
    }

    public function test_purchases_preserve_old_items_and_show_supplier_rejection_notes_and_store_notes(): void
    {
        // Validation failure on supplier_po without supplier retains previously submitted line items
        $failRes = $this->actingAs($this->owner)
            ->from(route('owner.purchases.create'))
            ->post(route('owner.purchases.store'), [
                'purchase_date' => now()->toDateString(),
                'fulfillment_mode' => 'supplier_po',
                'items' => [
                    [
                        'inventory_item_id' => $this->item->id,
                        'quantity' => '12.5',
                        'unit_cost' => '85.00',
                    ],
                ],
            ]);

        $failRes->assertRedirect(route('owner.purchases.create'));
        $this->actingAs($this->owner)
            ->get(route('owner.purchases.create'))
            ->assertOk()
            ->assertSee('value="12.5"', false)
            ->assertSee('value="85.00"', false);

        // Create a supplier PO with notes and reject it as Supplier
        $po = Purchase::create([
            'supplier_id' => $this->supplier->id,
            'created_by' => $this->owner->id,
            'purchase_number' => 'PO-TEST-REJECT-01',
            'purchase_date' => now()->toDateString(),
            'notes' => 'Deliver before 6:00 AM kitchen prep',
            'total_amount' => 500.00,
            'fulfillment_mode' => 'supplier_po',
            'supplier_status' => 'pending',
            'delivery_status' => 'awaiting_confirmation',
            'received_in_inventory' => false,
        ]);

        $this->flushSession();
        $this->actingAs($this->supplierUser)
            ->get(route('supplier.orders.index'))
            ->assertOk()
            ->assertSee('Deliver before 6:00 AM kitchen prep');

        $this->actingAs($this->supplierUser)
            ->post(route('supplier.orders.reject', $po), [
                'delivery_notes' => 'Machine maintenance — next batch tomorrow',
            ])
            ->assertRedirect(route('supplier.orders.index'));

        // Owner sees rejection reason in /owner/purchases
        $this->flushSession();
        $this->actingAs($this->owner)
            ->get(route('owner.purchases.index'))
            ->assertOk()
            ->assertSee('Machine maintenance — next batch tomorrow');
    }

    public function test_supplier_account_reset_password_ui_and_mfa_and_staff_adjustment_review_notes(): void
    {
        // Enroll Owner MFA
        $mfa = app(MfaService::class);
        $started = $mfa->startEnrollment($this->owner, request());
        $secret = $started['setup_key'];
        $mfa->verifyEnrollmentCode($this->owner, request(), $started['enrollment_id'], $this->totpCode($secret));
        $mfa->confirmEnrollment($this->owner, request(), $started['enrollment_id'], true, 'copied');
        $this->travel(35)->seconds();

        $this->actingAs($this->owner->fresh())
            ->get(route('owner.supplier-accounts.index'))
            ->assertOk()
            ->assertSee('Reset Password')
            ->assertSee('id="resetSupplierPasswordModal"', false)
            ->assertSee('id="supResetMfaCode"', false);

        // Reset supplier account password requires MFA when Owner MFA active
        $this->actingAs($this->owner->fresh())
            ->put(route('owner.supplier-accounts.password', $this->supplierUser), [
                'current_password' => 'StrongPass2026!',
                'password' => 'NewSupPass2026!',
                'password_confirmation' => 'NewSupPass2026!',
            ])
            ->assertSessionHasErrors('mfa_code');

        $this->actingAs($this->owner->fresh())
            ->put(route('owner.supplier-accounts.password', $this->supplierUser), [
                'current_password' => 'StrongPass2026!',
                'mfa_code' => $this->totpCode($secret),
                'password' => 'NewSupPass2026!',
                'password_confirmation' => 'NewSupPass2026!',
            ])
            ->assertRedirect(route('owner.supplier-accounts.index'))
            ->assertSessionHas('success');

        $this->assertTrue(Hash::check('NewSupPass2026!', $this->supplierUser->fresh()->password));

        // Staff sees request_type and Owner review_notes on /staff/stock-adjustments
        $adj = StockAdjustmentRequest::create([
            'inventory_item_id' => $this->item->id,
            'requested_by' => $this->staff->id,
            'request_type' => 'stock_count',
            'previous_quantity' => 15,
            'counted_quantity' => 12,
            'reason' => 'Morning freezer count',
            'status' => 'pending',
        ]);

        $this->actingAs($this->owner->fresh())
            ->post(route('owner.adjustments.reject', $adj), [
                'review_notes' => 'Recount unopened sack in back storage',
            ])
            ->assertRedirect(route('owner.adjustments.index'));

        $this->flushSession();
        $this->actingAs($this->staff)
            ->get(route('staff.adjustments.index'))
            ->assertOk()
            ->assertSee('Stock Count')
            ->assertSee('Recount unopened sack in back storage');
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
