<?php

namespace App\Console\Commands\Identity;

use App\Actions\Identity\CreateFirstSuperAdmin;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Password;
use RuntimeException;

/**
 * Makes the first platform super admin of a new installation on an operator
 * machine (owner decision D70), as the owner, only while there is none, and
 * sends them a password reset link: nobody but they learn the password. They
 * turn on two-factor sign-in at the first sign-in (a required role).
 */
class CreateSuperAdminCommand extends Command
{
    protected $signature = 'identity:create-super-admin
        {email : The super admin\'s email}
        {--name= : Their name (asked when missing)}';

    protected $description = 'Create the first platform super admin of a new installation and email a password link';

    public function handle(CreateFirstSuperAdmin $create): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->components->error('This is not an email address.');

            return self::FAILURE;
        }
        $name = trim((string) ($this->option('name') ?? $this->ask('Name')));
        if ($name === '') {
            $this->components->error('A name is needed.');

            return self::FAILURE;
        }

        try {
            $user = $create->handle($email, $name);
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $user->notify(new ResetPassword(Password::broker()->createToken($user)));
        $this->components->info("{$email} is the platform super admin; a password link was sent to them.");

        return self::SUCCESS;
    }
}
