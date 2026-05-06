<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

#[Signature('ai:user:create
    {email : Email address.}
    {--name=Admin}
    {--password= : Password (will prompt if omitted).}')]
#[Description('Create or update an admin user for the ai-team panel.')]
final class AiUserCreateCommand extends Command
{
    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $name  = (string) $this->option('name');
        $password = (string) ($this->option('password') ?: $this->secret('Password'));

        if ($password === '') {
            $this->components->error('Password is required.');
            return self::FAILURE;
        }

        $user = User::updateOrCreate(['email' => $email], [
            'name' => $name,
            'password' => Hash::make($password),
        ]);

        $this->components->info("User '{$user->email}' saved.");
        return self::SUCCESS;
    }
}
