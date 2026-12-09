<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A Syrian number (mobile or landline, local or +963 / 00963 form) or an
 * international E.164 number. Spaces, dashes, dots and brackets are ignored.
 */
class PhoneNumber implements ValidationRule
{
    public static function isValid(string $value): bool
    {
        $n = preg_replace('/[\s\-\.\(\)]/', '', $value) ?? '';

        return (bool) preg_match(
            '/^(?:09\d{8}|0[1-8]\d{7,8}|(?:\+|00)963(?:9\d{8}|[1-8]\d{7,8})|(?:\+|00)[1-9]\d{7,14})$/',
            $n
        );
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::isValid($value)) {
            $fail('رقم الهاتف غير صالح. استخدم رقماً سورياً (09xxxxxxxx أو +9639xxxxxxxx) أو رقماً دولياً يبدأ بـ +');
        }
    }
}
