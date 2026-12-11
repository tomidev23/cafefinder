<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\AdminTwoFactor;
use Illuminate\Console\Command;
use Throwable;

class RecoverAdminTwoFactor extends Command
{
    protected $signature = 'cafefinder:recover-admin-2fa {email : Exact administrator email address}';

    protected $description = 'Reset a Super Admin authenticator through a verified server operator.';

    public function handle(AdminTwoFactor $twoFactor): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $admin = User::query()->where('email', $email)->where('role', UserRole::ADMIN->value)->first();
        if (! $admin instanceof User) {
            $this->error('No administrator matches this exact email.');

            return self::FAILURE;
        }

        try {
            $operator = $twoFactor->operatorIdentity();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line('Operator: '.$operator);
        $this->line('Target: '.$admin->email.' (user ID '.$admin->id.')');
        $this->warn('The authenticator and every recovery code will be revoked. The admin must enroll again.');
        if (! $this->confirm('Proceed with this recovery?', false)) {
            return self::SUCCESS;
        }

        try {
            $twoFactor->resetCredential($admin);
        } catch (Throwable $exception) {
            $this->error('Recovery was not completed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Authenticator reset. The administrator must sign in with password and enroll again.');

        return self::SUCCESS;
    }
}
