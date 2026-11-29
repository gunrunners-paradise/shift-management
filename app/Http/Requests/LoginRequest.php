<?php

namespace App\Http\Requests;

use App\Rules\PasswordByteLimit;
use App\Services\LoginAttemptLimiter;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->username)) {
            $this->merge(['username' => Str::lower(trim($this->username))]);
        }
    }

    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:60'],
            'password' => ['required', 'string', 'max:72', new PasswordByteLimit],
        ];
    }

    /**
     * Authenticate an active account with two short-lived rate limits.
     * Both invalid and disabled accounts receive the same credentials error.
     */
    public function authenticate(LoginAttemptLimiter $limiter): void
    {
        if (! $limiter->attempt($this, $this->verifyCredentials(...))) {
            throw ValidationException::withMessages([
                'username' => 'שם המשתמש או הסיסמה שגויים, או שהחשבון אינו פעיל.',
            ]);
        }

        // Bind this session to the version that was actually authenticated.
        $this->session()->put('auth_session_version', $this->user()->session_version);
    }

    private function verifyCredentials(?int $accountId): bool
    {
        try {
            // A username can be reused during the limiter wait. An unknown or
            // deleted ID cannot authenticate a replacement account on its budget.
            return Auth::attempt([
                'id' => $accountId,
                'username' => $this->username,
                'password' => $this->password,
                'is_active' => true,
            ]);
        } catch (AuthenticationException) {
            // A password change or account revocation overtook the login rehash.
            return false;
        }
    }
}
