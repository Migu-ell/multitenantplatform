<?php

use App\Support\CsvExport;

test('CSV export neutralizes spreadsheet formulas and preserves signed decimal amounts', function (): void {
    foreach (['=SUM(A1)', '+CMD()', '-1+2', '@command', "\ttext", "\rtext", '  =1+2'] as $value) {
        expect(CsvExport::cell($value))->toBe("'".$value);
    }
    expect(CsvExport::cell('-10.25'))->toBe('-10.25')
        ->and(CsvExport::cell('0.00'))->toBe('0.00')
        ->and(CsvExport::cell('00012'))->toBe("'00012")
        ->and(CsvExport::cell(null))->toBe('');
});
