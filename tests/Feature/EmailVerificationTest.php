<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function unverifiedUser(array $attributes = []): User
    {
        return User::factory()->unverified()->create(array_merge([
            'email' => 'verify@test.com',
            'password' => bcrypt('Password123!'),
            'role' => 'student',
            'status' => 'active',
        ], $attributes));
    }

    private function signedUrl(User $user): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);
    }

    public function test_signed_url_verifies_user_without_a_bearer_token(): void
    {
        $user = $this->unverifiedUser();

        $this->getJson($this->signedUrl($user))
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Email verified successfully.',
            ]);

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_unsigned_url_is_rejected(): void
    {
        $user = $this->unverifiedUser();

        $unsigned = URL::route('verification.verify', [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);

        $this->getJson($unsigned)->assertStatus(403);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_tampered_signature_is_rejected(): void
    {
        $user = $this->unverifiedUser();

        $url = $this->signedUrl($user);
        $tampered = preg_replace('/signature=[^&]+/', 'signature=tampered', $url);

        $this->getJson($tampered)->assertStatus(403);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_expired_signed_url_is_rejected(): void
    {
        $user = $this->unverifiedUser();

        $url = URL::temporarySignedRoute('verification.verify', now()->subMinute(), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);

        $this->getJson($url)->assertStatus(403);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_valid_signature_with_mismatched_hash_is_rejected(): void
    {
        $user = $this->unverifiedUser();

        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1('different@example.com'),
        ]);

        $this->getJson($url)
            ->assertStatus(403)
            ->assertJson(['success' => false]);

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_unknown_user_is_rejected(): void
    {
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => 999999,
            'hash' => sha1('nobody@example.com'),
        ]);

        $this->getJson($url)
            ->assertStatus(403)
            ->assertJson(['success' => false]);
    }

    public function test_repeated_verification_clicks_are_safe(): void
    {
        $user = $this->unverifiedUser();
        $url = $this->signedUrl($user);

        $this->getJson($url)->assertStatus(200);

        $this->getJson($url)
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Email verified successfully.',
            ]);

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_resend_is_available_without_authentication_for_unverified_user(): void
    {
        Notification::fake();

        $user = $this->unverifiedUser();

        $this->postJson('/api/auth/email/resend', ['email' => 'verify@test.com'])
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'If the account exists and is unverified, a verification email has been sent.',
            ]);

        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_resend_returns_generic_response_for_unknown_email(): void
    {
        Notification::fake();

        $this->postJson('/api/auth/email/resend', ['email' => 'nobody@test.com'])
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'If the account exists and is unverified, a verification email has been sent.',
            ]);

        Notification::assertNothingSent();
    }

    public function test_resend_returns_generic_response_and_does_not_send_for_verified_user(): void
    {
        Notification::fake();

        User::factory()->create([
            'email' => 'verified@test.com',
            'password' => bcrypt('Password123!'),
            'role' => 'student',
            'status' => 'active',
        ]);

        $this->postJson('/api/auth/email/resend', ['email' => 'verified@test.com'])
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'If the account exists and is unverified, a verification email has been sent.',
            ]);

        Notification::assertNothingSent();
    }

    public function test_resend_is_rate_limited(): void
    {
        Notification::fake();

        $this->unverifiedUser();

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/api/auth/email/resend', ['email' => 'verify@test.com'])
                ->assertStatus(200);
        }

        $this->postJson('/api/auth/email/resend', ['email' => 'verify@test.com'])
            ->assertStatus(429);
    }

    public function test_login_is_allowed_for_an_unverified_user(): void
    {
        $this->unverifiedUser();

        $this->postJson('/api/auth/login', [
            'email' => 'verify@test.com',
            'password' => 'Password123!',
        ])
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Login successful.',
            ]);
    }

    public function test_protected_routes_reject_an_unverified_user_with_a_machine_readable_code(): void
    {
        $user = $this->unverifiedUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/student/profile')
            ->assertStatus(403)
            ->assertJson([
                'success' => false,
                'code' => 'email_unverified',
            ]);
    }
}
