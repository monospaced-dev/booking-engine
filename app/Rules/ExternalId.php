<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A caller's own identifier for a resource: a JSON integer (legacy callers) or a
 * string of 1-255 characters from [A-Za-z0-9._:-], which covers integers,
 * UUIDs, ULIDs and prefixed ids like "stylist:12". Stored and returned as a
 * string, so the integer 12 and the string "12" are the same identity.
 */
class ExternalId implements ValidationRule
{
    public const PATTERN = '/^[A-Za-z0-9._:-]{1,255}$/D';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_int($value)) {
            return;
        }
        if (! is_string($value) || ! preg_match(self::PATTERN, $value)) {
            $fail('The :attribute must be an integer or 1 to 255 characters of letters, digits, ".", "_", ":" or "-".');
        }
    }

    public static function normalize(int|string $value): string
    {
        return (string) $value;
    }
}
