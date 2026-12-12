<?php

namespace Tests\Feature;

use App\Models\AdminTwoFactorCredential;
use App\Models\User;
use App\Services\AdminTwoFactor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\IsolatedConcurrencyDatabase;
use Tests\TestCase;
use Throwable;

class AdminTwoFactorConcurrencyTest extends TestCase
{
    use IsolatedConcurrencyDatabase;

    public function test_same_totp_counter_cannot_authenticate_two_concurrent_challenges(): void
    {
        $this->requireMariaDb();
        $admin = User::factory()->create(['role' => 'admin']);
        $credential = $this->credential($admin);
        $code = app('pragmarx.google2fa')->getCurrentOtp($credential->secret);
        $authenticate = fn (): int => $this->pendingChallenge($admin, ['authenticator_code' => $code]);

        $statuses = $this->race($authenticate, $authenticate);

        sort($statuses);
        $this->assertSame([302, 422], $statuses);
        $this->assertSame(1, DB::table('admin_two_factor_credentials')->where('user_id', $admin->id)->whereNotNull('last_used_counter')->count());
        $this->assertSame(0, DB::table('platform_audit_logs')->where('action', 'admin.two_factor.authenticated')->count());
    }

    public function test_same_recovery_code_cannot_be_consumed_by_two_concurrent_challenges(): void
    {
        $this->requireMariaDb();
        $admin = User::factory()->create(['role' => 'admin']);
        $plainCode = 'A1B2-C3D4-E5F6-7890';
        $this->credential($admin, [Hash::make(str_replace('-', '', $plainCode))]);
        $authenticate = fn (): int => $this->pendingChallenge($admin, ['recovery_code' => $plainCode]);

        $statuses = $this->race($authenticate, $authenticate);

        sort($statuses);
        $this->assertSame([302, 422], $statuses);
        $this->assertSame([], AdminTwoFactorCredential::query()->where('user_id', $admin->id)->firstOrFail()->recovery_code_hashes['codes']);
    }

    private function pendingChallenge(User $admin, array $payload): int
    {
        return $this->actingAs($admin)->withSession([
            AdminTwoFactor::PENDING_KEY => true,
            AdminTwoFactor::PENDING_EXPIRES_KEY => now()->addMinutes(5)->timestamp,
        ])->postJson(route('admin.two-factor.verify'), $payload)->status();
    }

    /** @param list<string> $recoveryHashes */
    private function credential(User $admin, array $recoveryHashes = []): AdminTwoFactorCredential
    {
        return AdminTwoFactorCredential::query()->create([
            'user_id' => $admin->id,
            'secret' => 'JBSWY3DPEHPK3PXP',
            'confirmed_at' => now()->subMinute(),
            'last_used_counter' => null,
            'recovery_code_hashes' => app(AdminTwoFactor::class)->recoveryCredentialData($recoveryHashes),
        ]);
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }
    }

    /** @return array{int, int} */
    private function race(callable $first, callable $second): array
    {
        DB::disconnect();
        $paths = [tempnam(sys_get_temp_dir(), 'admin-2fa-race-'), tempnam(sys_get_temp_dir(), 'admin-2fa-race-')];
        $children = [];

        foreach ([$first, $second] as $index => $operation) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::disconnect();
                try {
                    usleep(50000);
                    file_put_contents($paths[$index], (string) $operation());
                } catch (Throwable $exception) {
                    file_put_contents($paths[$index], $exception::class.': '.$exception->getMessage());
                }
                exit(0);
            }
            $children[] = $pid;
        }

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        DB::disconnect();
        $results = array_map('file_get_contents', $paths);
        foreach ($paths as $path) {
            unlink($path);
        }
        $this->assertTrue(ctype_digit($results[0]), $results[0]);
        $this->assertTrue(ctype_digit($results[1]), $results[1]);

        return [(int) $results[0], (int) $results[1]];
    }
}
