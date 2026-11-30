<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class TestUserSeeder extends Seeder
{
    /**
     * Seed a verified student account for local registration/login testing.
     *
     * Safe to run repeatedly: it never changes an existing account's password
     * and refuses to run in production.
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->warn('TestUserSeeder is disabled in production.');

            return;
        }

        $email = Str::lower((string) env('DEV_TEST_USER_EMAIL', 'test.student@example.com'));
        $password = (string) env('DEV_TEST_USER_PASSWORD', 'StudentTest123!');

        $existing = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($existing !== null) {
            $this->command?->info("Test user [{$email}] already exists; leaving it untouched.");

            return;
        }

        $user = new User([
            'name' => env('DEV_TEST_USER_NAME', 'Test Student'),
            'email' => $email,
            'password' => Hash::make($password),
            'role' => 'student',
            'status' => 'active',
        ]);

        $user->markEmailAsVerified();
        $user->save();

        $this->command?->info("Created verified test user [{$email}].");
    }
}
