<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class GoogleIdentityService
{
    private const TOKEN_INFO_ENDPOINT = 'https://oauth2.googleapis.com/tokeninfo';

    /**
     * Validate a Google Identity Services ID token and return its trusted claims.
     *
     * Google's tokeninfo endpoint verifies the token signature, issuer and
     * expiry. The audience and verified-email checks stay here because they
     * decide whether the credential is usable for this application.
     *
     * @return array{email: string, name: ?string}
     *
     * @throws ValidationException when the credential is invalid for this app.
     */
    public function verify(string $idToken): array
    {
        try {
            $response = Http::connectTimeout(3)
                ->timeout(5)
                ->acceptJson()
                ->get(self::TOKEN_INFO_ENDPOINT, ['id_token' => $idToken]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages([
                'credential' => ['We could not reach Google to verify your sign-in. Please try again.'],
            ]);
        }

        $claims = $response->successful() ? $response->json() : null;

        if (! is_array($claims) || empty($claims['email'])) {
            throw ValidationException::withMessages([
                'credential' => ['The Google sign-in could not be verified. Please try again.'],
            ]);
        }

        if (($claims['aud'] ?? null) !== config('services.google.client_id')) {
            throw ValidationException::withMessages([
                'credential' => ['The Google sign-in could not be verified. Please try again.'],
            ]);
        }

        if (filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN) !== true) {
            throw ValidationException::withMessages([
                'credential' => ['Your Google email address is not verified.'],
            ]);
        }

        return [
            'email' => (string) $claims['email'],
            'name' => isset($claims['name']) ? (string) $claims['name'] : null,
        ];
    }
}
