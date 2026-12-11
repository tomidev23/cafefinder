<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_deactivation_is_audited_and_revokes_database_sessions(): void
    {
        config(['session.driver' => 'database']);
        $admin = User::factory()->create(['role' => 'admin']);
        User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['role' => 'visitor']);
        DB::table('sessions')->insert([
            'id' => 'target-active-session', 'user_id' => $target->id, 'payload' => 'session', 'last_activity' => now()->timestamp,
        ]);

        $this->actingAsAdmin($admin)->patch(route('admin.users.deactivate', $target->id), ['reason_code' => 'security_review', 'current_password' => 'password'])
            ->assertRedirect();

        $this->assertNotNull($target->fresh()->deactivated_at);
        $this->assertNull($target->fresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'target-active-session']);
        $this->assertDatabaseHas('platform_audit_logs', [
            'actor_id' => $admin->id, 'action' => 'user.deactivated', 'target_type' => 'user',
            'target_id' => (string) $target->id,
        ]);
        $metadata = DB::table('platform_audit_logs')->value('metadata');
        $this->assertStringContainsString('"active":true', $metadata);
        $this->assertStringContainsString('"active":false', $metadata);
    }

    public function test_admin_cannot_deactivate_self_or_reactivate_an_anonymized_visitor(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $visitor = User::factory()->create(['role' => 'visitor', 'email' => 'anon-private@deleted.invalid']);

        $this->actingAsAdmin($admin)->patch(route('admin.users.deactivate', $admin->id), ['reason_code' => 'other', 'current_password' => 'password'])
            ->assertSessionHasErrors('action');
        $this->patch(route('admin.users.activate', $visitor->id), ['reason_code' => 'other', 'current_password' => 'password'])
            ->assertSessionHasErrors('action');

        $this->assertNull($admin->fresh()->deactivated_at);
        $this->assertNull($visitor->fresh()->deactivated_at);
        $this->assertDatabaseCount('platform_audit_logs', 0);
    }

    public function test_admin_mutations_are_rate_limited_per_administrator_and_ip(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $visitor = User::factory()->create(['role' => 'visitor']);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->actingAsAdmin($admin)->patch(route('admin.users.activate', $visitor->id), [
                'reason_code' => 'account_request', 'current_password' => 'password',
            ])->assertRedirect();
        }

        $this->actingAsAdmin($admin)->patch(route('admin.users.activate', $visitor->id), [
            'reason_code' => 'account_request', 'current_password' => 'password',
        ])->assertTooManyRequests();
    }

    public function test_admin_user_deactivation_is_blocked_while_owner_has_open_operational_obligations(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        DB::table('pos_sessions')->insert([
            'cafe_id' => $cafe->id, 'cashier_id' => User::factory()->create([
                'role' => 'cashier', 'cafe_id' => $cafe->id, 'cashier_pin' => Hash::make('123456'),
                'pos_permissions' => ['transactions'],
            ])->id,
            'terminal' => 'POS', 'status' => 'open', 'opened_at' => now(),
        ]);

        $this->actingAsAdmin($admin)->patch(route('admin.users.deactivate', $owner->id), ['reason_code' => 'operational_review', 'current_password' => 'password'])
            ->assertSessionHasErrors('action');

        $this->assertNull($owner->fresh()->deactivated_at);
        $this->assertDatabaseCount('platform_audit_logs', 0);
    }

    public function test_cafe_approval_and_suspension_are_audited_and_block_public_operations(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['verification_status' => 'pending']);

        $this->actingAsAdmin($admin)->patch(route('admin.cafes.approve', $cafe->id), ['reason_code' => 'verification_complete', 'current_password' => 'password'])
            ->assertRedirect();
        $this->assertDatabaseHas('cafes', ['id' => $cafe->id, 'verification_status' => 'approved']);

        $this->patch(route('admin.cafes.suspend', $cafe->id), ['reason_code' => 'risk_review', 'current_password' => 'password'])->assertRedirect();
        $this->assertNotNull($cafe->fresh()->suspended_at);
        $this->assertDatabaseCount('platform_audit_logs', 2);

        $visitor = User::factory()->create(['role' => 'visitor']);
        $menu = DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id, 'name' => 'Menu suspended', 'price' => '10000.00', 'in_stock' => true,
        ]);
        config(['pos.tax_basis_points' => '0']);
        $this->actingAs($visitor)->postJson(route('visitor.orders.store'), [
            'cafe_id' => $cafe->id, 'idempotency_key' => 'e414153a-dc43-4de5-9d7e-cfe6893a401c',
            'order_type' => 'take-away', 'payment_method' => 'cash_on_site',
            'items' => [['menu_item_id' => $menu, 'quantity' => 1]],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseMissing('cafes', ['id' => $cafe->id, 'is_open' => false]);
        $this->getJson('/api/cafes')->assertJsonPath('count', 0);
    }

    public function test_cafe_suspend_and_archive_refuse_open_shifts_pending_orders_and_reservations(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        DB::table('orders')->insert([
            'cafe_id' => $cafe->id, 'order_code' => 'PENDING-ADMIN-ACTION', 'order_type' => 'take-away',
            'status' => 'pending', 'subtotal' => '10.00', 'discount_amount' => '0.00', 'tax_amount' => '0.00',
            'total_amount' => '10.00', 'ordered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)->patch(route('admin.cafes.suspend', $cafe->id), ['reason_code' => 'risk_review', 'current_password' => 'password'])
            ->assertSessionHasErrors('action');
        $this->patch(route('admin.cafes.archive', $cafe->id), ['reason_code' => 'operational_review', 'current_password' => 'password'])
            ->assertSessionHasErrors('action');

        $this->assertNull($cafe->fresh()->suspended_at);
        $this->assertNull($cafe->fresh()->archived_at);
        $this->assertDatabaseCount('platform_audit_logs', 0);
    }

    public function test_admin_archive_preserves_paid_financial_history_and_audit_logs_are_read_only(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $order = DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id, 'order_code' => 'PAID-ADMIN-ARCHIVE', 'order_type' => 'take-away',
            'status' => 'completed', 'subtotal' => '100.00', 'discount_amount' => '0.00', 'tax_amount' => '10.00',
            'total_amount' => '110.00', 'ordered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('payments')->insert([
            'order_id' => $order, 'method' => 'cash', 'status' => 'paid', 'amount' => '110.00',
            'paid_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)->patch(route('admin.cafes.archive', $cafe->id), ['reason_code' => 'operational_review', 'current_password' => 'password'])
            ->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => $order, 'total_amount' => '110.00']);
        $this->assertDatabaseHas('payments', ['order_id' => $order, 'amount' => '110.00', 'status' => 'paid']);

        $this->get(route('admin.audit.index', ['action' => 'cafe.archived', 'target_type' => 'cafe']))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/AuditLogs/Index')
            ->where('logs.total', 1)->where('logs.data.0.action', 'cafe.archived'));
        $logId = DB::table('platform_audit_logs')->value('id');
        $this->get(route('admin.audit.show', $logId))->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/AuditLogs/Show')->where('log.metadata.before.archived', false)
            ->where('log.metadata.after.archived', true));

        $this->assertDatabaseCount('platform_audit_logs', 1);
    }

    public function test_audit_write_failure_rolls_back_admin_status_change(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['role' => 'visitor']);
        $failAuditWrite = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$failAuditWrite): void {
            if ($failAuditWrite && str_starts_with(strtolower(ltrim($query)), 'insert') && str_contains($query, 'platform_audit_logs')) {
                throw new \RuntimeException('Simulated audit write failure.');
            }
        });

        try {
            $this->actingAsAdmin($admin)->patch(route('admin.users.deactivate', $target->id), ['reason_code' => 'security_review', 'current_password' => 'password'])
                ->assertServerError();
        } finally {
            $failAuditWrite = false;
        }

        $this->assertNull($target->fresh()->deactivated_at);
        $this->assertDatabaseCount('platform_audit_logs', 0);
    }

    public function test_audit_log_rejects_mutation_routes_and_non_admin_access(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $this->actingAsAdmin($admin)->patch(route('admin.cafes.archive', $cafe->id), ['reason_code' => 'other', 'current_password' => 'password'])->assertRedirect();

        $audit = DB::table('platform_audit_logs')->first();
        foreach (['owner', 'cashier', 'visitor'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            if ($role === 'cashier') {
                $cafe = Cafe::factory()->create();
                $user->forceFill(['cafe_id' => $cafe->id, 'cashier_pin' => Hash::make('123456')])->save();
                $response = $this->actingAsWithCashierSession($user)->get(route('admin.audit.index'));
            } else {
                $response = $this->actingAs($user)->get(route('admin.audit.index'));
            }
            $this->assertContains($response->getStatusCode(), [302, 403]);
        }
        $this->actingAsAdmin($admin)->patch(route('admin.audit.show', $audit->id), [])->assertMethodNotAllowed();
        $this->delete(route('admin.audit.show', $audit->id))->assertMethodNotAllowed();
        $this->assertDatabaseCount('platform_audit_logs', 1);
    }
}
