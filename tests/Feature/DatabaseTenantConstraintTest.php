<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\Subscription;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class DatabaseTenantConstraintTest extends TestCase
{
    use RefreshDatabase;

    public function test_composite_constraints_and_required_indexes_are_installed_with_restrict_actions(): void
    {
        $this->assertCompositeForeignKey('order_funding_entries', ['order_id', 'instruction_id'], 'order_payment_instructions', ['order_id', 'id']);
        $this->assertCompositeForeignKey('subscription_invoices', ['subscription_id', 'cafe_id'], 'subscriptions', ['id', 'cafe_id']);
        $this->assertCompositeForeignKey('orders', ['pos_session_id', 'cafe_id'], 'pos_sessions', ['id', 'cafe_id']);

        self::assertTrue(Schema::hasIndex('order_payment_instructions', ['order_id', 'id'], 'unique'));
        self::assertTrue(Schema::hasIndex('order_funding_entries', ['order_id', 'instruction_id']));
        self::assertTrue(Schema::hasIndex('subscriptions', ['id', 'cafe_id'], 'unique'));
        self::assertTrue(Schema::hasIndex('subscription_invoices', ['subscription_id', 'cafe_id']));
        self::assertTrue(Schema::hasIndex('pos_sessions', ['id', 'cafe_id'], 'unique'));
        self::assertTrue(Schema::hasIndex('orders', ['pos_session_id', 'cafe_id']));
    }

    public function test_funding_instruction_pair_rejects_cross_order_and_preserves_nullable_exception_history(): void
    {
        [$cafe, $owner] = $this->cafeFixture();
        $firstOrder = $this->order($cafe, 'TENANT-FUND-1');
        $secondOrder = $this->order($cafe, 'TENANT-FUND-2');
        $this->obligation($firstOrder, $cafe);
        $this->obligation($secondOrder, $cafe);
        $firstInstruction = $this->instruction($firstOrder);

        $this->fundingEntry($firstOrder, $owner, $firstInstruction, 'merchant_verified', null);
        $this->fundingEntry($secondOrder, $owner, null, 'cash', null);
        $this->fundingEntry($secondOrder, $owner, null, 'reconciliation', null, 'needs_reconciliation');

        try {
            $this->fundingEntry($secondOrder, $owner, $firstInstruction, 'merchant_verified', null);
            self::fail('An instruction owned by another order must be rejected by the database.');
        } catch (QueryException) {
            self::assertDatabaseCount('order_funding_entries', 3);
        }

        try {
            DB::table('order_payment_instructions')->where('id', $firstInstruction)->delete();
            self::fail('A payment instruction referenced by financial history must be retained.');
        } catch (QueryException) {
            self::assertDatabaseHas('order_payment_instructions', ['id' => $firstInstruction]);
        }

        self::assertDatabaseCount('order_funding_entries', 3);
    }

    public function test_invoice_subscription_pair_rejects_cross_cafe_and_retains_invoice_history(): void
    {
        [$firstCafe] = $this->cafeFixture();
        [$secondCafe] = $this->cafeFixture();
        $price = SubscriptionPlanPrice::factory()->create();
        $paidSubscription = Subscription::factory()->create([
            'cafe_id' => $firstCafe->id,
            'subscription_plan_price_id' => $price->id,
            'status' => 'expired',
        ]);
        $unpaidSubscription = Subscription::factory()->create([
            'cafe_id' => $secondCafe->id,
            'subscription_plan_price_id' => $price->id,
            'status' => 'canceled',
        ]);
        $paidInvoice = $this->invoice($firstCafe, $paidSubscription, 'INV-TENANT-PAID', 'paid');
        $unpaidInvoice = $this->invoice($secondCafe, $unpaidSubscription, 'INV-TENANT-UNPAID', 'issued');

        try {
            $this->invoice($secondCafe, $paidSubscription, 'INV-TENANT-CROSS', 'issued');
            self::fail('An invoice must not reference a subscription belonging to another cafe.');
        } catch (QueryException) {
            self::assertDatabaseMissing('subscription_invoices', ['invoice_number' => 'INV-TENANT-CROSS']);
        }

        try {
            DB::table('subscriptions')->where('id', $paidSubscription->id)->delete();
            self::fail('A subscription referenced by invoices must be retained.');
        } catch (QueryException) {
            self::assertDatabaseHas('subscriptions', ['id' => $paidSubscription->id]);
        }

        self::assertDatabaseHas('subscription_invoices', ['id' => $paidInvoice, 'total_amount' => 149000, 'status' => 'paid']);
        self::assertDatabaseHas('subscription_invoices', ['id' => $unpaidInvoice, 'total_amount' => 149000, 'status' => 'issued']);
    }

    public function test_order_session_pair_accepts_visitor_and_closed_session_orders_but_rejects_cross_cafe(): void
    {
        [$firstCafe] = $this->cafeFixture();
        [$secondCafe] = $this->cafeFixture();
        $firstCashier = User::factory()->for($firstCafe, 'cafe')->create(['role' => 'cashier']);
        $secondCashier = User::factory()->for($secondCafe, 'cafe')->create(['role' => 'cashier']);
        $closedShift = $this->shift($firstCafe, $firstCashier, 'closed');
        $otherShift = $this->shift($secondCafe, $secondCashier, 'open');

        $historicalOrder = $this->order($firstCafe, 'TENANT-SHIFT-CLOSED', $closedShift, $firstCashier->id, 'completed');
        $visitorOrder = $this->order($firstCafe, 'TENANT-SHIFT-VISITOR');

        self::assertDatabaseHas('orders', ['id' => $historicalOrder, 'pos_session_id' => $closedShift, 'status' => 'completed']);
        self::assertDatabaseHas('orders', ['id' => $visitorOrder, 'pos_session_id' => null]);

        try {
            $this->order($firstCafe, 'TENANT-SHIFT-CROSS', $otherShift, $firstCashier->id);
            self::fail('An order must not reference another cafe POS session.');
        } catch (QueryException) {
            self::assertDatabaseMissing('orders', ['order_code' => 'TENANT-SHIFT-CROSS']);
        }

        try {
            DB::table('pos_sessions')->where('id', $closedShift)->delete();
            self::fail('A POS session referenced by an order must be retained.');
        } catch (QueryException) {
            self::assertDatabaseHas('pos_sessions', ['id' => $closedShift, 'status' => 'closed']);
        }
    }

    public function test_constraint_migrations_can_roll_back_and_reapply_without_changing_existing_rows(): void
    {
        $connection = 'tenant_constraint_roundtrip';
        $databasePath = tempnam(sys_get_temp_dir(), 'cafefinder-tenant-constraints-');
        if ($databasePath === false) {
            throw new RuntimeException('Could not create an isolated SQLite database file.');
        }
        $previousConnection = (string) config('database.default');
        config([
            'database.default' => $connection,
            "database.connections.{$connection}" => [
                'driver' => 'sqlite',
                'database' => $databasePath,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge($connection);

        try {
            $exitCode = Artisan::call('migrate:fresh', ['--database' => $connection, '--force' => true, '--no-interaction' => true]);
            self::assertSame(0, $exitCode, Artisan::output());

            [$cafe, $owner] = $this->cafeFixture();
            $cashier = User::factory()->for($cafe, 'cafe')->create(['role' => 'cashier']);
            $closedSession = $this->shift($cafe, $cashier, 'closed');
            $posOrder = $this->order($cafe, 'TENANT-ROUNDTRIP-POS', $closedSession, $cashier->id, 'completed');
            $visitorOrder = $this->order($cafe, 'TENANT-ROUNDTRIP-VISITOR');
            $this->obligation($posOrder, $cafe);
            $this->obligation($visitorOrder, $cafe);
            $instruction = $this->instruction($posOrder);
            $this->fundingEntry($posOrder, $owner, $instruction, 'merchant_verified', null);
            $this->fundingEntry($visitorOrder, $owner, null, 'cash', null);

            $price = SubscriptionPlanPrice::factory()->create();
            $paidSubscription = Subscription::factory()->create([
                'cafe_id' => $cafe->id,
                'subscription_plan_price_id' => $price->id,
                'status' => 'expired',
            ]);
            $otherCafe = $this->cafeFixture()[0];
            $unpaidSubscription = Subscription::factory()->create([
                'cafe_id' => $otherCafe->id,
                'subscription_plan_price_id' => $price->id,
                'status' => 'canceled',
            ]);
            $paidInvoice = $this->invoice($cafe, $paidSubscription, 'INV-ROUNDTRIP-PAID', 'paid');
            $unpaidInvoice = $this->invoice($otherCafe, $unpaidSubscription, 'INV-ROUNDTRIP-UNPAID', 'issued');
            $snapshot = [
                'orders' => DB::table('orders')->whereIn('id', [$posOrder, $visitorOrder])->orderBy('id')->get()->all(),
                'session' => DB::table('pos_sessions')->where('id', $closedSession)->first(),
                'obligations' => DB::table('order_obligations')->whereIn('order_id', [$posOrder, $visitorOrder])->orderBy('order_id')->get()->all(),
                'instruction' => DB::table('order_payment_instructions')->where('id', $instruction)->first(),
                'entries' => DB::table('order_funding_entries')->whereIn('order_id', [$posOrder, $visitorOrder])->orderBy('id')->get()->all(),
                'invoices' => DB::table('subscription_invoices')->whereIn('id', [$paidInvoice, $unpaidInvoice])->orderBy('id')->get()->all(),
                'subscriptions' => DB::table('subscriptions')->whereIn('id', [$paidSubscription->id, $unpaidSubscription->id])->orderBy('id')->get()->all(),
            ];

            $migrations = [
                require database_path('migrations/2026_12_23_081400_add_order_instruction_tenant_constraint.php'),
                require database_path('migrations/2026_12_23_081401_add_subscription_invoice_tenant_constraint.php'),
                require database_path('migrations/2026_12_23_081402_add_order_pos_session_tenant_constraint.php'),
            ];
            foreach (array_reverse($migrations) as $migration) {
                $migration->down();
            }
            foreach ($migrations as $migration) {
                $migration->up();
            }

            self::assertEquals($snapshot['orders'], DB::table('orders')->whereIn('id', [$posOrder, $visitorOrder])->orderBy('id')->get()->all());
            self::assertEquals($snapshot['session'], DB::table('pos_sessions')->where('id', $closedSession)->first());
            self::assertEquals($snapshot['obligations'], DB::table('order_obligations')->whereIn('order_id', [$posOrder, $visitorOrder])->orderBy('order_id')->get()->all());
            self::assertEquals($snapshot['instruction'], DB::table('order_payment_instructions')->where('id', $instruction)->first());
            self::assertEquals($snapshot['entries'], DB::table('order_funding_entries')->whereIn('order_id', [$posOrder, $visitorOrder])->orderBy('id')->get()->all());
            self::assertEquals($snapshot['invoices'], DB::table('subscription_invoices')->whereIn('id', [$paidInvoice, $unpaidInvoice])->orderBy('id')->get()->all());
            self::assertEquals($snapshot['subscriptions'], DB::table('subscriptions')->whereIn('id', [$paidSubscription->id, $unpaidSubscription->id])->orderBy('id')->get()->all());
        } finally {
            DB::disconnect($connection);
            DB::purge($connection);
            config(['database.default' => $previousConnection]);
            if (is_file($databasePath) && ! unlink($databasePath)) {
                throw new RuntimeException('Could not remove the isolated SQLite database file.');
            }
        }
    }

    public function test_funding_preflight_blocks_cross_order_history_before_schema_mutation(): void
    {
        $this->withLegacyConnection(function (): void {
            Schema::create('order_obligations', function ($table): void {
                $table->unsignedBigInteger('order_id')->primary();
            });
            Schema::create('order_payment_instructions', function ($table): void {
                $table->id();
                $table->unsignedBigInteger('order_id');
                $table->foreign('order_id')->references('order_id')->on('order_obligations')->restrictOnDelete();
            });
            Schema::create('order_funding_entries', function ($table): void {
                $table->id();
                $table->unsignedBigInteger('order_id');
                $table->foreignId('instruction_id')->nullable()->constrained('order_payment_instructions')->restrictOnDelete();
                $table->foreign('order_id')->references('order_id')->on('order_obligations')->restrictOnDelete();
            });
            DB::table('order_obligations')->insert([['order_id' => 1], ['order_id' => 2]]);
            DB::table('order_payment_instructions')->insert(['id' => 10, 'order_id' => 1]);
            DB::table('order_funding_entries')->insert(['id' => 20, 'order_id' => 2, 'instruction_id' => 10]);

            try {
                (require database_path('migrations/2026_12_23_081400_add_order_instruction_tenant_constraint.php'))->up();
                self::fail('Invalid cross-order history must block the migration preflight.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('missing or cross-order instructions', $exception->getMessage());
                self::assertStringContainsString('20', $exception->getMessage());
            }

            self::assertDatabaseCount('order_funding_entries', 1);
            self::assertFalse(Schema::hasIndex('order_payment_instructions', ['order_id', 'id'], 'unique'));
            self::assertFalse(Schema::hasIndex('order_funding_entries', ['order_id', 'instruction_id']));
            self::assertCount(2, Schema::getForeignKeys('order_funding_entries'));
        });
    }

    public function test_invoice_preflight_blocks_cross_cafe_history_before_schema_mutation(): void
    {
        $this->withLegacyConnection(function (): void {
            Schema::create('cafes', function ($table): void {
                $table->id();
            });
            Schema::create('subscriptions', function ($table): void {
                $table->id();
                $table->foreignId('cafe_id')->constrained()->restrictOnDelete();
            });
            Schema::create('subscription_invoices', function ($table): void {
                $table->id();
                $table->foreignId('cafe_id')->constrained()->restrictOnDelete();
                $table->foreignId('subscription_id')->constrained()->restrictOnDelete();
            });
            DB::table('cafes')->insert([['id' => 1], ['id' => 2]]);
            DB::table('subscriptions')->insert(['id' => 10, 'cafe_id' => 1]);
            DB::table('subscription_invoices')->insert(['id' => 20, 'cafe_id' => 2, 'subscription_id' => 10]);

            try {
                (require database_path('migrations/2026_12_23_081401_add_subscription_invoice_tenant_constraint.php'))->up();
                self::fail('Invalid cross-cafe invoice history must block the migration preflight.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('cross-cafe subscriptions', $exception->getMessage());
                self::assertStringContainsString('20', $exception->getMessage());
            }

            self::assertDatabaseCount('subscription_invoices', 1);
            self::assertFalse(Schema::hasIndex('subscriptions', ['id', 'cafe_id'], 'unique'));
            self::assertFalse(Schema::hasIndex('subscription_invoices', ['subscription_id', 'cafe_id']));
        });
    }

    public function test_pos_preflight_blocks_cross_cafe_session_history_before_schema_mutation(): void
    {
        $this->withLegacyConnection(function (): void {
            Schema::create('cafes', function ($table): void {
                $table->id();
            });
            Schema::create('pos_sessions', function ($table): void {
                $table->id();
                $table->foreignId('cafe_id')->constrained()->restrictOnDelete();
                $table->unique(['id', 'cafe_id']);
            });
            Schema::create('orders', function ($table): void {
                $table->id();
                $table->foreignId('cafe_id')->constrained()->cascadeOnDelete();
                $table->foreignId('pos_session_id')->nullable()->constrained()->nullOnDelete();
            });
            DB::table('cafes')->insert([['id' => 1], ['id' => 2]]);
            DB::table('pos_sessions')->insert(['id' => 10, 'cafe_id' => 1]);
            DB::table('orders')->insert(['id' => 20, 'cafe_id' => 2, 'pos_session_id' => 10]);

            try {
                (require database_path('migrations/2026_12_23_081402_add_order_pos_session_tenant_constraint.php'))->up();
                self::fail('Invalid cross-cafe order/session history must block the migration preflight.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('cross-cafe POS sessions', $exception->getMessage());
                self::assertStringContainsString('20', $exception->getMessage());
            }

            self::assertDatabaseCount('orders', 1);
            self::assertFalse(Schema::hasIndex('orders', ['pos_session_id', 'cafe_id']));
            self::assertCount(2, Schema::getForeignKeys('orders'));
        });
    }

    private function withLegacyConnection(Closure $callback): void
    {
        $previousConnection = (string) config('database.default');
        $connection = 'tenant_constraint_preflight';
        config([
            'database.default' => $connection,
            "database.connections.{$connection}" => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge($connection);

        try {
            $callback();
        } finally {
            DB::disconnect($connection);
            DB::purge($connection);
            config(['database.default' => $previousConnection]);
        }
    }

    private function assertCompositeForeignKey(string $table, array $columns, string $parent, array $parentColumns): void
    {
        $foreignKey = collect(Schema::getForeignKeys($table))->firstWhere('columns', $columns);
        self::assertNotNull($foreignKey);
        self::assertSame($parent, $foreignKey['foreign_table']);
        self::assertSame($parentColumns, $foreignKey['foreign_columns']);
        self::assertSame('restrict', $foreignKey['on_delete']);
        self::assertSame('restrict', $foreignKey['on_update']);
    }

    private function cafeFixture(): array
    {
        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();

        return [$cafe, $owner];
    }

    private function order(Cafe $cafe, string $code, ?int $sessionId = null, ?int $cashierId = null, string $status = 'pending'): int
    {
        return (int) DB::table('orders')->insertGetId([
            'cafe_id' => $cafe->id,
            'cashier_id' => $cashierId,
            'pos_session_id' => $sessionId,
            'order_code' => $code,
            'order_type' => 'take-away',
            'status' => $status,
            'subtotal' => '1490.00',
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'total_amount' => '1490.00',
            'ordered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function obligation(int $orderId, Cafe $cafe): void
    {
        DB::table('order_obligations')->insert([
            'order_id' => $orderId,
            'cafe_id' => $cafe->id,
            'total_minor' => 149000,
            'created_at' => now(),
        ]);
    }

    private function instruction(int $orderId): int
    {
        return (int) DB::table('order_payment_instructions')->insertGetId([
            'order_id' => $orderId,
            'reference' => (string) Str::uuid(),
            'merchant_namespace' => 'synthetic:merchant',
            'amount_minor' => 149000,
            'status' => 'pending',
            'created_at' => now(),
            'expires_at' => now()->addMinutes(15),
        ]);
    }

    private function fundingEntry(int $orderId, User $actor, ?int $instructionId, string $source, ?string $exception): void
    {
        DB::table('order_funding_entries')->insert([
            'order_id' => $orderId,
            'instruction_id' => $instructionId,
            'actor_id' => $actor->id,
            'reference' => (string) Str::uuid(),
            'source' => $source,
            'observed_minor' => $source === 'cash' ? 149000 : 0,
            'applied_minor' => 0,
            'cash_change_minor' => 0,
            'drawer_delta_minor' => 0,
            'exception_reason' => $exception,
            'created_at' => now(),
        ]);
    }

    private function invoice(Cafe $cafe, Subscription $subscription, string $number, string $status): int
    {
        return (int) DB::table('subscription_invoices')->insertGetId([
            'cafe_id' => $cafe->id,
            'subscription_id' => $subscription->id,
            'subscription_plan_price_id' => $subscription->subscription_plan_price_id,
            'invoice_number' => $number,
            'idempotency_key' => $number,
            'cycle_key' => $number,
            'purpose' => 'renewal',
            'status' => $status,
            'plan_slug_snapshot' => 'starter',
            'plan_name_snapshot' => 'Starter',
            'price_version_snapshot' => 1,
            'billing_interval' => 'monthly',
            'currency' => 'IDR',
            'subtotal_amount' => 149000,
            'tax_rate_basis_points' => 0,
            'tax_amount' => 0,
            'total_amount' => 149000,
            'issued_at' => now(),
            'expires_at' => now()->addDay(),
            'paid_at' => $status === 'paid' ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function shift(Cafe $cafe, User $cashier, string $status): int
    {
        return (int) DB::table('pos_sessions')->insertGetId([
            'cafe_id' => $cafe->id,
            'cashier_id' => $cashier->id,
            'terminal' => 'TEST',
            'status' => $status,
            'opened_at' => now()->subHour(),
            'closed_at' => $status === 'closed' ? now() : null,
            'opening_float' => '0.00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
