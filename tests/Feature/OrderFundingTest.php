<?php

namespace Tests\Feature;

use App\Enums\PosPermission;
use App\Models\Cafe;
use App\Models\User;
use App\Services\Pos\OrderFunding;
use App\Services\Pos\PosShifts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OrderFundingTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_instruction_does_not_reduce_outstanding_and_verified_funding_finalizes_once(): void
    {
        [$cafe, $owner, $cashier, $shift, $order] = $this->fixture();
        $funding = app(OrderFunding::class);
        $cash = $funding->receiveCash($cashier, $cafe, $order, (string) Str::uuid(), 4000, 0);
        self::assertSame(6000, $cash['outstanding_minor']);
        self::assertSame(4000, app(PosShifts::class)->summary(DB::table('pos_sessions')->find($shift))['expectedCashMinor']);

        $instructionId = (string) Str::uuid();
        $instruction = $funding->instruct($owner, $cafe, $order, $instructionId, 'gopay:merchant-1');
        self::assertSame(6000, (int) $instruction->amount_minor);
        self::assertSame(6000, $funding->outstanding($owner, $cafe, $order));

        $posted = $funding->verify($owner, $cafe, $order, $instructionId, (string) Str::uuid(), 'provider-tx-1', 6000, now()->toDateTimeImmutable());
        self::assertSame(0, $posted['outstanding_minor']);
        self::assertNull($posted['exception']);
        self::assertNotNull(DB::table('order_obligations')->where('order_id', $order)->value('finalized_at'));
        self::assertSame(4000, app(PosShifts::class)->summary(DB::table('pos_sessions')->find($shift))['expectedCashMinor']);
    }

    public function test_cash_replay_does_not_double_count_and_cashier_requires_explicit_verification_permission(): void
    {
        [$cafe, $owner, $cashier, $shift, $order] = $this->fixture();
        $funding = app(OrderFunding::class);
        $reference = (string) Str::uuid();
        $funding->receiveCash($cashier, $cafe, $order, $reference, 5000, 0);
        $funding->receiveCash($cashier, $cafe, $order, $reference, 5000, 0);
        self::assertSame(5000, $funding->outstanding($owner, $cafe, $order));

        $instruction = (string) Str::uuid();
        $funding->instruct($owner, $cafe, $order, $instruction, 'gopay:merchant-1');
        try {
            $funding->verify($cashier, $cafe, $order, $instruction, (string) Str::uuid(), 'provider-tx-2', 5000, now()->toDateTimeImmutable());
            self::fail('Cashiers without the explicit permission must not verify merchant payments.');
        } catch (AuthorizationException $exception) {
            self::assertSame('This action is unauthorized.', $exception->getMessage());
        }
        self::assertNotContains('verify_merchant_payment', User::factory()->create(['role' => 'cashier'])->effectivePosPermissions());
    }

    public function test_late_and_overpayment_are_recorded_as_exceptions_and_block_shift_close(): void
    {
        [$cafe, $owner, $cashier, $shift, $order] = $this->fixture();
        $funding = app(OrderFunding::class);
        $instructionId = (string) Str::uuid();
        $funding->instruct($owner, $cafe, $order, $instructionId, 'gopay:merchant-1');
        $instruction = DB::table('order_payment_instructions')->where('reference', $instructionId)->first();
        $funding->verify($owner, $cafe, $order, $instructionId, (string) Str::uuid(), 'provider-late', 10000, now()->addMinutes(20)->toDateTimeImmutable());
        self::assertSame(0, (int) DB::table('order_funding_entries')->where('provider_reference', 'provider-late')->value('applied_minor'));
        self::assertSame('late_payment', DB::table('order_funding_entries')->where('provider_reference', 'provider-late')->value('exception_reason'));

        [$otherCafe, $otherOwner, , , $otherOrder] = $this->fixture();
        $otherInstructionId = (string) Str::uuid();
        $funding->instruct($otherOwner, $otherCafe, $otherOrder, $otherInstructionId, 'gopay:merchant-2');
        $overpayment = $funding->verify($otherOwner, $otherCafe, $otherOrder, $otherInstructionId, (string) Str::uuid(), 'provider-overpay', 12000, now()->toDateTimeImmutable());
        self::assertSame('overpayment', $overpayment['exception']);
        self::assertSame(0, (int) DB::table('order_funding_entries')->where('provider_reference', 'provider-overpay')->value('applied_minor'));

        $this->actingAs($cashier)->expectException(HttpException::class);
        app(PosShifts::class)->close($cashier, $cafe, $shift, '0');
    }

    public function test_unrelated_visitor_order_does_not_block_pos_shift_close(): void
    {
        [$cafe, $owner, $cashier, $shift] = $this->fixture();
        DB::table('orders')->insert($this->orderAttributes($cafe, null, null, 'VIS-UNRELATED'));
        $closed = app(PosShifts::class)->close($cashier, $cafe, $shift, '0');
        self::assertSame('closed', $closed['status']);
    }

    public function test_new_foundation_migration_refuses_rollback_after_financial_history(): void
    {
        [$cafe, $owner, , , $order] = $this->fixture();
        app(OrderFunding::class)->instruct($owner, $cafe, $order, (string) Str::uuid(), 'gopay:merchant-1');
        $migration = require database_path('migrations/2026_12_20_175704_create_order_financial_foundation.php');
        try {
            $migration->down();
            self::fail('Financial history must prevent rollback.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Financial obligations', $exception->getMessage());
        }
    }

    public function test_new_foundation_migration_can_roll_back_and_reapply_before_financial_history(): void
    {
        $tenantMigrations = [
            require database_path('migrations/2026_12_23_081400_add_order_instruction_tenant_constraint.php'),
            require database_path('migrations/2026_12_23_081401_add_subscription_invoice_tenant_constraint.php'),
            require database_path('migrations/2026_12_23_081402_add_order_pos_session_tenant_constraint.php'),
        ];
        foreach (array_reverse($tenantMigrations) as $tenantMigration) {
            $tenantMigration->down();
        }

        $migration = require database_path('migrations/2026_12_20_175704_create_order_financial_foundation.php');
        $migration->down();

        self::assertFalse(Schema::hasTable('order_funding_entries'));
        self::assertFalse(Schema::hasTable('order_payment_instructions'));
        self::assertFalse(Schema::hasTable('order_obligations'));

        $migration->up();

        self::assertTrue(Schema::hasTable('order_obligations'));
        self::assertTrue(Schema::hasTable('order_payment_instructions'));
        self::assertTrue(Schema::hasTable('order_funding_entries'));

        foreach ($tenantMigrations as $tenantMigration) {
            $tenantMigration->up();
        }

        self::assertTrue(Schema::hasIndex('order_funding_entries', ['order_id', 'instruction_id']));
        self::assertTrue(Schema::hasIndex('subscription_invoices', ['subscription_id', 'cafe_id']));
        self::assertTrue(Schema::hasIndex('orders', ['pos_session_id', 'cafe_id']));
    }

    public function test_partial_cash_is_counted_in_drawer_and_qris_is_not(): void
    {
        [$cafe, $owner, $cashier, $shift, $order] = $this->fixture();
        $funding = app(OrderFunding::class);
        $funding->receiveCash($cashier, $cafe, $order, (string) Str::uuid(), 4500, 500);
        $summary = app(PosShifts::class)->summary(DB::table('pos_sessions')->find($shift));

        self::assertSame(4000, $summary['expectedCashMinor'] - $summary['openingMinor']);
        self::assertSame(4000, $summary['cashSalesMinor']);
        self::assertSame(4000, $summary['salesMinor']);
        self::assertSame(0, $summary['transactionCount']);
    }

    public function test_payment_verification_permission_is_explicit_and_cross_tenant_orders_are_rejected(): void
    {
        [$cafe, $owner, $cashier, , $order] = $this->fixture();
        $funding = app(OrderFunding::class);
        $instruction = (string) Str::uuid();
        $funding->instruct($owner, $cafe, $order, $instruction, 'gopay:merchant-1');

        try {
            $funding->verify($cashier, $cafe, $order, $instruction, (string) Str::uuid(), 'provider-denied', 10000, now()->toDateTimeImmutable());
            self::fail('A cashier without explicit permission must not verify a payment.');
        } catch (AuthorizationException $exception) {
            self::assertSame('This action is unauthorized.', $exception->getMessage());
        }

        $otherOwner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        $otherCafe = Cafe::factory()->for($otherOwner, 'owner')->create(['store_code' => 'CF-'.Str::upper(Str::random(8))]);
        try {
            $funding->instruct($otherOwner, $otherCafe, $order, (string) Str::uuid(), 'gopay:merchant-2');
            self::fail('Payment instructions must remain tenant scoped.');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->getStatusCode());
        }

        $cashier->forceFill(['pos_permissions' => [PosPermission::TRANSACTIONS->value, PosPermission::VERIFY_MERCHANT_PAYMENT->value]])->save();
        $verified = $funding->verify($cashier, $cafe, $order, $instruction, (string) Str::uuid(), 'provider-approved', 10000, now()->toDateTimeImmutable());
        self::assertNull($verified['exception']);
    }

    public function test_duplicate_merchant_reference_is_retained_as_an_exception_without_double_posting(): void
    {
        [$cafe, $owner, $cashier, $shift, $firstOrder] = $this->fixture();
        $secondOrder = DB::table('orders')->insertGetId($this->orderAttributes($cafe, $cashier->id, $shift, 'POS-DUP-'.Str::ulid()));
        $funding = app(OrderFunding::class);
        $firstInstruction = (string) Str::uuid();
        $secondInstruction = (string) Str::uuid();
        $funding->instruct($owner, $cafe, $firstOrder, $firstInstruction, 'gopay:merchant-shared');
        $funding->instruct($owner, $cafe, $secondOrder, $secondInstruction, 'gopay:merchant-shared');

        $first = $funding->verify($owner, $cafe, $firstOrder, $firstInstruction, (string) Str::uuid(), 'same-provider-reference', 10000, now()->toDateTimeImmutable());
        $duplicate = $funding->verify($owner, $cafe, $secondOrder, $secondInstruction, (string) Str::uuid(), 'same-provider-reference', 10000, now()->toDateTimeImmutable());

        self::assertNull($first['exception']);
        self::assertSame('duplicate_provider_reference', $duplicate['exception']);
        self::assertSame(0, (int) DB::table('order_funding_entries')->where('order_id', $secondOrder)->sum('applied_minor'));
        self::assertNotNull(DB::table('order_funding_entries')->where('order_id', $secondOrder)->where('provider_reference', 'same-provider-reference')->value('exception_reason'));
    }

    public function test_local_instruction_cancellation_does_not_override_confirmed_pre_expiry_payment_time(): void
    {
        [$cafe, $owner, , , $order] = $this->fixture();
        $funding = app(OrderFunding::class);
        $instructionReference = (string) Str::uuid();
        $funding->instruct($owner, $cafe, $order, $instructionReference, 'gopay:merchant-1');
        $funding->closeInstruction($owner, $cafe, $order, $instructionReference, 'canceled');

        $result = $funding->verify($owner, $cafe, $order, $instructionReference, (string) Str::uuid(), 'provider-paid-before-expiry', 10000, now()->toDateTimeImmutable());

        self::assertNull($result['exception']);
        self::assertSame('verified', DB::table('order_payment_instructions')->where('reference', $instructionReference)->value('status'));
        self::assertSame(10000, $result['outstanding_minor'] + (int) DB::table('order_funding_entries')->where('order_id', $order)->sum('applied_minor'));
    }

    public function test_cashier_pin_change_revokes_stale_funding_session(): void
    {
        [$cafe, $owner, $cashier, , $order] = $this->fixture();
        $instruction = (string) Str::uuid();
        app(OrderFunding::class)->instruct($owner, $cafe, $order, $instruction, 'gopay:merchant-1');
        $cashier->forceFill(['pos_permissions' => [PosPermission::VERIFY_MERCHANT_PAYMENT->value]])->save();
        $staleCashier = $cashier->fresh();
        User::query()->whereKey($cashier->id)->update(['cashier_pin' => Hash::make('changed-pin')]);

        try {
            app(OrderFunding::class)->verify($staleCashier, $cafe, $order, $instruction, (string) Str::uuid(), 'provider-stale-cashier', 10000, now()->toDateTimeImmutable());
            self::fail('A cashier PIN change must invalidate a stale financial session.');
        } catch (HttpException $exception) {
            self::assertSame(401, $exception->getStatusCode());
        }
        self::assertSame(0, DB::table('order_funding_entries')->where('provider_reference', 'provider-stale-cashier')->count());
    }

    public function test_database_constraint_rejects_cross_cafe_order_obligation(): void
    {
        [$cafe, , , , $order] = $this->fixture();
        $otherOwner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        $otherCafe = Cafe::factory()->for($otherOwner, 'owner')->create(['store_code' => 'CF-'.Str::upper(Str::random(8))]);

        try {
            DB::table('order_obligations')->insert([
                'order_id' => $order,
                'cafe_id' => $otherCafe->id,
                'total_minor' => 10000,
                'created_at' => now(),
            ]);
            self::fail('A financial obligation cannot bind an order to another cafe.');
        } catch (QueryException) {
            self::assertFalse(DB::table('order_obligations')->where('order_id', $order)->exists());
        }

        $otherCashier = User::factory()->for($otherCafe, 'cafe')->create(['role' => 'cashier', 'pos_permissions' => ['transactions']]);
        $otherShift = DB::table('pos_sessions')->insertGetId([
            'cafe_id' => $otherCafe->id,
            'cashier_id' => $otherCashier->id,
            'terminal' => 'POS',
            'status' => 'open',
            'opened_at' => now(),
        ]);
        try {
            DB::table('order_obligations')->insert([
                'order_id' => $order,
                'cafe_id' => $cafe->id,
                'pos_session_id' => $otherShift,
                'total_minor' => 10000,
                'created_at' => now(),
            ]);
            self::fail('A financial obligation cannot bind an order to another cafe shift.');
        } catch (QueryException) {
            self::assertFalse(DB::table('order_obligations')->where('order_id', $order)->exists());
        }
    }

    private function fixture(): array
    {
        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['store_code' => 'CF-'.Str::upper(Str::random(8))]);
        $cashier = User::factory()->for($cafe, 'cafe')->create([
            'role' => 'cashier', 'pos_permissions' => ['transactions'],
        ]);
        $shift = DB::table('pos_sessions')->insertGetId([
            'cafe_id' => $cafe->id, 'cashier_id' => $cashier->id, 'terminal' => 'POS', 'status' => 'open', 'opened_at' => now(),
        ]);
        $order = DB::table('orders')->insertGetId($this->orderAttributes($cafe, $cashier->id, $shift, 'POS-FUND-'.Str::ulid()));

        return [$cafe, $owner, $cashier, $shift, $order];
    }

    private function orderAttributes(Cafe $cafe, ?int $cashierId, ?int $shiftId, string $code): array
    {
        return [
            'cafe_id' => $cafe->id, 'cashier_id' => $cashierId, 'pos_session_id' => $shiftId,
            'order_code' => $code, 'order_type' => 'take-away', 'status' => 'pending',
            'subtotal' => '100.00', 'discount_amount' => '0.00', 'tax_amount' => '0.00', 'total_amount' => '100.00',
            'ordered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ];
    }
}
