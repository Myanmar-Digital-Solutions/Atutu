<?php

namespace App\Modules\Shared\Support;

final class ContactPhone
{
    /**
     * Convert a phone number from a device address book into the same E.164
     * format used for Atutu account phones.
     */
    public static function toE164(string $value, string $defaultCountryCode = '95'): ?string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        $country = preg_replace('/\D+/', '', $defaultCountryCode) ?? '';

        if ($digits === '' || $country === '') {
            return null;
        }

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = $country.substr($digits, 1);
        } elseif (strlen($digits) <= 10 && ! str_starts_with($digits, $country)) {
            $digits = $country.$digits;
        }

        if (strlen($digits) < 8 || strlen($digits) > 15) {
            return null;
        }

        return '+'.$digits;
    }
}
