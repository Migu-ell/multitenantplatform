<?php

use App\Support\Sales\OrderReference;
use Carbon\CarbonImmutable;

test('order references use Manila sale date and padded base36 IDs', function (string $id, string $expected): void {
    $soldAt = CarbonImmutable::parse('2026-10-08 16:30:00', 'UTC');
    expect(OrderReference::format($id, $soldAt))->toBe('ORD-20261009-'.$expected)
        ->and(OrderReference::saleId('ORD-20261009-'.$expected))->toBe($id);
})->with([
    'first' => ['1', '000001'],
    'last single digit' => ['35', '00000Z'],
    'first two digits' => ['36', '000010'],
    'letter in second place' => ['46', '00001A'],
    'unsigned bigint maximum' => ['18446744073709551615', '3W5E11264SGSF'],
]);

test('copied references normalize case hash prefix and whitespace', function (): void {
    expect(OrderReference::normalize('  # ord-20261009-00001a  '))->toBe('ORD-20261009-00001A')
        ->and(OrderReference::saleId('  # ord-20261009-00001a  '))->toBe('46');
});

test('a legacy sale without a recorded date uses an explicit undated reference', function (): void {
    expect(OrderReference::format('46', null))->toBe('ORD-UNDATED-00001A')
        ->and(OrderReference::saleId('ORD-UNDATED-00001A'))->toBe('46');
});

test('invalid sale IDs and malformed or oversized references are rejected', function (): void {
    $soldAt = CarbonImmutable::parse('2026-10-09', 'Asia/Manila');
    foreach (['0', '01', '-1', '18446744073709551616', str_repeat('9', 100)] as $id) {
        expect(fn () => OrderReference::format($id, $soldAt))->toThrow(InvalidArgumentException::class);
    }
    foreach (['', 'ORD-20261009-000000', 'ORD-20261009-0000010', 'ORD-20261009-'.str_repeat('Z', 13), 'ORD-20261009-'.str_repeat('A', 100), 'INV-20261009-000001'] as $reference) {
        expect(OrderReference::saleId($reference))->toBeNull();
    }
});
