<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'test-client-id.apps.googleusercontent.com';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google.client_id' => self::CLIENT_ID]);
    }

    private function fakeGoogleToken(array $claims = []): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(array_merge([
                'aud' => self::CLIENT_ID,
                'email' => 'newuser@test.com',
                'email_verified' => 'true',
                'name' => 'New User',
            ], $claims)),
        ]);
    }

    public function test_a_google_credential_creates_a_verified_user_and_returns_a_token(): void
    {
        $this->fakeGoogleToken();

        $response = $this->postJson('/api/auth/google', [
            'credential' => 'google-id-token',
            'role' => 'student',
        ]);

        $response->assertOk()
            ->assertJson(['success' => true])
            ->assertJsonPath('data.user.email', 'newuser@test.com')
            ->assertJsonPath('data.user.role', 'student')
            ->assertJsonPath('data.user.email_verified', true);

        $this->assertNotEmpty($response->json('data.token'));

        $user = User::where('email', 'newuser@test.com')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame('student', $user->role);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_an_existing_user_logs_in_and_keeps_their_stored_role(): void
    {
        $user = User::factory()->create([
            'email' => 'company@test.com',
            'name' => 'Company Owner',
            'role' => 'company',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $this->fakeGoogleToken([
            'email' => 'company@test.com',
            'name' => 'Different Display Name',
        ]);

        $this->postJson('/api/auth/google', ['credential' => 'google-id-token'])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.role', 'company');

        $this->assertSame('Company Owner', $user->refresh()->name);
    }

    public function test_a_credential_issued_for_another_client_is_rejected(): void
    {
        $this->fakeGoogleToken(['aud' => 'some-other-client.apps.googleusercontent.com']);

        $this->postJson('/api/auth/google', ['credential' => 'google-id-token'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_an_invalid_credential_is_rejected(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_token'], 400),
        ]);

        $this->postJson('/api/auth/google', ['credential' => 'broken-token'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_an_unverified_google_email_is_rejected(): void
    {
        $this->fakeGoogleToken(['email_verified' => 'false']);

        $this->postJson('/api/auth/google', ['credential' => 'google-id-token'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_blocked_user_cannot_log_in_with_google(): void
    {
        User::factory()->create([
            'email' => 'blocked@test.com',
            'role' => 'student',
            'status' => 'blocked',
            'email_verified_at' => now(),
        ]);

        $this->fakeGoogleToken(['email' => 'blocked@test.com']);

        $this->postJson('/api/auth/google', ['credential' => 'google-id-token'])
            ->assertStatus(403)
            ->assertJson(['success' => false]);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_the_admin_role_cannot_be_requested(): void
    {
        $this->fakeGoogleToken();

        $this->postJson('/api/auth/google', [
            'credential' => 'google-id-token',
            'role' => 'admin',
        ])->assertStatus(422)->assertJsonValidationErrors('role');
    }
}
