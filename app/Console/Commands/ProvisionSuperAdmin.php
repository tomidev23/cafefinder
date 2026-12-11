<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class ProvisionSuperAdmin extends Command
{
    protected $signature = 'cafefinder:provision-admin';

    protected $description = 'Provision a new Super Admin account and send email verification.';

    public function handle(): int
    {
        $name = trim((string) $this->ask('Administrator name'));
        $email = strtolower(trim((string) $this->ask('Administrator email')));

        if ($name === '' || mb_strlen($name) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL)
            || mb_strlen($email) > 255 || User::query()->where('email', $email)->exists()) {
            $this->error('Name/email is invalid or the email is already assigned. Existing accounts are never promoted.');

            return self::FAILURE;
        }

        $password = $this->secret('Password (hidden)');
        $confirmation = $this->secret('Confirm password (hidden)');

        try {
            validator(['password' => $password, 'password_confirmation' => $confirmation], [
                'password' => ['required', 'confirmed', Password::defaults()],
            ])->validate();
        } catch (ValidationException $exception) {
            $this->error('Password does not meet the configured password policy or confirmation differs.');

            return self::FAILURE;
        }

        $admin = User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'role' => UserRole::ADMIN->value,
        ]);

        event(new Registered($admin));

        $this->info('Administrator created. Verify the email address before signing in.');

        return self::SUCCESS;
    }
}
