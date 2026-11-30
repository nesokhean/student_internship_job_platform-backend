<?php

namespace App\Services;

use App\Mail\PasswordResetCodeMail;
use App\Models\PasswordResetToken;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordResetOtpService
{
    public function __construct(private SecurityAuditService $auditService) {}

    /**
     * Generate a fresh 6-digit code for the user, store only its hash together
     * with an expiry, and email the plain code to the user.
     */
    public function sendCode(User $user, ?Request $request = null): void
    {
        $expiresInMinutes = (int) config('auth.passwords.users.code_expire', 10);
        $code = $this->generateCode();

        PasswordResetToken::updateOrCreate(
            ['email' => $user->email],
            [
                // The broker's `token` column is NOT NULL; we store an unrelated
                // random value because verification is done against `code_hash`.
                'token' => hash('sha256', Str::random(40)),
                'created_at' => now(),
                'code_hash' => Hash::make($code),
                'code_expires_at' => now()->addMinutes($expiresInMinutes),
                'code_attempts' => 0,
            ]
        );

        $this->auditService->log('password_reset_code_requested', $user->id, null, $request);

        try {
            Mail::to($user->email)->send(new PasswordResetCodeMail($code, $expiresInMinutes));
        } catch (\Throwable $exception) {
            // A delivery failure must not surface as an error, or this endpoint
            // would answer differently for registered addresses and disclose
            // which emails have accounts. The cooldown already started in the
            // controller, so the retry window stays identical either way.
            Log::error('Password reset code could not be delivered.', [
                'email' => $user->email,
                'exception' => $exception,
            ]);
        }
    }

    /**
     * Validate a submitted code against the stored hash, expiry and attempts.
     *
     * @throws ValidationException when the code is missing, expired, exhausted or wrong.
     */
    public function verifyCode(string $email, string $code): void
    {
        $record = PasswordResetToken::where('email', $email)->first();

        if (! $record || ! $record->code_hash || ! $record->code_expires_at) {
            $this->invalidCode();
        }

        if ($record->code_expires_at->isPast()) {
            $record->delete();
            $this->invalidCode();
        }

        if ($record->code_attempts >= (int) config('auth.passwords.users.code_max_attempts', 5)) {
            $record->delete();

            throw ValidationException::withMessages([
                'code' => ['Too many incorrect attempts. Please request a new code.'],
            ]);
        }

        if (! Hash::check($code, $record->code_hash)) {
            $record->increment('code_attempts');
            $this->invalidCode();
        }
    }

    /**
     * Remove the stored code once it has been used successfully.
     */
    public function consume(string $email): void
    {
        PasswordResetToken::where('email', $email)->delete();
    }

    private function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function invalidCode(): never
    {
        throw ValidationException::withMessages([
            'code' => ['The reset code is invalid or has expired.'],
        ]);
    }
}
