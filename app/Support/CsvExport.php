<?php

namespace App\Support;

class CsvExport
{
    public static function cell(mixed $value): string
    {
        $text = (string) ($value ?? '');
        if (preg_match('/^[\x00-\x20]*[=+@-]/', $text) && ! is_numeric($text)) {
            return "'".$text;
        }
        if (preg_match('/^[\t\r\n]/', $text) || preg_match('/^0[0-9]+$/', $text)) {
            return "'".$text;
        }

        return $text;
    }

    public static function writeRow($stream, array $values): void
    {
        fputcsv($stream, array_map(self::cell(...), $values), ',', '"', '');
    }
}
