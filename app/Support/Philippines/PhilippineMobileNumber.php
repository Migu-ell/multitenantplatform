<?php

namespace App\Support\Philippines;

final class PhilippineMobileNumber
{
    private const CANONICAL_PATTERN = '/\A09[0-9]{9}\z/D';

    private const E164_PATTERN = '/\A\+639[0-9]{9}\z/D';

    private const FORMATTED_PATTERN = '/\A(?:(?:09[0-9]{2}|\(09[0-9]{2}\))[ -][0-9]{3}[ -][0-9]{4}|\+63[ -](?:9[0-9]{2}|\(9[0-9]{2}\))[ -][0-9]{3}[ -][0-9]{4})\z/D';

    public static function normalize(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (preg_match(self::CANONICAL_PATTERN, $value) !== 1
            && preg_match(self::E164_PATTERN, $value) !== 1
            && preg_match(self::FORMATTED_PATTERN, $value) !== 1
        ) {
            return null;
        }

        $unformatted = str_replace([' ', '-', '(', ')'], '', $value);

        if (str_starts_with($unformatted, '09')) {
            return $unformatted;
        }

        return '0'.substr($unformatted, 3);
    }

    public static function toE164(?string $value): ?string
    {
        $normalized = self::normalize($value);

        return $normalized === null
            ? null
            : '+63'.substr($normalized, 1);
    }
}
