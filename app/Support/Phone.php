<?php

namespace App\Support;

/** E0-02: phone numbers in E.164 (+60123456789), as MyInvois requires. Malaysia is the default country. */
final class Phone
{
    /**
     * "03-1234 5678" → "+60312345678", "012-345 6789" → "+60123456789", "+65 6123 4567" → "+6561234567".
     * Returns null when the number is empty or cannot be read as a full international number.
     */
    public static function toE164(?string $phone): ?string
    {
        $phone = trim((string) $phone);
        if ($phone === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);

        $international = match (true) {
            str_starts_with($phone, '+') => $digits,
            str_starts_with($digits, '00') => substr($digits, 2),
            str_starts_with($digits, '60') => $digits,
            str_starts_with($digits, '0') => '60'.substr($digits, 1),
            default => null,
        };

        if ($international === null || ! preg_match('/^[1-9]\d{7,14}$/', $international)) {
            return null;
        }

        // Malaysian numbers: 60 + 8–10 digits, the first of which is not 0.
        if (str_starts_with($international, '60') && ! preg_match('/^60[1-9]\d{7,9}$/', $international)) {
            return null;
        }

        return '+'.$international;
    }
}
