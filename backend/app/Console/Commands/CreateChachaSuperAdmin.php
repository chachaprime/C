<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class CreateChachaSuperAdmin extends Command
{
    protected $signature = 'chacha:create-super-admin';

    protected $description = 'Create the initial CHACHA Super Admin account';

    public function handle(): int
    {
        $email = 'admin@chachaprime.com';

        if (User::where('email', $email)->exists()) {
            $this->error('This administrator email already exists.');
            return self::FAILURE;
        }

        $name = $this->ask('Admin display name', 'CHACHA Super Admin');

        if (!$name || trim($name) === '') {
            $this->error('Admin name is required.');
            return self::FAILURE;
        }

        $password = $this->secret('Enter a strong password (minimum 12 characters)');
        $confirmation = $this->secret('Confirm password');

        if (!$password || strlen($password) < 12) {
            $this->error('Password must contain at least 12 characters.');
            return self::FAILURE;
        }

        if ($password !== $confirmation) {
            $this->error('Passwords do not match.');
            return self::FAILURE;
        }

        $role = DB::table('roles')
            ->where('code', 'super_admin')
            ->first();

        if (!$role) {
            $this->error('Super Admin role was not found.');
            return self::FAILURE;
        }

        DB::transaction(function () use ($name, $email, $password, $role) {
            $user = User::create([
                'name' => trim($name),
                'email' => $email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);

            DB::table('user_roles')->insert([
                'user_id' => $user->id,
                'role_id' => $role->id,
                'assigned_at' => now(),
            ]);
        });

        $this->newLine();
        $this->info('CHACHA Super Admin created successfully.');
        $this->line('Email: ' . $email);
        $this->line('Role: super_admin');
        $this->line('Password: hidden');

        return self::SUCCESS;
    }
}
