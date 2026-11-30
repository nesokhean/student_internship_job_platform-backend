<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_register_creates_an_unverified_lowercase_student(): void
    {
        Event::fake([Registered::class]);

        $response = $this->postJson('/api/auth/register', [
            'name' => '  Jane Doe  ',
            'email' => '  Jane.Doe@Example.COM  ',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'student',
        ]);

        $response->assertStatus(201)
            ->assertJson(['success' => true]);

        Event::assertDispatched(Registered::class);

        $user = User::where('email', 'jane.doe@example.com')->firstOrFail();

        $this->assertSame('Jane Doe', $user->name);
        $this->assertSame('student', $user->role);
        $this->assertSame('active', $user->status);
        $this->assertNull($user->email_verified_at);
        $this->assertTrue(Hash::check('Password123!', $user->password));
    }

    public function test_duplicate_email_returns_a_friendly_login_hint(): void
    {
        User::factory()->create(['name' => 'Existing Person', 'email' => 'taken@example.com']);

        $response = $this->postJson('/api/auth/register', [
            'name' => 'Someone Else',
            'email' => 'taken@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'student',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['email']);

        $this->assertSame(
            'An account with this email already exists. Please log in instead.',
            $response->json('errors.email.0')
        );

        $this->assertStringNotContainsString('Existing Person', $response->getContent());
        $this->assertDatabaseCount('users', 1);
    }

    public function test_duplicate_detection_ignores_casing_and_whitespace(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $response = $this->postJson('/api/auth/register', [
            'name' => 'Someone Else',
            'email' => '  TAKEN@EXAMPLE.COM ',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'student',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['email']);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_register_stores_email_lowercased_and_trimmed(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Mix Case',
            'email' => '  MiX.CaSe@ExAmPlE.CoM  ',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'company',
        ])->assertStatus(201);

        $this->assertDatabaseHas('users', ['email' => 'mix.case@example.com']);
    }

    public function test_login_is_case_insensitive_for_email(): void
    {
        User::factory()->create([
            'email' => 'mixed@example.com',
            'password' => Hash::make('Password123!'),
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'MIXED@EXAMPLE.COM',
            'password' => 'Password123!',
        ])->assertStatus(200)->assertJson(['success' => true]);
    }

    public function test_registration_does_not_expose_the_password(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Safe User',
            'email' => 'safe@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'student',
        ]);

        $response->assertStatus(201);
        $response->assertJsonMissingPath('data.user.password');
        $this->assertStringNotContainsString('Password123!', $response->getContent());
    }

    public function test_empty_payload_reports_every_required_field(): void
    {
        $response = $this->postJson('/api/auth/register', []);

        $response->assertStatus(422)->assertJsonValidationErrors([
            'name', 'email', 'password', 'role',
        ]);
    }

    public function test_invalid_email_is_rejected_with_a_clear_message(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Bad Email',
            'email' => 'not-an-email',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'student',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['email']);
        $this->assertSame('Enter a valid email address.', $response->json('errors.email.0'));
    }

    public function test_password_confirmation_must_match(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Mismatch',
            'email' => 'mismatch@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Different123!',
            'role' => 'student',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['password']);
        $this->assertSame('Passwords do not match.', $response->json('errors.password.0'));
    }

    #[DataProvider('weakPasswordProvider')]
    public function test_password_complexity_is_enforced(string $password, string $message): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Weak Password',
            'email' => 'weak@example.com',
            'password' => $password,
            'password_confirmation' => $password,
            'role' => 'student',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['password']);
        $this->assertContains($message, $response->json('errors.password'));
        $this->assertDatabaseMissing('users', ['email' => 'weak@example.com']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function weakPasswordProvider(): array
    {
        return [
            'too short' => ['Aa1!Aa1', 'Use at least 8 characters.'],
            'missing uppercase' => ['aa1!aaaaaaaa', 'Include an uppercase and a lowercase letter.'],
            'missing number' => ['Aaaa!aaaaaaa', 'Include at least one number.'],
            'missing symbol' => ['Aaaa1aaaaaaa', 'Include at least one symbol.'],
        ];
    }
}
