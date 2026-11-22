<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class PasswordByteLimit implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        // Bcrypt rejects NUL when hashing, but verification accepts the prefix
        // before it. Reject the unsupported byte consistently in every password
        // workflow instead of crashing or authenticating a different string.
        if (str_contains($value, "\0")) {
            $fail('הסיסמה מכילה תו שאינו נתמך. יש לבחור סיסמה אחרת.');

            return;
        }

        // Bcrypt accepts at most 72 bytes. Laravel's max rule counts characters,
        // so Hebrew passwords also need a byte check at creation AND sign-in.
        if (strlen($value) > 72) {
            $fail('הסיסמה ארוכה מדי. יש לבחור סיסמה באורך עד 72 בתים.');
        }
    }
}
