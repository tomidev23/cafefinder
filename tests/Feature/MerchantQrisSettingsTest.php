<?php

namespace Tests\Feature;

use App\Models\Cafe;
use App\Models\MerchantQrisInstrument;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Services\MerchantQrisConfiguration;
use App\Services\MerchantQrisSettingsPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MerchantQrisSettingsTest extends TestCase
{
    use RefreshDatabase;

    private string $temporaryRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryRoot = storage_path('app/private/merchant-qris-test-'.(string) Str::ulid());
        config(['filesystems.disks.merchant-qris.root' => $this->temporaryRoot]);
        Storage::forgetDisk('merchant-qris');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->temporaryRoot);
        Storage::forgetDisk('merchant-qris');

        parent::tearDown();
    }

    public function test_owner_can_upload_private_candidate_and_owner_declaration_does_not_verify_it(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        $upload = $this->image('merchant-qris.png');
        $originalBytes = file_get_contents($upload->getRealPath());

        $this->confirmPassword($owner);
        $this->post(route('owner.payment-settings.qris.store'), [
            'image' => $upload,
            'providerLabel' => 'Merchant Provider Demo',
            'registeredMerchantName' => 'Kedai Fiktif Utama',
            'outletLabel' => 'Batam Center',
            'merchantIdentifier' => 'ID-FIKTIF-001',
            'ownerDeclaration' => true,
        ])->assertSessionHasNoErrors();

        $instrument = MerchantQrisInstrument::query()->firstOrFail();
        $this->assertSame('candidate', $instrument->configuration_status);
        $this->assertSame('pending', $instrument->qr_decoding_status);
        $this->assertSame('pending', $instrument->structural_validation_status);
        $this->assertNull($instrument->payload_sha256);
        $this->assertSame(hash('sha256', $originalBytes), $instrument->image_sha256);
        $this->assertSame('unverified', $instrument->merchantProfile->ownership_status);
        $this->assertSame('unproven', $instrument->merchantProfile->provider_authorization_status);
        $this->assertSame($cafe->getKey(), $instrument->cafe_id);
        $this->assertSame($originalBytes, Storage::disk('merchant-qris')->get($instrument->object_key));
        $this->assertDatabaseHas('merchant_payment_configuration_events', [
            'merchant_qris_instrument_id' => $instrument->getKey(),
            'event_code' => 'qris_instrument_uploaded',
        ]);
    }

    public function test_owner_dashboard_exposes_configuration_status_but_never_payment_ready(): void
    {
        [$owner] = $this->ownerCafe();

        $this->actingAs($owner)->get(route('dashboard.role', ['role' => 'owner', 'view' => 'payments']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('merchantPaymentSettings.paymentIssuanceEnabled', false)
                ->where('merchantPaymentSettings.cashPaymentsAvailable', true)
                ->where('merchantPaymentSettings.current', null));
    }

    public function test_enabled_decoder_failure_rejects_replacement_and_preserves_current_instrument(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        $current = $this->uploadCandidate($owner, $cafe, [
            'merchantProfileId' => null,
            'providerLabel' => 'Provider Fiktif',
            'registeredMerchantName' => 'Kedai Fiktif',
            'outletLabel' => null,
            'merchantIdentifier' => null,
        ]);
        app(MerchantQrisConfiguration::class)->activate($cafe, $owner, $current);
        $currentBytes = Storage::disk('merchant-qris')->get($current->object_key);

        config([
            'merchant_qris.decoder.enabled' => true,
            'merchant_qris.decoder.worker_path' => '/tmp/cafefinder-missing-qris-decoder',
        ]);
        $this->confirmPassword($owner);
        $this->actingAs($owner)->post(route('owner.payment-settings.qris.store'), [
            'image' => $this->image('replacement.png'),
            'providerLabel' => 'Provider Fiktif',
            'registeredMerchantName' => 'Kedai Fiktif Baru',
            'ownerDeclaration' => true,
        ])->assertSessionHasErrors('image');

        $this->assertSame(1, MerchantQrisInstrument::query()->count());
        $this->assertSame('current', $current->fresh()->configuration_status);
        $this->assertSame('pending', $current->fresh()->qr_decoding_status);
        $this->assertSame($currentBytes, Storage::disk('merchant-qris')->get($current->object_key));
    }

    public function test_non_owner_roles_cannot_open_owner_qris_settings_or_preview(): void
    {
        [, $cafe] = $this->ownerCafe();
        $cashier = User::factory()->create(['role' => 'cashier', 'cafe_id' => $cafe->getKey()]);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $admin = User::factory()->create(['role' => 'admin']);

        foreach ([$cashier, $visitor, $admin] as $user) {
            $settingsResponse = $this->actingAs($user)->get(route('owner.payment-settings'));
            $uploadResponse = $this->actingAs($user)->post(route('owner.payment-settings.qris.store'), [
                'image' => $this->image('blocked.png'),
                'providerLabel' => 'X',
                'registeredMerchantName' => 'X',
                'ownerDeclaration' => true,
            ]);

            if ($user->role === 'cashier') {
                $settingsResponse->assertRedirect();
                $uploadResponse->assertRedirect();
            } else {
                $this->assertContains($settingsResponse->getStatusCode(), [302, 403]);
                $this->assertContains($uploadResponse->getStatusCode(), [302, 403]);
            }
        }

        $this->assertDatabaseCount('merchant_qris_instruments', 0);
    }

    public function test_cross_cafe_candidate_activation_and_private_preview_are_rejected(): void
    {
        [$firstOwner, $firstCafe] = $this->ownerCafe();
        [$secondOwner, $secondCafe] = $this->ownerCafe();
        $instrument = $this->uploadCandidate($firstOwner, $firstCafe);

        $this->confirmPassword($secondOwner);
        $this->post(route('owner.payment-settings.qris.activate', ['instrument' => $instrument->getKey()]))
            ->assertNotFound();
        $this->actingAs($secondOwner)
            ->get(route('owner.payment-settings.qris.preview', ['instrument' => $instrument->getKey()]))
            ->assertNotFound();
        $preview = $this->actingAs($firstOwner)
            ->get(route('owner.payment-settings.qris.preview', ['instrument' => $instrument->getKey()]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('private', (string) $preview->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $preview->headers->get('Cache-Control'));

        $this->assertNotSame($firstCafe->getKey(), $secondCafe->getKey());
    }

    public function test_upload_rejects_non_raster_and_malformed_files_without_creating_registry_rows(): void
    {
        [$owner] = $this->ownerCafe();
        $invalid = UploadedFile::fake()->createWithContent('fake.svg', '<svg><script>alert(1)</script></svg>');

        $this->confirmPassword($owner);
        $this->post(route('owner.payment-settings.qris.store'), [
            'image' => $invalid,
            'providerLabel' => 'Merchant Provider Demo',
            'registeredMerchantName' => 'Kedai Fiktif',
            'ownerDeclaration' => true,
        ])->assertSessionHasErrors('image');

        $malformedPng = UploadedFile::fake()->createWithContent('malformed.png', 'not a valid PNG image');
        $this->post(route('owner.payment-settings.qris.store'), [
            'image' => $malformedPng,
            'providerLabel' => 'Merchant Provider Demo',
            'registeredMerchantName' => 'Kedai Fiktif',
            'ownerDeclaration' => true,
        ])->assertSessionHasErrors('image');

        $this->assertDatabaseCount('merchant_qris_instruments', 0);
        $this->assertTrue(File::isDirectory($this->temporaryRoot) === false);
    }

    public function test_activation_replaces_current_configuration_atomically_and_preserves_original_images(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        $first = $this->uploadCandidate($owner, $cafe);
        $this->confirmPassword($owner);
        $this->post(route('owner.payment-settings.qris.activate', ['instrument' => $first->getKey()]))->assertSessionHasNoErrors();

        $second = $this->uploadCandidate($owner, $cafe, ['merchantProfileId' => $first->merchant_profile_id]);
        $this->confirmPassword($owner);
        $this->post(route('owner.payment-settings.qris.activate', ['instrument' => $second->getKey()]))->assertSessionHasNoErrors();

        $this->assertSame('replaced', $first->fresh()->configuration_status);
        $this->assertSame($second->getKey(), $first->fresh()->replaced_by_id);
        $this->assertNull($first->fresh()->current_cafe_id);
        $this->assertSame('current', $second->fresh()->configuration_status);
        $this->assertSame($cafe->getKey(), $second->fresh()->current_cafe_id);
        $this->assertSame($first->merchant_profile_id, $second->merchant_profile_id);
        $this->assertTrue(Storage::disk('merchant-qris')->exists($first->object_key));
        $this->assertTrue(Storage::disk('merchant-qris')->exists($second->object_key));
        $this->assertSame(1, MerchantQrisInstrument::query()->whereNotNull('current_cafe_id')->count());
    }

    public function test_new_merchant_identity_can_replace_existing_destination_without_rewriting_history(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        $first = $this->uploadCandidate($owner, $cafe);
        $this->confirmPassword($owner);
        $this->post(route('owner.payment-settings.qris.activate', ['instrument' => $first->getKey()]));
        $replacement = $this->uploadCandidate($owner, $cafe, [
            'providerLabel' => 'Provider Lain yang Dinyatakan Owner',
            'registeredMerchantName' => 'Kedai Fiktif Cabang Baru',
        ]);
        $this->confirmPassword($owner);
        $this->post(route('owner.payment-settings.qris.activate', ['instrument' => $replacement->getKey()]))->assertSessionHasNoErrors();

        $this->assertNotSame($first->merchant_profile_id, $replacement->merchant_profile_id);
        $this->assertSame('Kedai Fiktif Utama', $first->fresh()->merchantProfile->registered_merchant_name);
        $this->assertSame('Kedai Fiktif Cabang Baru', $replacement->fresh()->merchantProfile->registered_merchant_name);
        $this->assertSame($replacement->getKey(), $first->fresh()->replaced_by_id);
    }

    public function test_revocation_retains_configuration_history_and_private_image(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        $instrument = $this->uploadCandidate($owner, $cafe);
        $this->confirmPassword($owner);
        $this->post(route('owner.payment-settings.qris.activate', ['instrument' => $instrument->getKey()]));

        $this->confirmPassword($owner);
        $this->delete(route('owner.payment-settings.qris.revoke', ['instrument' => $instrument->getKey()]))->assertSessionHasNoErrors();

        $this->assertSame('revoked', $instrument->fresh()->configuration_status);
        $this->assertNotNull($instrument->fresh()->revoked_at);
        $this->assertNull($instrument->fresh()->current_cafe_id);
        $this->assertTrue(Storage::disk('merchant-qris')->exists($instrument->object_key));
        $this->assertDatabaseHas('merchant_payment_configuration_events', [
            'merchant_qris_instrument_id' => $instrument->getKey(),
            'event_code' => 'qris_instrument_revoked',
        ]);
    }

    public function test_owner_cannot_write_verification_status_and_structural_validation_stays_pending(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        $instrument = $this->uploadCandidate($owner, $cafe);
        DB::table('merchant_qris_instruments')->where('id', $instrument->getKey())->update([
            'structural_validation_status' => 'pending',
        ]);

        $this->confirmPassword($owner);
        $this->post(route('owner.payment-settings.qris.activate', ['instrument' => $instrument->getKey()]), [
            'ownership_status' => 'verified',
            'provider_authorization_status' => 'authorized',
            'structural_validation_status' => 'valid',
            'payment_ready' => true,
        ])->assertSessionHasNoErrors();

        $this->assertSame('unverified', $instrument->fresh()->merchantProfile->ownership_status);
        $this->assertSame('unproven', $instrument->fresh()->merchantProfile->provider_authorization_status);
        $this->assertSame('pending', $instrument->fresh()->structural_validation_status);
        $this->assertNull($instrument->fresh()->payload_sha256);
    }

    public function test_no_public_or_checkout_qris_payment_endpoint_is_registered(): void
    {
        $this->assertTrue(app('router')->getRoutes()->hasNamedRoute('owner.payment-settings.qris.store'));
        $this->assertFalse(app('router')->getRoutes()->hasNamedRoute('visitor.qris.payments.store'));
        $this->assertFalse(app('router')->getRoutes()->hasNamedRoute('pos.qris.payments.store'));
    }

    public function test_migration_refuses_rollback_after_merchant_configuration_history_exists(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        $this->uploadCandidate($owner, $cafe);
        $migration = require database_path('migrations/2026_12_21_090000_create_merchant_qris_configuration_tables.php');

        try {
            $migration->down();
            self::fail('Merchant configuration history must prevent destructive rollback.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('history exists', $exception->getMessage());
        }
    }

    public function test_decoder_migration_refuses_rollback_after_a_symbol_was_decoded(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        $instrument = $this->uploadCandidate($owner, $cafe);
        DB::table('merchant_qris_instruments')->where('id', $instrument->getKey())->update([
            'qr_decoding_status' => 'decoded',
            'qr_decoded_at' => now(),
            'qr_decoder_version' => '3.2.2',
            'payload_sha256' => str_repeat('a', 64),
        ]);
        $migration = require database_path('migrations/2026_12_21_180000_add_qr_decoding_state_to_merchant_instruments.php');

        try {
            $migration->down();
            self::fail('Decoded merchant QR history must prevent destructive rollback.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('history exists', $exception->getMessage());
        }
    }

    public function test_empty_configuration_schema_can_roll_back_and_be_reapplied(): void
    {
        $migration = require database_path('migrations/2026_12_21_090000_create_merchant_qris_configuration_tables.php');
        $migration->down();

        $this->assertFalse(DB::getSchemaBuilder()->hasTable('merchant_qris_instruments'));
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('cafe_merchant_payment_profiles'));

        $migration->up();

        $this->assertTrue(DB::getSchemaBuilder()->hasTable('merchant_qris_instruments'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('merchant_payment_configuration_events'));
    }

    public function test_growth_and_pro_plans_are_future_eligible_without_activating_payment_issuance(): void
    {
        config(['subscriptions.entitlements_enabled' => true]);
        foreach (['growth', 'pro'] as $planSlug) {
            [$owner, $cafe] = $this->ownerCafe();
            $plan = SubscriptionPlan::factory()->create(['slug' => $planSlug]);
            $price = SubscriptionPlanPrice::factory()->for($plan, 'plan')->create([
                'amount' => $planSlug === 'growth' ? 299000 : 599000,
                'effective_from' => now()->subYear(),
            ]);
            Subscription::factory()->for($cafe)->for($price, 'price')->create([
                'status' => 'active',
                'current_period_starts_at' => now()->subDay(),
                'current_period_ends_at' => now()->addDay(),
            ]);

            $settings = app(MerchantQrisSettingsPresenter::class)->forCafe($cafe);
            $this->assertTrue($settings['futurePlanEligible']);
            $this->assertFalse($settings['paymentIssuanceEnabled']);
        }
    }

    public function test_growth_trial_is_not_future_eligible_without_independent_merchant_verification(): void
    {
        config([
            'subscriptions.entitlements_enabled' => true,
            'subscriptions.trial_rollout_enabled' => true,
            'subscriptions.growth_trial_benefits_enabled' => true,
        ]);
        [, $cafe] = $this->ownerCafe();
        $plan = SubscriptionPlan::factory()->create(['slug' => 'growth']);
        $price = SubscriptionPlanPrice::factory()->for($plan, 'plan')->create(['effective_from' => now()->subYear()]);
        Subscription::factory()->for($cafe)->for($price, 'price')->create([
            'status' => 'trialing',
            'trial_starts_at' => now()->subDay(),
            'trial_ends_at' => now()->addDays(13),
        ]);

        $settings = app(MerchantQrisSettingsPresenter::class)->forCafe($cafe);

        $this->assertSame('trialing', $settings['subscription']['status']);
        $this->assertTrue($settings['subscription']['trialRequiresVerifiedMerchant']);
        $this->assertFalse($settings['futurePlanEligible']);
        $this->assertFalse($settings['paymentIssuanceEnabled']);
    }

    public function test_storage_symlink_failure_preserves_the_existing_current_instrument(): void
    {
        [$owner, $cafe] = $this->ownerCafe();
        $current = $this->uploadCandidate($owner, $cafe);
        app(MerchantQrisConfiguration::class)->activate($cafe, $owner, $current);

        $link = $this->temporaryRoot.'/linked-root';
        $target = $this->temporaryRoot.'/target-root';
        File::makeDirectory($target, 0700, true);
        symlink($target, $link);
        config(['filesystems.disks.merchant-qris.root' => $link]);
        Storage::forgetDisk('merchant-qris');

        try {
            $this->uploadCandidate($owner, $cafe, ['merchantProfileId' => $current->merchant_profile_id]);
            self::fail('Symlink storage must be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('unsafe', $exception->getMessage());
        }

        $this->assertSame('current', $current->fresh()->configuration_status);
        $this->assertTrue(Storage::build(['driver' => 'local', 'root' => $this->temporaryRoot])->exists($current->object_key));
        $this->assertSame(1, MerchantQrisInstrument::query()->whereNotNull('current_cafe_id')->count());
    }

    /** @return array{User, Cafe} */
    private function ownerCafe(): array
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->create(['owner_id' => $owner->getKey()]);

        return [$owner, $cafe];
    }

    /** @param array<string, string|null> $overrides */
    private function uploadCandidate(User $owner, Cafe $cafe, array $overrides = []): MerchantQrisInstrument
    {
        $identity = array_merge([
            'merchantProfileId' => null,
            'providerLabel' => 'Merchant Provider Demo',
            'registeredMerchantName' => 'Kedai Fiktif Utama',
            'outletLabel' => 'Batam Center',
            'merchantIdentifier' => 'ID-FIKTIF-001',
        ], $overrides);

        return app(MerchantQrisConfiguration::class)->uploadCandidate($cafe, $owner, $this->image('merchant-qris.png'), $identity);
    }

    private function image(string $filename): UploadedFile
    {
        return UploadedFile::fake()->image($filename, 80, 80);
    }

    private function confirmPassword(User $owner): void
    {
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
    }
}
