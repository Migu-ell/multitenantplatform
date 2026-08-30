<?php

use App\Support\Philippines\PhilippineMobileNumber;

it('normalizes supported Philippine mobile formats', function (?string $input, ?string $expected): void {
    expect(PhilippineMobileNumber::normalize($input))->toBe($expected);
})->with([
    'optional null' => [null, null],
    'optional empty string' => ['', null],
    'canonical local' => ['09171234567', '09171234567'],
    'formatted local' => ['0917 123 4567', '09171234567'],
    'hyphenated local' => ['0917-123-4567', '09171234567'],
    'parenthesized local' => ['(0917) 123-4567', '09171234567'],
    'canonical international' => ['+639171234567', '09171234567'],
    'formatted international' => ['+63 917 123 4567', '09171234567'],
    'parenthesized international' => ['+63 (917) 123-4567', '09171234567'],
]);

it('rejects unsupported Philippine phone values', function (string $input): void {
    expect(PhilippineMobileNumber::normalize($input))->toBeNull();
})->with([
    'bare country code' => '639171234567',
    'country code plus local zero' => '+6309171234567',
    'missing local zero' => '9171234567',
    'landline' => '0281234567',
    'extension' => '09171234567 ext 5',
    'letters' => '0917123456A',
    'too short' => '0917123456',
    'too long' => '091712345678',
    'unicode digits' => '09١٧١٢٣٤٥٦٧',
    'unicode punctuation' => '0917–123–4567',
    'tab formatting' => "0917\t123\t4567",
    'newline formatting' => "0917\n1234567",
    'repeated punctuation' => '0)))917-----1234567',
    'misplaced parentheses' => '091(7) 123 4567',
]);

it('formats a valid Philippine mobile number as E164', function (): void {
    expect(PhilippineMobileNumber::toE164('0917 123 4567'))->toBe('+639171234567')
        ->and(PhilippineMobileNumber::toE164('+63 917 123 4567'))->toBe('+639171234567')
        ->and(PhilippineMobileNumber::toE164('0281234567'))->toBeNull()
        ->and(PhilippineMobileNumber::toE164(null))->toBeNull();
});
