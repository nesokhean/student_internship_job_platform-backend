<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Auth throttling stays strict in production and testing. In the local
        // environment the caps are raised so a developer can register and log in
        // repeatedly while testing without tripping the limiter.
        $maxAttempts = fn (int $productionMax): int => $this->app->environment('local') ? 1000 : $productionMax;

        RateLimiter::for('login', function (Request $request) use ($maxAttempts) {
            $email = strtolower(trim($request->input('email', '')));

            return Limit::perMinute($maxAttempts(5))->by($email.'|'.$request->ip())->response(function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many login attempts. Please try again after 1 minute.',
                ], 429, $headers);
            });
        });

        RateLimiter::for('google', function (Request $request) use ($maxAttempts) {
            return Limit::perMinute($maxAttempts(10))->by($request->ip())->response(function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many sign-in attempts. Please try again later.',
                ], 429, $headers);
            });
        });

        RateLimiter::for('register', function (Request $request) use ($maxAttempts) {
            return Limit::perHour($maxAttempts(3))->by($request->ip())->response(function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many accounts created from this IP address. Please try again later.',
                ], 429, $headers);
            });
        });

        RateLimiter::for('auth.sensitive', function (Request $request) use ($maxAttempts) {
            $key = $request->ip();
            if ($request->has('email')) {
                $key = strtolower(trim($request->input('email'))).'|'.$request->ip();
            }

            return Limit::perMinute($maxAttempts(3))->by($key)->response(function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many requests. Please try again later.',
                ], 429, $headers);
            });
        });

        RateLimiter::for('verification-resend', function (Request $request) use ($maxAttempts) {
            $email = strtolower(trim((string) $request->input('email')));
            $response = function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many requests. Please try again later.',
                ], 429, $headers);
            };

            return [
                Limit::perMinute($maxAttempts(3))->by('email:'.$email)->response($response),
                Limit::perMinute($maxAttempts(10))->by('ip:'.$request->ip())->response($response),
            ];
        });

        RateLimiter::for('password.email', function (Request $request) use ($maxAttempts) {
            $email = strtolower(trim((string) $request->input('email')));
            $response = function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many requests. Please try again later.',
                ], 429, $headers);
            };

            return [
                Limit::perMinute($maxAttempts(3))->by('email:'.$email)->response($response),
                Limit::perMinute($maxAttempts(10))->by('ip:'.$request->ip())->response($response),
            ];
        });

        RateLimiter::for('password.reset', function (Request $request) use ($maxAttempts) {
            $email = strtolower(trim((string) $request->input('email')));
            $response = function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many requests. Please try again later.',
                ], 429, $headers);
            };

            return [
                Limit::perMinute($maxAttempts(10))->by('email:'.$email)->response($response),
                Limit::perMinute($maxAttempts(20))->by('ip:'.$request->ip())->response($response),
            ];
        });

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip());
        });
    }
}
