<?php

declare(strict_types=1);

namespace App\Support\Sales;

use Carbon\CarbonInterface;
use InvalidArgumentException;

final class OrderReference
{
    private const DIGITS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private const MAX_ID = '18446744073709551615';

    public static function format(string $saleId, ?CarbonInterface $soldAt): string
    {
        if (! self::validId($saleId)) {
            throw new InvalidArgumentException('An order reference requires a persisted sale ID.');
        }

        $date = $soldAt?->copy()->setTimezone('Asia/Manila')->format('Ymd') ?? 'UNDATED';

        return 'ORD-'.$date.'-'.str_pad(self::encode($saleId), 6, '0', STR_PAD_LEFT);
    }

    public static function normalize(string $value): string
    {
        return strtoupper(preg_replace('/\s+/', '', ltrim(trim($value), '#')) ?? '');
    }

    public static function saleId(string $reference): ?string
    {
        $reference = self::normalize($reference);
        if (preg_match('/\AORD-(?:[0-9]{8}|UNDATED)-([0-9A-Z]{6,13})\z/', $reference, $matches) !== 1) {
            return null;
        }
        $decimal = '0';
        foreach (str_split($matches[1]) as $character) {
            $carry = strpos(self::DIGITS, $character);
            $result = '';
            foreach (array_reverse(str_split($decimal)) as $digit) {
                $value = (int) $digit * 36 + $carry;
                $result = ($value % 10).$result;
                $carry = intdiv($value, 10);
            }
            while ($carry > 0) {
                $result = ($carry % 10).$result;
                $carry = intdiv($carry, 10);
            }
            $decimal = ltrim($result, '0') ?: '0';
            if (strlen($decimal) > 20 || (strlen($decimal) === 20 && strcmp($decimal, self::MAX_ID) > 0)) {
                return null;
            }
        }

        return self::validId($decimal) && str_pad(self::encode($decimal), 6, '0', STR_PAD_LEFT) === $matches[1] ? $decimal : null;
    }

    private static function encode(string $decimal): string
    {
        $encoded = '';
        while ($decimal !== '0') {
            $quotient = '';
            $remainder = 0;
            foreach (str_split($decimal) as $digit) {
                $remainder = $remainder * 10 + (int) $digit;
                $part = intdiv($remainder, 36);
                if ($quotient !== '' || $part > 0) {
                    $quotient .= $part;
                }
                $remainder %= 36;
            }
            $encoded = self::DIGITS[$remainder].$encoded;
            $decimal = $quotient !== '' ? $quotient : '0';
        }

        return $encoded;
    }

    private static function validId(string $id): bool
    {
        return preg_match('/\A[1-9][0-9]{0,19}\z/', $id) === 1
            && (strlen($id) < 20 || strcmp($id, self::MAX_ID) <= 0);
    }
}
