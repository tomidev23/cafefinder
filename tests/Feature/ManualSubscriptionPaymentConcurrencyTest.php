<?php

namespace Tests\Feature;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Models\Cafe;
use App\Models\ManualSubscriptionPaymentSubmission;
use App\Models\PlatformSubscriptionReceivingAccount;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\ManualSubscriptionPayments;
use App\Services\SubscriptionInvoiceEngine;
use App\Services\SubscriptionPaymentApplication;
use Carbon\Carbon;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ManualSubscriptionPaymentConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mariadb') {
            $this->markTestSkipped('This test requires the isolated MariaDB runtime and independent database connections.');
        }

        config([
            'subscription_billing.enabled' => true,
            'subscription_billing.manual_payments_enabled' => true,
            'subscription_billing.tax_rate_basis_points' => 0,
        ]);
        Artisan::call('migrate:fresh', ['--force' => true, '--no-interaction' => true]);
        Carbon::setTestNow(now()->subMinute());
        try {
            $this->seed(SubscriptionPlanCatalogSeeder::class);
        } finally {
            Carbon::setTestNow();
        }
        Storage::fake('subscription-payments');
    }

    public function test_two_administrators_cannot_apply_one_submission_twice(): void
    {
        [$submission, $adminA, $adminB] = $this->pendingSubmission();
        $results = $this->runWorkers([
            $this->approvalWorker($submission, $adminA, 'M2-SAME-SUBMISSION-01'),
            $this->approvalWorker($submission, $adminB, 'M2-SAME-SUBMISSION-01'),
        ]);

        $this->assertSame(['approved', 'conflict'], $this->sortedOutcomes($results));
        $this->assertSame('approved', $submission->fresh()->status);
        $this->assertSame(1, SubscriptionPayment::query()->where('provider_transaction_id', 'M2-SAME-SUBMISSION-01')->count());
        $this->assertSame(1, $submission->payment->fresh()->application_status === SubscriptionPaymentApplicationStatus::APPLIED ? 1 : 0);
        $this->assertSame(1, DB::table('platform_audit_logs')->where('action', 'manual_subscription.payment.approved')->where('target_id', (string) $submission->id)->count());
    }

    public function test_same_bank_transaction_reference_can_be_claimed_by_only_one_submission(): void
    {
        [$submissionA, $adminA] = $this->pendingSubmission();
        [$submissionB, $adminB] = $this->pendingSubmission();
        $results = $this->runWorkers([
            $this->approvalWorker($submissionA, $adminA, 'M2-DUPLICATE-BANK-REF'),
            $this->approvalWorker($submissionB, $adminB, 'm2-duplicate-bank-ref'),
        ]);

        $this->assertSame(['approved', 'conflict'], $this->sortedOutcomes($results));
        $this->assertSame(1, ManualSubscriptionPaymentSubmission::query()->where('bank_transaction_reference', 'M2-DUPLICATE-BANK-REF')->count());
        $this->assertSame(1, SubscriptionPayment::query()->where('provider_transaction_id', 'M2-DUPLICATE-BANK-REF')->count());
        $this->assertSame(1, ManualSubscriptionPaymentSubmission::query()->where('status', 'approved')->count());
        $this->assertSame(1, DB::table('platform_audit_logs')->where('action', 'manual_subscription.payment.approved')->count());
    }

    public function test_approval_racing_with_rejection_commits_one_consistent_decision(): void
    {
        [$submission, $adminA, $adminB] = $this->pendingSubmission();
        $results = $this->runWorkers([
            $this->approvalWorker($submission, $adminA, 'M2-APPROVE-REJECT-RACE'),
            $this->rejectionWorker($submission, $adminB),
        ]);

        $committedDecisions = count(array_filter($results, static fn (array $result): bool => in_array($result['outcome'], ['approved', 'rejection_committed'], true)));
        $this->assertSame(1, $committedDecisions);
        $submission->refresh();
        $payment = $submission->payment()->firstOrFail();
        $decisionAudits = DB::table('platform_audit_logs')->whereIn('action', [
            'manual_subscription.payment.approved', 'manual_subscription.payment.rejected',
        ])->where('target_id', (string) $submission->id)->count();
        $this->assertSame(1, $decisionAudits);
        $this->assertContains($submission->status, ['approved', 'rejected']);
        $this->assertSame($submission->status === 'approved' ? SubscriptionPaymentStatus::SUCCESSFUL : SubscriptionPaymentStatus::FAILED, $payment->status);
        $this->assertSame($submission->status === 'approved' ? SubscriptionPaymentApplicationStatus::APPLIED : SubscriptionPaymentApplicationStatus::PENDING, $payment->application_status);
    }

    public function test_two_connections_applying_one_verified_payment_activate_and_audit_once(): void
    {
        [$submission, $admin] = $this->pendingSubmission();
        app(ManualSubscriptionPayments::class)->approve(
            $admin,
            $submission,
            'Synthetic bank evidence independently verified',
            'M2-FUTURE-APPLICATION-01',
            true,
            app(SubscriptionPaymentApplication::class),
        );
        $payment = $submission->payment()->firstOrFail();
        $results = $this->runWorkers([
            $this->applicationWorker($payment),
            $this->applicationWorker($payment),
        ]);

        $this->assertCount(2, $results);
        $this->assertSame(['applied', 'applied'], $this->sortedOutcomes($results));
        $this->assertSame(SubscriptionPaymentApplicationStatus::APPLIED, $payment->fresh()->application_status);
        $this->assertSame(1, DB::table('platform_audit_logs')->where('action', 'subscription.payment.verified_and_applied')->count());
    }

    public function test_receiving_account_deactivation_racing_with_instruction_issuance_fails_closed(): void
    {
        [$owner, $invoice, $cafe] = $this->invoice();
        $account = $this->account();
        $paths = $this->barrierPaths(1);
        $worker = $this->process($this->submissionWorkerCode(), [
            'CF_M2_READY' => $paths['ready'][0],
            'CF_M2_GO' => $paths['go'],
            'CF_M2_RESULT' => $paths['results'][0],
            'CF_M2_OWNER' => (string) $owner->id,
            'CF_M2_INVOICE' => (string) $invoice->id,
            'CF_M2_ACCOUNT' => (string) $account->id,
        ]);
        $connection = DB::connection();
        $connection->beginTransaction();
        PlatformSubscriptionReceivingAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

        try {
            $worker->start();
            $this->awaitReady($worker, $paths['ready'][0]);
            $lockedAccount = PlatformSubscriptionReceivingAccount::query()->findOrFail($account->id);
            $lockedAccount->forceFill(['is_active' => false])->save();
            file_put_contents($paths['go'], 'go', LOCK_EX);
            usleep(150000);
            $connection->commit();
            $worker->wait();

            $result = $this->readWorkerResult($paths['results'][0]);
            $this->assertSame('rejected', $result['outcome']);
            $this->assertSame(0, ManualSubscriptionPaymentSubmission::query()->where('subscription_invoice_id', $invoice->id)->count());
            $this->assertSame(0, SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)->count());
            $this->assertFalse($account->fresh()->is_active);
            $this->assertSame($cafe->id, $invoice->fresh()->cafe_id);
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            $this->cleanBarrier($paths);
        }
    }

    public function test_additive_migration_can_roll_back_and_reapply_when_empty(): void
    {
        $migration = require database_path('migrations/2026_12_31_090000_create_platform_subscription_receiving_accounts_table.php');
        $migration->down();

        $this->assertFalse(Schema::hasTable('platform_subscription_receiving_accounts'));
        $this->assertFalse(Schema::hasTable('manual_subscription_payment_submissions'));

        $migration->up();

        $this->assertTrue(Schema::hasTable('platform_subscription_receiving_accounts'));
        $this->assertTrue(Schema::hasTable('manual_subscription_payment_submissions'));
    }

    public function test_additive_migration_refuses_rollback_after_payment_records_exist(): void
    {
        $account = $this->account();
        $migration = require database_path('migrations/2026_12_31_090000_create_platform_subscription_receiving_accounts_table.php');

        try {
            $migration->down();
            $this->fail('Financial records must prevent destructive migration rollback.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Manual subscription payment history exists; retain financial records before rollback.', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasTable('platform_subscription_receiving_accounts'));
        $this->assertTrue(Schema::hasTable('manual_subscription_payment_submissions'));
        $this->assertDatabaseHas('platform_subscription_receiving_accounts', ['id' => $account->id]);
    }

    /** @return array{0:ManualSubscriptionPaymentSubmission,1:User,2:User} */
    private function pendingSubmission(): array
    {
        [$owner, $invoice] = $this->invoice();
        $account = $this->account();
        $response = app(ManualSubscriptionPayments::class)->submit(
            $owner,
            (int) $invoice->id,
            (int) $account->id,
            'SYNTHETIC-TRANSFER-'.str()->random(10),
            now()->toDateString(),
            (int) $invoice->total_amount,
            UploadedFile::fake()->create('proof.pdf', 2, 'application/pdf'),
        );

        return [$response, User::factory()->create(['role' => 'admin']), User::factory()->create(['role' => 'admin'])];
    }

    /** @return array{0:User,1:SubscriptionInvoice,2:Cafe} */
    private function invoice(): array
    {
        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now()]);
        $cafe = Cafe::factory()->create(['owner_id' => $owner->id, 'verification_status' => 'approved', 'suspended_at' => null, 'archived_at' => null]);
        $invoice = app(SubscriptionInvoiceEngine::class)->issue($owner, 'starter', BillingInterval::MONTHLY, 'm2-concurrency-'.str()->random(20));

        return [$owner, $invoice, $cafe];
    }

    private function account(): PlatformSubscriptionReceivingAccount
    {
        return app(ManualSubscriptionPayments::class)->createAccount(User::factory()->create(['role' => 'admin']), [
            'bank_name' => 'Synthetic Bank', 'account_number' => '900000001234', 'account_holder_name' => 'Test Receiver',
            'instructions' => 'Synthetic test transfer only.', 'is_active' => true,
        ], 'Synthetic concurrency test account');
    }

    /** @return array{code:string, env:array<string, string>} */
    private function approvalWorker(ManualSubscriptionPaymentSubmission $submission, User $admin, string $reference): array
    {
        return [
            'code' => $this->approvalWorkerCode(),
            'env' => [
                'CF_M2_SUBMISSION' => (string) $submission->id,
                'CF_M2_ADMIN' => (string) $admin->id,
                'CF_M2_REFERENCE' => $reference,
            ],
        ];
    }

    private function rejectionWorker(ManualSubscriptionPaymentSubmission $submission, User $admin): array
    {
        return [
            'code' => <<<'PHP'
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
file_put_contents((string) getenv('CF_M2_READY'), 'ready', LOCK_EX);
while (! is_file((string) getenv('CF_M2_GO'))) { usleep(10000); }
try {
    app(App\Services\ManualSubscriptionPayments::class)->reject(
        App\Models\User::query()->findOrFail((int) getenv('CF_M2_ADMIN')),
        App\Models\ManualSubscriptionPaymentSubmission::query()->findOrFail((int) getenv('CF_M2_SUBMISSION')),
        'Synthetic rejection race reason',
    );
    $outcome = 'rejection_committed';
} catch (Illuminate\Validation\ValidationException) { $outcome = 'conflict'; }
file_put_contents((string) getenv('CF_M2_RESULT'), json_encode(['outcome' => $outcome], JSON_THROW_ON_ERROR), LOCK_EX);
PHP,
            'env' => [
                'CF_M2_SUBMISSION' => (string) $submission->id,
                'CF_M2_ADMIN' => (string) $admin->id,
            ],
        ];
    }

    private function applicationWorker(SubscriptionPayment $payment): array
    {
        return [
            'code' => <<<'PHP'
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
file_put_contents((string) getenv('CF_M2_READY'), 'ready', LOCK_EX);
while (! is_file((string) getenv('CF_M2_GO'))) { usleep(10000); }
$payment = App\Models\SubscriptionPayment::query()->findOrFail((int) getenv('CF_M2_PAYMENT'));
$applied = app(App\Services\SubscriptionPaymentApplication::class)->apply((int) $payment->id, [
    'order_id' => $payment->provider_order_id,
    'transaction_status' => 'settlement',
    'status_code' => '200',
    'currency' => $payment->provider_currency,
    'payment_type' => 'manual_bank_transfer',
    'transaction_id' => $payment->provider_transaction_id,
    'settlement_time' => $payment->verified_at->utc()->toISOString(),
    'gross_amount' => number_format($payment->amount, 2, '.', ''),
]);
$outcome = $applied ? 'applied' : 'deferred';
file_put_contents((string) getenv('CF_M2_RESULT'), json_encode(['outcome' => $outcome], JSON_THROW_ON_ERROR), LOCK_EX);
PHP,
            'env' => ['CF_M2_PAYMENT' => (string) $payment->id],
        ];
    }

    private function submissionWorkerCode(): string
    {
        return <<<'PHP'
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
file_put_contents((string) getenv('CF_M2_READY'), 'ready', LOCK_EX);
while (! is_file((string) getenv('CF_M2_GO'))) { usleep(10000); }
try {
    app(App\Services\ManualSubscriptionPayments::class)->submit(
        App\Models\User::query()->findOrFail((int) getenv('CF_M2_OWNER')),
        (int) getenv('CF_M2_INVOICE'),
        (int) getenv('CF_M2_ACCOUNT'),
        'SYNTH-RACE-ISSUE-01',
        now()->toDateString(),
        (int) App\Models\SubscriptionInvoice::query()->findOrFail((int) getenv('CF_M2_INVOICE'))->total_amount,
        Illuminate\Http\UploadedFile::fake()->create('proof.pdf', 2, 'application/pdf'),
    );
    $result = ['outcome' => 'submitted'];
} catch (Throwable $exception) {
    $result = ['outcome' => 'rejected', 'exception' => get_class($exception)];
}
file_put_contents((string) getenv('CF_M2_RESULT'), json_encode($result, JSON_THROW_ON_ERROR), LOCK_EX);
PHP;
    }

    private function approvalWorkerCode(): string
    {
        return <<<'PHP'
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
file_put_contents((string) getenv('CF_M2_READY'), 'ready', LOCK_EX);
while (! is_file((string) getenv('CF_M2_GO'))) { usleep(10000); }
try {
    app(App\Services\ManualSubscriptionPayments::class)->approve(
        App\Models\User::query()->findOrFail((int) getenv('CF_M2_ADMIN')),
        App\Models\ManualSubscriptionPaymentSubmission::query()->findOrFail((int) getenv('CF_M2_SUBMISSION')),
        'Synthetic independently checked bank transaction',
        (string) getenv('CF_M2_REFERENCE'),
        true,
        app(App\Services\SubscriptionPaymentApplication::class),
    );
    $outcome = 'approved';
} catch (Illuminate\Validation\ValidationException $exception) {
    $outcome = 'conflict';
} catch (Throwable $exception) {
    $outcome = 'error';
}
file_put_contents((string) getenv('CF_M2_RESULT'), json_encode(['outcome' => $outcome], JSON_THROW_ON_ERROR), LOCK_EX);
PHP;
    }

    /** @param list<array{code:string,env:array<string,string>}> $workers
     * @return list<array{outcome:string}>
     */
    private function runWorkers(array $workers): array
    {
        $paths = $this->barrierPaths(count($workers));
        $processes = [];
        foreach ($workers as $index => $worker) {
            $processes[] = $this->process($worker['code'], [
                ...$worker['env'],
                'CF_M2_READY' => $paths['ready'][$index],
                'CF_M2_GO' => $paths['go'],
                'CF_M2_RESULT' => $paths['results'][$index],
            ]);
        }

        try {
            foreach ($processes as $process) {
                $process->start();
            }
            foreach ($processes as $index => $process) {
                $this->awaitReady($process, $paths['ready'][$index]);
            }
            file_put_contents($paths['go'], 'go', LOCK_EX);
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), 'An isolated MariaDB worker failed; only its exit code is captured.');
            }

            return array_map(fn (string $path): array => $this->readWorkerResult($path), $paths['results']);
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            $this->cleanBarrier($paths);
        }
    }

    private function process(string $code, array $extraEnvironment): Process
    {
        $environment = [
            'APP_ENV' => 'testing',
            'SUBSCRIPTION_MANUAL_PAYMENTS_ENABLED' => 'true',
            'SUBSCRIPTION_MANUAL_PERIOD_APPLICATION_ENABLED' => 'true',
            ...array_map(static fn ($value): string => (string) $value, $extraEnvironment),
        ];

        return new Process([PHP_BINARY, '-r', $code], base_path(), $environment, timeout: 30);
    }

    /** @return array{ready:list<string>,results:list<string>,go:string} */
    private function barrierPaths(int $count): array
    {
        $token = bin2hex(random_bytes(8));

        return [
            'ready' => array_map(static fn (int $index): string => sys_get_temp_dir()."/m2-ready-$token-$index", range(0, $count - 1)),
            'results' => array_map(static fn (int $index): string => sys_get_temp_dir()."/m2-result-$token-$index", range(0, $count - 1)),
            'go' => sys_get_temp_dir()."/m2-go-$token",
        ];
    }

    private function awaitReady(Process $process, string $readyPath): void
    {
        $deadline = microtime(true) + 15;
        while (! is_file($readyPath) && microtime(true) < $deadline && $process->isRunning()) {
            usleep(10000);
        }
        $this->assertFileExists($readyPath, 'A synthetic child process did not reach the race barrier.');
    }

    /** @return array{outcome:string} */
    private function readWorkerResult(string $path): array
    {
        $this->assertFileExists($path, 'A synthetic child process did not write a sanitized result.');
        $result = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('outcome', $result);

        return ['outcome' => (string) $result['outcome']];
    }

    /** @param list<array{outcome:string}> $results
     * @return list<string>
     */
    private function sortedOutcomes(array $results): array
    {
        $outcomes = array_column($results, 'outcome');
        sort($outcomes);

        return $outcomes;
    }

    /** @param array{ready:list<string>,results:list<string>,go:string} $paths */
    private function cleanBarrier(array $paths): void
    {
        foreach ([...$paths['ready'], ...$paths['results'], $paths['go']] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
