<?php

namespace App\Notifications;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class MaxContentBytes implements ValidationRule
{
    public const LIMIT = 256 * 1024;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && strlen($value) > self::LIMIT) {
            $fail('The :attribute field may not exceed 256 KiB.');
        }
    }
}
