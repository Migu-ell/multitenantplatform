<?php

use App\Console\Commands\ImportLocalSalesSummary;

function parseSalesSummaryRows(string $contents): array
{
    $path = tempnam(sys_get_temp_dir(), 'sales-summary-');
    if ($path === false) {
        throw new RuntimeException('Temporary CSV could not be created.');
    }

    try {
        file_put_contents($path, $contents);

        return (new ReflectionMethod(ImportLocalSalesSummary::class, 'readRows'))
            ->invoke(new ImportLocalSalesSummary, $path);
    } finally {
        unlink($path);
    }
}

function salesSummaryHeader(): string
{
    return '"Sale ID","Date & Time","Cashier / Seller",Subtotal,"Discount %","Discount Amount","Subtotal after Discount","VAT (12%)",Total,"Amount Paid",Change,"VAT Enabled"' . "\n";
}

test('sales summary parser preserves source financial fields and Manila time', function (): void {
    $rows = parseSalesSummaryRows(salesSummaryHeader()
        .'9660,"2026-10-01 14:38:15",geez,"13,850.00",0.00%,-5.00,"13,850.00",0.00,"13,850.00","13,850.00",0.00,No' . "\n");

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['id'])->toBe('9660')
        ->and($rows[0]['sold_at'])->toBe('2026-10-01 06:38:15')
        ->and($rows[0]['total'])->toBe('13850.00')
        ->and($rows[0]['cents'])->toBe(1385000)
        ->and($rows[0]['financials']['Discount Amount'])->toBe('-5.00')
        ->and($rows[0]['financials']['summary_only'])->toBeTrue();
});

test('sales summary parser rejects duplicate sale IDs', function (): void {
    $row = '1,"2026-01-29 01:45:13",duds,15.00,0.00%,0.00,15.00,0.00,15.00,20.00,5.00,No' . "\n";

    expect(fn () => parseSalesSummaryRows(salesSummaryHeader().$row.$row))
        ->toThrow(RuntimeException::class, 'duplicate sale ID');
});

test('sales summary parser rejects invalid dates and amounts', function (): void {
    $badDate = '1,"2026-02-30 01:45:13",duds,15.00,0.00%,0.00,15.00,0.00,15.00,20.00,5.00,No' . "\n";
    $badTotal = '1,"2026-01-29 01:45:13",duds,15.00,0.00%,0.00,15.00,0.00,=SUM(A1),20.00,5.00,No' . "\n";

    expect(fn () => parseSalesSummaryRows(salesSummaryHeader().$badDate))
        ->toThrow(RuntimeException::class, 'timestamp is invalid');
    expect(fn () => parseSalesSummaryRows(salesSummaryHeader().$badTotal))
        ->toThrow(RuntimeException::class, 'amount is invalid');
});
