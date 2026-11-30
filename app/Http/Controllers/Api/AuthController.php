<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\GoogleIdentityService;
use App\Services\PasswordResetOtpService;
use App\Services\SecurityAuditService;
use Closure;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse;

class AuthController extends Controller
{
    /** Minimum seconds between two "send me a code" requests for one email. */
    private const RESEND_COOLDOWN_SECONDS = 60;

    public function register(Request $request): JsonResponse
    {
        if ($request->input('role') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Admin registration is not allowed.',
            ], 403);
        }

        // Normalise before validating so duplicate detection ignores casing and
        // surrounding whitespace, and new rows are stored lowercase.
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'email' => Str::lower(trim((string) $request->input('email'))),
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required', 'string', 'email', 'max:255',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (User::whereRaw('LOWER(email) = ?', [Str::lower((string) $value)])->exists()) {
                        $fail('An account with this email already exists. Please log in instead.');
                    }
                },
            ],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(8)->mixedCase()->numbers()->symbols()],
            'role' => ['required', 'string', 'in:student,company'],
        ], [
            'name.required' => 'Enter your full name.',
            'name.max' => 'Name must be 255 characters or fewer.',
            'email.required' => 'Email is required.',
            'email.email' => 'Enter a valid email address.',
            'email.max' => 'Email must be 255 characters or fewer.',
            'password.required' => 'Password is required.',
            'password.confirmed' => 'Passwords do not match.',
            'password.min' => 'Use at least 8 characters.',
            'password.mixed' => 'Include an uppercase and a lowercase letter.',
            'password.numbers' => 'Include at least one number.',
            'password.symbols' => 'Include at least one symbol.',
            'role.required' => 'Choose an account type.',
            'role.in' => 'Choose a valid account type.',
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => $data['role'],
            'status' => 'active',
        ]);

        event(new Registered($user));

        return response()->json([
            'success' => true,
            'message' => 'Registration successful. Please check your email to verify your account.',
            'data' => [
                'user' => new UserResource($user),
            ],
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $request->ensureIsNotRateLimited();

        $credentials = $request->only('email', 'password');

        if (! Auth::attempt($credentials)) {
            RateLimiter::hit($request->throttleKey());

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $user = Auth::user();

        if ($user->status === 'blocked' || $user->status === 'suspended') {
            Auth::logout();
            RateLimiter::hit($request->throttleKey());

            return response()->json([
                'success' => false,
                'message' => 'Your account is currently unavailable.',
            ], 403);
        }

        $token = $user->createToken('auth-token')->plainTextToken;

        RateLimiter::clear($request->throttleKey());

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'data' => [
                'user' => new UserResource($user),
                'token' => $token,
            ],
        ]);
    }

    /**
     * Exchanges a Google Identity Services ID token (the browser "credential")
     * for a Sanctum token. New accounts are created verified; existing accounts
     * keep their stored role and name.
     */
    public function googleLogin(Request $request, GoogleIdentityService $google): JsonResponse
    {
        $data = $request->validate([
            'credential' => ['required', 'string'],
            'role' => ['nullable', 'string', 'in:student,company'],
        ]);

        $claims = $google->verify($data['credential']);

        $user = User::where('email', $claims['email'])->first();

        if (! $user) {
            $user = User::create([
                'name' => $claims['name'] ?: Str::before($claims['email'], '@'),
                'email' => $claims['email'],
                'password' => Hash::make(Str::random(40)),
                'role' => $data['role'] ?? 'student',
                'status' => 'active',
            ]);
        }

        if ($user->status === 'blocked' || $user->status === 'suspended') {
            return response()->json([
                'success' => false,
                'message' => 'Your account is currently unavailable.',
            ], 403);
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        $token = $user->createToken('auth-token')->plainTextToken;

        (new SecurityAuditService)->log('google_login', $user->id, null, $request);

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'data' => [
                'user' => new UserResource($user),
                'token' => $token,
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json([
            'success' => true,
            'message' => 'Logout successful.',
        ]);
    }

    public function logoutAll(Request $request): JsonResponse
    {
        $request->user()->tokens()->delete();

        return response()->json([
            'success' => true,
            'message' => 'All sessions logged out.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => new UserResource($request->user()),
        ]);
    }

    /**
     * Emails a 6-digit reset code. The response is deliberately identical for
     * registered and unknown addresses, so the endpoint cannot be used to
     * enumerate accounts.
     */
    public function forgotPassword(ForgotPasswordRequest $request, PasswordResetOtpService $otpService): JsonResponse
    {
        $email = (string) $request->validated('email');

        $cooldown = $this->resendCooldownRemaining($email);

        if ($cooldown > 0) {
            return response()->json([
                'success' => false,
                'message' => 'Please wait before requesting another code.',
                'retry_after' => $cooldown,
            ], 429)->header('Retry-After', (string) $cooldown);
        }

        // Start the cooldown for every request, known address or not, so its
        // presence cannot be used to discover which emails are registered.
        $this->startResendCooldown($email);

        $user = User::where('email', $email)->first();

        if ($user) {
            $otpService->sendCode($user, $request);
        }

        return response()->json([
            'success' => true,
            'message' => 'If the email is registered, we have sent a 6-digit password reset code.',
        ]);
    }

    /**
     * Exchanges a valid code for a new password, then revokes every existing
     * session so a stolen token cannot survive the reset.
     */
    public function resetPassword(ResetPasswordRequest $request, PasswordResetOtpService $otpService): JsonResponse
    {
        $email = (string) $request->validated('email');

        $otpService->verifyCode($email, (string) $request->validated('code'));

        $user = User::where('email', $email)->firstOrFail();

        $user->forceFill([
            'password' => Hash::make((string) $request->validated('password')),
            'remember_token' => Str::random(60),
        ])->save();

        $otpService->consume($email);
        $user->tokens()->delete();
        (new SecurityAuditService)->log('password_reset_completed', $user->id, null, $request);
        event(new PasswordReset($user));

        return response()->json([
            'success' => true,
            'message' => 'Password reset successful.',
        ]);
    }

    private function resendCooldownRemaining(string $email): int
    {
        $expiresAt = Cache::get($this->resendCooldownKey($email));

        return is_int($expiresAt) ? max(0, $expiresAt - now()->getTimestamp()) : 0;
    }

    private function startResendCooldown(string $email): void
    {
        Cache::put(
            $this->resendCooldownKey($email),
            now()->getTimestamp() + self::RESEND_COOLDOWN_SECONDS,
            self::RESEND_COOLDOWN_SECONDS
        );
    }

    private function resendCooldownKey(string $email): string
    {
        return 'password-reset-code:cooldown:'.sha1(strtolower(trim($email)));
    }

    public function verifyEmail(Request $request, $id, $hash): JsonResponse
    {
        $user = User::find($id);

        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), (string) $hash)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid verification link.',
            ], 403);
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        return response()->json([
            'success' => true,
            'message' => 'Email verified successfully.',
        ]);
    }

    public function resendVerificationEmail(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email'],
        ]);

        $user = User::where('email', $data['email'])->first();

        if ($user && ! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
            (new SecurityAuditService)->log('verification_email_resend', $user->id, null, $request);
        }

        return response()->json([
            'success' => true,
            'message' => 'If the account exists and is unverified, a verification email has been sent.',
        ]);
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->update(['password' => Hash::make($request->input('password'))]);
        $user->tokens()->delete();
        (new SecurityAuditService)->log('password_changed', $user->id, null, $request);

        return response()->json([
            'success' => true,
            'message' => 'Password changed successfully.',
        ]);
    }

    public function redirectToGoogle(): RedirectResponse
    {
        return Socialite::driver('google')->redirect();
    }

    public function handleGoogleCallback()
    {
        try {
            $googleUser = Socialite::driver('google')->stateless()->user();

            $user = User::where('email', $googleUser->getEmail())->first();

            if (! $user) {
                $user = User::create([
                    'name' => $googleUser->getName() ?? $googleUser->getNickname() ?? 'User',
                    'email' => $googleUser->getEmail(),
                    'password' => Hash::make(uniqid()),
                    'email_verified_at' => now(),
                ]);
            }

            if (! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
            }

            $token = $user->createToken('api-token')->plainTextToken;

            return response()->json([
                'success' => true,
                'message' => 'Login successful',
                'user' => $user->load(['studentProfile', 'companyProfile']),
                'token' => $token,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Google authentication failed: '.$e->getMessage(),
            ], 401);
        }
    }
}
