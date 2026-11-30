<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_student(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Test Student',
            'email' => 'student@test.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'student',
        ]);

        $response->assertStatus(201)
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('users', [
            'email' => 'student@test.com',
            'role' => 'student',
            'status' => 'active',
        ]);
    }

    public function test_register_company(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Test Company',
            'email' => 'company@test.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'company',
        ]);

        $response->assertStatus(201)
            ->assertJson(['success' => true]);
    }

    public function test_reject_admin_registration(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Admin',
            'email' => 'admin@test.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'admin',
        ]);

        $response->assertStatus(403);
    }

    public function test_login_succeeds_without_email_verification(): void
    {
        User::factory()->unverified()->create([
            'email' => 'test@example.com',
            'password' => bcrypt('Password123!'),
            'role' => 'student',
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'test@example.com',
            'password' => 'Password123!',
        ])
            ->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonPath('data.user.email_verified', false)
            ->assertJsonStructure(['data' => ['user', 'token']]);
    }
}
