<?php

namespace Tests\Feature;

use App\Models\PlatformSubscriptionReceivingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminReceivingAccountSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_password_confirmation_does_not_replay_receiving_account_post_and_explains_resubmission(): void
    {
        config([
            'subscription_billing.enabled' => false,
            'subscription_billing.manual_payments_enabled' => false,
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $payload = $this->accountPayload();
        $accountsUrl = route('admin.monetization.manual-payments.accounts.index');

        $this->actingAsAdmin($admin)
            ->get($accountsUrl)
            ->assertOk();

        $this->post(route('admin.monetization.manual-payments.accounts.store'), $payload)
            ->assertRedirect(route('password.confirm'));

        $this->assertDatabaseCount('platform_subscription_receiving_accounts', 0);

        $this->post(route('password.confirm'), ['password' => 'password'])
            ->assertRedirect($accountsUrl)
            ->assertSessionHas('adminStatus', 'Kata sandi telah dikonfirmasi. Formulir rekening belum disimpan; isi ulang dan kirim ulang formulir untuk melanjutkan.');

        $this->assertDatabaseCount('platform_subscription_receiving_accounts', 0);

        $this->get($accountsUrl)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Monetization/ManualPayments/Accounts')
                ->where('enabled', false)
                ->where('subscriptionBilling.manualPaymentsEnabled', false)
                ->has('accounts', 0));

        $this->post(route('admin.monetization.manual-payments.accounts.store'), $payload)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('adminStatus', 'Rekening penerima tersimpan sebagai instruksi baru. Instruksi pengajuan lama tidak berubah.');

        $account = PlatformSubscriptionReceivingAccount::query()->firstOrFail();
        $this->assertSame($payload['account_number'], $account->account_number);
        $this->assertStringNotContainsString($payload['account_number'], (string) $account->getRawOriginal('account_number'));
        $this->assertDatabaseHas('platform_audit_logs', [
            'action' => 'manual_subscription.receiving_account.created',
            'actor_id' => $admin->id,
        ]);

        $this->get($accountsUrl)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Monetization/ManualPayments/Accounts')
                ->where('enabled', false)
                ->where('accounts.0.bankName', $payload['bank_name'])
                ->where('accounts.0.accountNumber', $payload['account_number'])
                ->where('accounts.0.isActive', true));
    }

    public function test_manual_payment_queue_returns_404_while_receiving_account_configuration_remains_available(): void
    {
        config([
            'subscription_billing.enabled' => true,
            'subscription_billing.manual_payments_enabled' => false,
        ]);

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAsAdmin($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('admin.monetization.manual-payments.accounts.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Monetization/ManualPayments/Accounts')
                ->where('enabled', false)
                ->where('subscriptionBilling.manualPaymentsEnabled', false));

        $this->get(route('admin.monetization.manual-payments.index'))->assertNotFound();
    }

    public function test_receiving_account_page_rejects_guests_and_non_admin_roles(): void
    {
        $url = route('admin.monetization.manual-payments.accounts.index');

        $this->get($url)->assertRedirect(route('admin.login'));

        foreach (['owner', 'cashier', 'visitor'] as $role) {
            $response = $this->actingAs(User::factory()->create([
                'role' => $role,
                'email_verified_at' => now(),
            ]))->get($url);

            $this->assertFalse($response->isSuccessful(), "The {$role} role must not access receiving account configuration.");
        }
    }

    public function test_receiving_account_validation_errors_are_returned_without_persisting_an_account(): void
    {
        config([
            'subscription_billing.enabled' => false,
            'subscription_billing.manual_payments_enabled' => false,
        ]);

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAsAdmin($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->from(route('admin.monetization.manual-payments.accounts.index'))
            ->post(route('admin.monetization.manual-payments.accounts.store'), [
                ...$this->accountPayload(),
                'account_number' => '123',
                'reason' => 'short',
            ])
            ->assertSessionHasErrors(['account_number', 'reason']);

        $this->assertDatabaseCount('platform_subscription_receiving_accounts', 0);
        $this->assertDatabaseCount('platform_audit_logs', 0);
    }

    /** @return array{bank_name: string, account_number: string, account_holder_name: string, instructions: string, is_active: bool, reason: string} */
    private function accountPayload(): array
    {
        return [
            'bank_name' => 'Bank Uji',
            'account_number' => 'SYNTHETIC-RECEIVING-001',
            'account_holder_name' => 'Pemilik Sintetis',
            'instructions' => 'Cantumkan kode invoice sintetis pada catatan transfer.',
            'is_active' => true,
            'reason' => 'Konfigurasi rekening sintetis untuk pengujian.',
        ];
    }
}
