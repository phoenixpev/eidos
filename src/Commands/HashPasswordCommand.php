<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

final class HashPasswordCommand extends Command
{
    protected $signature = 'form-builder:hash-password';

    protected $description = 'Generate a secure password hash for password-protected Eidos forms';

    public function handle(): int
    {
        $password = $this->secret('Enter the form access password');
        if (! is_string($password) || $password === '') {
            $this->error('Password must not be empty.');

            return self::FAILURE;
        }

        $confirmation = $this->secret('Confirm the form access password');
        if (! is_string($confirmation) || ! hash_equals($password, $confirmation)) {
            $this->error('Passwords do not match.');

            return self::FAILURE;
        }

        $this->line(Hash::make($password));

        return self::SUCCESS;
    }
}
