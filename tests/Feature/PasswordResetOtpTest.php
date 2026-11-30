<?php

namespace Tests\Feature;

use App\Mail\PasswordResetCodeMail;
use App\Models\PasswordResetToken;
use App\Models\User;
use App\Services\PasswordResetOtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class PasswordResetOtpTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'email' => 'student@test.com',
            'password' => bcrypt('OldPassword123!'),
            'role' => 'student',
            'status' => 'active',
        ], $attributes));
    }

    /** Sends the request and returns the plain code the user would have received. */
    private function requestCode(User $user): string
    {
        Mail::fake();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJson(['success' => true]);

        $code = null;

        Mail::assertSent(
            PasswordResetCodeMail::class,
            function (PasswordResetCodeMail $mail) use (&$code) {
                $code = $mail->code;

                return true;
            }
        );

        $this->assertNotNull($code, 'No password reset code was emailed.');

        return $code;
    }

    public function test_requesting_a_code_emails_it_and_stores_only_a_hash(): void
    {
        $user = $this->user();

        $code = $this->requestCode($user);

        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $record = PasswordResetToken::where('email', $user->email)->firstOrFail();
        $this->assertNotSame($code, $record->code_hash);
        $this->assertTrue(Hash::check($code, $record->code_hash));
        $this->assertNotNull($record->token);
        $this->assertSame(0, $record->code_attempts);
        $this->assertTrue($record->code_expires_at->isFuture());
    }

    public function test_requesting_a_code_for_an_unknown_email_is_neutral(): void
    {
        Mail::fake();

        $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@test.com'])
            ->assertOk()
            ->assertJson(['success' => true]);

        Mail::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_a_known_email_still_gets_a_neutral_response_when_mail_transport_is_down(): void
    {
        $user = $this->user();

        Mail::shouldReceive('to')
            ->andThrow(new TransportException('Connection to "smtp.gmail.com:587" timed out.'));

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJson(['success' => true]);

        // The request is still audited so a delivery outage cannot hide activity.
        $this->assertDatabaseHas('security_logs', [
            'event' => 'password_reset_code_requested',
            'user_id' => $user->id,
        ]);
    }

    public function test_a_second_request_within_the_cooldown_is_throttled(): void
    {
        $user = $this->user();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();

        $response = $this->postJson('/api/auth/forgot-password', ['email' => $user->email]);

        $response->assertStatus(429);
        $this->assertGreaterThan(0, $response->json('retry_after'));
        $this->assertFalse($response->json('success'));
    }

    public function test_a_valid_code_changes_the_password_and_revokes_tokens(): void
    {
        $user = $this->user();
        $user->createToken('existing-session');

        $code = $this->requestCode($user);

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'code' => $code,
            'password' => 'BrandNew123!@',
            'password_confirmation' => 'BrandNew123!@',
        ])->assertOk()->assertJson(['success' => true]);

        $user->refresh();
        $this->assertTrue(Hash::check('BrandNew123!@', $user->password));
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_a_wrong_code_is_rejected_and_counted(): void
    {
        $user = $this->user();
        $this->requestCode($user);

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'code' => '000000',
            'password' => 'BrandNew123!@',
            'password_confirmation' => 'BrandNew123!@',
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertSame(1, PasswordResetToken::where('email', $user->email)->firstOrFail()->code_attempts);
        $this->assertTrue(Hash::check('OldPassword123!', $user->refresh()->password));
    }

    public function test_an_expired_code_cannot_be_used(): void
    {
        $user = $this->user();
        $code = $this->requestCode($user);

        $this->travel(11)->minutes();

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'code' => $code,
            'password' => 'BrandNew123!@',
            'password_confirmation' => 'BrandNew123!@',
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_the_code_is_burned_after_too_many_wrong_attempts(): void
    {
        $user = $this->user();
        $code = $this->requestCode($user);

        $maxAttempts = (int) config('auth.passwords.users.code_max_attempts', 5);

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $this->postJson('/api/auth/reset-password', [
                'email' => $user->email,
                'code' => '000000',
                'password' => 'BrandNew123!@',
                'password_confirmation' => 'BrandNew123!@',
            ])->assertStatus(422);
        }

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'code' => $code,
            'password' => 'BrandNew123!@',
            'password_confirmation' => 'BrandNew123!@',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('OldPassword123!', $user->refresh()->password));
    }

    public function test_a_weak_password_is_rejected(): void
    {
        $user = $this->user();
        $code = $this->requestCode($user);

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'code' => $code,
            'password' => 'weak',
            'password_confirmation' => 'weak',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->assertNotNull(PasswordResetToken::where('email', $user->email)->first());
    }

    public function test_a_used_code_cannot_be_replayed(): void
    {
        $user = $this->user();
        $code = $this->requestCode($user);

        $payload = [
            'email' => $user->email,
            'code' => $code,
            'password' => 'BrandNew123!@',
            'password_confirmation' => 'BrandNew123!@',
        ];

        $this->postJson('/api/auth/reset-password', $payload)->assertOk();

        $this->postJson('/api/auth/reset-password', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    public function test_the_service_always_emails_a_six_digit_code(): void
    {
        $service = app(PasswordResetOtpService::class);
        $codes = [];

        Mail::fake();

        for ($i = 0; $i < 25; $i++) {
            $service->sendCode($this->user(['email' => "user{$i}@test.com"]));
        }

        Mail::assertSent(PasswordResetCodeMail::class, function (PasswordResetCodeMail $mail) use (&$codes) {
            $codes[] = $mail->code;

            return true;
        });

        $this->assertCount(25, $codes);

        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        }
    }
}
