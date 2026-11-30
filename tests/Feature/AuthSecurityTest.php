<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AuthController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedUser(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'email' => 'student@test.com',
            'password' => bcrypt('Password123!'),
            'role' => 'student',
            'status' => 'active',
        ], $attributes));
    }

    public function test_login_is_rate_limited_after_five_failed_attempts(): void
    {
        $this->verifiedUser();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/auth/login', [
                'email' => 'student@test.com',
                'password' => 'wrong-password',
            ])->assertStatus(422);
        }

        $response = $this->postJson('/api/auth/login', [
            'email' => 'student@test.com',
            'password' => 'Password123!',
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString(
            'Too many login attempts',
            $response->json('errors.email.0')
        );
    }

    public function test_successful_login_clears_the_login_rate_limiter(): void
    {
        $this->verifiedUser();

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/api/auth/login', [
                'email' => 'student@test.com',
                'password' => 'wrong-password',
            ])->assertStatus(422);
        }

        $this->postJson('/api/auth/login', [
            'email' => 'student@test.com',
            'password' => 'Password123!',
        ])->assertStatus(200)->assertJson(['success' => true]);

        $key = Str::transliterate(Str::lower('student@test.com')).'|127.0.0.1';

        $this->assertSame(0, RateLimiter::attempts($key));

        $response = $this->postJson('/api/auth/login', [
            'email' => 'student@test.com',
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString(
            'credentials are incorrect',
            $response->json('errors.email.0')
        );
    }

    public function test_logout_revokes_the_current_access_token(): void
    {
        $user = $this->verifiedUser();
        $token = $user->createToken('test-token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/auth/logout')
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_logout_without_current_token_does_not_crash(): void
    {
        $user = $this->verifiedUser();

        $request = Request::create('/api/auth/logout', 'POST');
        $request->setUserResolver(fn () => $user);

        $response = (new AuthController)->logout($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['success']);
    }
}
