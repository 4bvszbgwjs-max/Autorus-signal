<?php

namespace App\Notifications;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class MaxContentBytes implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && strlen($value) > 256 * 1024) {
            $fail('The :attribute field may not exceed 256 KiB.');
        }
    }
}
