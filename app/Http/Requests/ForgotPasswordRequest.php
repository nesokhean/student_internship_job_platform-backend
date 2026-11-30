<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ForgotPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Deliberately does not use `exists` so the endpoint cannot be used
            // to enumerate registered email addresses.
            'email' => ['required', 'string', 'email', 'max:255'],
        ];
    }
}
