<?php

use App\Exceptions\Imports\InventoryImportException;
use App\Services\HistoricalImports\HistoricalImportParser;
use App\Services\Imports\Adapters\CessnetSqlInventoryImportAdapter;
use App\Services\Imports\Readers\SafeXlsxInventoryReader;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->historyRoot = storage_path('framework/testing/history-'.Str::lower(Str::random(12)));
    File::ensureDirectoryExists($this->historyRoot);
});

afterEach(function (): void {
    File::deleteDirectory($this->historyRoot);
});

function historicalSource(string $root, string $name, string $contents): InventoryImportSource
{
    $path = $root.'/'.$name;
    file_put_contents($path, $contents);

    return new InventoryImportSource($path, $name, $root);
}

test('mapped sales preserve line identity and convert shop-local timestamps to UTC', function (): void {
    $csv = "External,Line,When,Stock,Qty,Price,Total,Tender,Subtotal,Discount,Tax,Line total\n"
        ."s-1,l-1,2026-08-01 12:00:00,SKU-A,2,10.00,19.00,20.00,20.00,2.00,1.00,20.00\n";
    $source = historicalSource($this->historyRoot, 'sales.csv', $csv);
    $mapping = ['source_id' => 'External', 'line_id' => 'Line', 'sold_at' => 'When', 'sku' => 'Stock',
        'quantity' => 'Qty', 'unit_price' => 'Price', 'total' => 'Total', 'paid' => 'Tender',
        'subtotal' => 'Subtotal', 'discount' => 'Discount', 'tax' => 'Tax', 'line_total' => 'Line total'];

    $parser = new HistoricalImportParser;
    expect($parser->inspect($source, 'sales')['headers'])->toContain('External');
    $dataset = $parser->parse($source, 'sales', 'Asia/Manila', $mapping);
    expect($dataset->isValid())->toBeTrue()
        ->and($dataset->records[0]['sold_at'])->toBe('2026-08-01 04:00:00.000')
        ->and($dataset->records[0]['lines'][0]['source_line_id'])->toBe('l-1')
        ->and($dataset->records[0]['change'])->toBe('1.00');
});

test('malformed optional money and impossible dates are errors', function (): void {
    $source = historicalSource($this->historyRoot, 'bad.csv', "source_id,sold_at,sku,quantity,unit_price,total,paid,discount\n"
        ."a,2026-02-31 09:00:00,SKU-A,1,10.00,10.00,10.00,garbage\n");
    $dataset = (new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila');
    expect($dataset->isValid())->toBeFalse()
        ->and(array_column($dataset->errors, 'field'))->toContain('sold_at', 'discount');
});

test('explicit blank optional mappings exclude same-name source columns', function (): void {
    $sale = historicalSource($this->historyRoot, 'blank-labor.csv', "source_id,sold_at,sku,quantity,unit_price,total,paid,labor\n"
        ."s-1,2026-08-01 12:00:00,SKU-A,1,10.00,10.00,10.00,bad\n");
    $parser = new HistoricalImportParser;
    expect($parser->parse($sale, 'sales', 'Asia/Manila')->isValid())->toBeFalse();
    $dataset = $parser->parse($sale, 'sales', 'Asia/Manila', ['labor' => '']);
    expect($dataset->isValid())->toBeTrue()->and($dataset->records[0]['labor'])->toBe('0.00');

    $repair = historicalSource($this->historyRoot, 'blank-customer.csv', "source_id,device,technician_email,status,created_at,customer_email\n"
        ."r-1,Device A,tech@example.test,pending,2026-08-01 12:00:00,bad\n");
    expect($parser->parse($repair, 'repairs', 'Asia/Manila')->isValid())->toBeFalse();
    $dataset = $parser->parse($repair, 'repairs', 'Asia/Manila', ['customer_email' => '']);
    expect($dataset->isValid())->toBeTrue()->and($dataset->records[0]['customer_email'])->toBeNull();
});

test('repeated sale headers must agree and line identifiers must be unique', function (): void {
    $source = historicalSource($this->historyRoot, 'repeat.csv', "source_id,line_id,sold_at,sku,quantity,unit_price,total,paid\n"
        ."a,l,2026-08-01 10:00:00,SKU-A,1,10.00,20.00,20.00\n"
        ."a,l,2026-08-01 10:00:00,SKU-B,1,10.00,21.00,21.00\n");
    $dataset = (new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila');
    expect($dataset->isValid())->toBeFalse()
        ->and(array_column($dataset->errors, 'code'))->toContain('inconsistent_sale_header', 'duplicate_line_id');
});

test('repair identifiers are unique and completion cannot precede creation', function (): void {
    $source = historicalSource($this->historyRoot, 'repairs.csv', "source_id,device,technician_email,status,created_at,completed_at\n"
        ."r-1,Device A,tech@example.test,completed,2026-08-02 10:00:00,2026-08-01 10:00:00\n"
        ."r-1,Device B,tech@example.test,pending,2026-08-02 10:00:00,\n");
    $dataset = (new HistoricalImportParser)->parse($source, 'repairs', 'Asia/Manila');
    expect($dataset->isValid())->toBeFalse();
});

function historicalSql(array $sales, array $items): string
{
    $schemas = [
        'categories' => ['id', 'name'],
        'products' => ['id', 'sku', 'name', 'price', 'stock', 'created_at', 'category', 'uom', 'alt_uom', 'alt_factor', 'alt_price', 'cost', 'critical_stock'],
        'sales' => ['id', 'total', 'seller', 'amount_paid', 'vat_amount', 'created_at', 'subtotal', 'discount_pct', 'discount_amount', 'subtotal_after_discount', 'vat', 'paid', 'change_amount', 'vat_enabled'],
        'sales_items' => ['id', 'sale_id', 'product_id', 'sku', 'name', 'qty', 'price', 'line_total', 'uom', 'unit_price'],
    ];
    $sql = "BEGIN TRANSACTION;\n";
    foreach ($schemas as $name => $columns) {
        $sql .= 'CREATE TABLE "'.$name.'" ('."\n".implode(",\n", array_map(
            static fn (string $column): string => '"'.$column.'" TEXT', $columns,
        ))."\n);\n";
    }

    return $sql."INSERT INTO \"categories\" VALUES (1,'Parts');\n"
        ."INSERT INTO \"products\" VALUES (1,'SKU-A','Synthetic O''Brien part',10,10,'2026-01-01','Parts','piece',NULL,1,NULL,5,1);\n"
        .implode("\n", $sales)."\n".implode("\n", $items)."\nCOMMIT;\n";
}

function withSyntheticQuotations(string $sql, array $quotations): string
{
    $columns = ['id', 'quote_no', 'customer', 'validity', 'notes', 'discount', 'labor', 'subtotal', 'total', 'status', 'created_at', 'inclusive', 'terms', 'sale_id'];
    $schema = 'CREATE TABLE "quotations" ('."\n".implode(",\n", array_map(
        static fn (string $column): string => '"'.$column.'" TEXT', $columns,
    ))."\n);\n";

    return str_replace("COMMIT;\n", $schema.implode("\n", $quotations)."\nCOMMIT;\n", $sql);
}

test('fixed SQL literal adapter retains VAT and paid tender without executing unrelated inserts', function (): void {
    $sale = "INSERT INTO \"sales\" VALUES (1,19,'O''Brien',0,1,'2026-08-01 12:00:00',20,10,2,18,1,20,1,1);";
    $item = "INSERT INTO \"sales_items\" VALUES (1,1,1,'SKU-A','Synthetic O''Brien part',2,10,20,'piece',10);";
    $source = historicalSource($this->historyRoot, 'synthetic.sql', historicalSql([$sale], [$item]));
    $dataset = (new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila');
    expect($dataset->isValid())->toBeTrue()
        ->and($dataset->products)->toHaveCount(1)
        ->and($dataset->records[0]['tax'])->toBe('1.00')
        ->and($dataset->records[0]['paid'])->toBe('20.00')
        ->and($dataset->records[0]['cashier_name'])->toBe("O'Brien")
        ->and($dataset->records[0]['lines'][0]['name'])->toBe("Synthetic O'Brien part");
});

test('verified quotation labor reconciles a linked synthetic sale without staging customer fields', function (): void {
    $sale = "INSERT INTO \"sales\" VALUES (1,25,'Cashier',0,0,'2026-08-01 12:00:00',20,0,0,20,0,25,0,0);";
    $item = "INSERT INTO \"sales_items\" VALUES (1,1,1,'SKU-A','Synthetic part',2,10,20,'piece',10);";
    $quote = "INSERT INTO \"quotations\" VALUES (9,'Q-9','Private synthetic customer',NULL,'Private note',0,5,20,25,'converted','2026-07-31',0,NULL,1);";
    $source = historicalSource($this->historyRoot, 'labor.sql', withSyntheticQuotations(historicalSql([$sale], [$item]), [$quote]));

    $dataset = (new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila');
    expect($dataset->isValid())->toBeTrue()
        ->and($dataset->records[0]['labor'])->toBe('5.00')
        ->and(json_encode($dataset))->not->toContain('Private synthetic customer', 'Private note');
});

test('quotation links must identify one existing sale and carry valid labor', function (): void {
    $sale = "INSERT INTO \"sales\" VALUES (1,25,'Cashier',0,0,'2026-08-01 12:00:00',20,0,0,20,0,25,0,0);";
    $item = "INSERT INTO \"sales_items\" VALUES (1,1,1,'SKU-A','Synthetic part',2,10,20,'piece',10);";
    $quotes = [
        "INSERT INTO \"quotations\" VALUES (9,'Q-9',NULL,NULL,NULL,0,5,20,25,'converted','2026-07-31',0,NULL,1);",
        "INSERT INTO \"quotations\" VALUES (10,'Q-10',NULL,NULL,NULL,0,5,20,25,'converted','2026-07-31',0,NULL,1);",
        "INSERT INTO \"quotations\" VALUES (11,'Q-11',NULL,NULL,NULL,0,5,20,25,'converted','2026-07-31',0,NULL,999);",
        "INSERT INTO \"quotations\" VALUES (12,'Q-12',NULL,NULL,NULL,0,'bad',20,25,'converted','2026-07-31',0,NULL,1);",
    ];
    $source = historicalSource($this->historyRoot, 'bad-links.sql', withSyntheticQuotations(historicalSql([$sale], [$item]), $quotes));
    $dataset = (new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila');

    expect($dataset->isValid())->toBeFalse()
        ->and(array_column($dataset->errors, 'code'))->toContain('ambiguous_quotation_link', 'invalid_quotation_link');
});

test('quotation labor is validated directly and cannot be inferred from a sale total', function (): void {
    $sale = "INSERT INTO \"sales\" VALUES (1,25,'Cashier',0,0,'2026-08-01 12:00:00',20,0,0,20,0,25,0,0);";
    $item = "INSERT INTO \"sales_items\" VALUES (1,1,1,'SKU-A','Synthetic part',2,10,20,'piece',10);";
    $base = historicalSql([$sale], [$item]);
    $source = historicalSource($this->historyRoot, 'unlinked-labor.sql', $base);
    expect(array_column((new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila')->errors, 'code'))
        ->toContain('amount_mismatch');

    $badLabor = "INSERT INTO \"quotations\" VALUES (9,'Q-9',NULL,NULL,NULL,0,'bad',20,25,'converted','2026-07-31',0,NULL,1);";
    $source = historicalSource($this->historyRoot, 'invalid-labor.sql', withSyntheticQuotations($base, [$badLabor]));
    expect(array_column((new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila')->errors, 'code'))
        ->toContain('invalid_amount', 'amount_mismatch');
});

test('SQL history rejects missing product references and malformed arithmetic', function (): void {
    $sale = "INSERT INTO \"sales\" VALUES (1,19,'Cashier',0,1,'2026-08-01 12:00:00',20,10,2,18,1,20,1,1);";
    $item = "INSERT INTO \"sales_items\" VALUES (1,1,99,NULL,'Synthetic unknown',2,10,20,'piece',10);";
    $source = historicalSource($this->historyRoot, 'unmatched.sql', historicalSql([$sale], [$item]));
    $dataset = (new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila');
    expect($dataset->isValid())->toBeFalse()
        ->and(array_column($dataset->errors, 'code'))->toContain('missing_product', 'missing_product_key');
});

test('quoted SQL semicolons stay literal and executable statements are rejected', function (): void {
    $sale = "INSERT INTO \"sales\" VALUES (1,19,'O''Brien; synthetic',0,1,'2026-08-01 12:00:00',20,10,2,18,1,20,1,1);";
    $item = "INSERT INTO \"sales_items\" VALUES (1,1,1,'SKU-A','Synthetic O''Brien; part',2,10,20,'piece',10);";
    $source = historicalSource($this->historyRoot, 'quoted.sql', historicalSql([$sale], [$item]));
    expect((new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila')->isValid())->toBeTrue();

    $unsafe = historicalSource($this->historyRoot, 'unsafe.sql', historicalSql([$sale], [$item]).'DROP TABLE "sales";');
    expect(fn () => (new HistoricalImportParser)->parse($unsafe, 'sales', 'Asia/Manila'))
        ->toThrow(RuntimeException::class, 'unsupported_sql_statement');
});

test('seventy two synthetic dated sales remain distinct for forecast history', function (): void {
    $csv = "source_id;sold_at;sku;quantity;unit_price;total;paid\n";
    for ($day = 0; $day < 72; $day++) {
        $date = (new DateTimeImmutable('2026-06-01 12:00:00'))->modify('+'.$day.' days')->format('Y-m-d H:i:s');
        $csv .= "sale-{$day};{$date};SKU-A;1;10.00;10.00;10.00\n";
    }
    $source = historicalSource($this->historyRoot, 'forecast.csv', $csv);
    $dataset = (new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila');
    expect($dataset->isValid())->toBeTrue()
        ->and($dataset->records)->toHaveCount(72)
        ->and(count(array_unique(array_column($dataset->records, 'sold_at'))))->toBe(72);
});

test('record ceiling rejects excess sales before normalizing the batch', function (): void {
    config()->set('imports.history.max_records', 2);
    $source = historicalSource($this->historyRoot, 'ceiling.csv', "source_id,sold_at,sku,quantity,unit_price,total,paid\n"
        ."a,2026-08-01 12:00:00,SKU-A,1,10.00,10.00,10.00\n"
        ."b,2026-08-01 12:00:00,SKU-A,1,10.00,10.00,10.00\n"
        ."c,2026-08-01 12:00:00,SKU-A,1,10.00,10.00,10.00\n");
    $dataset = (new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila');
    expect($dataset->isValid())->toBeFalse()
        ->and($dataset->records)->toBe([])
        ->and($dataset->errors[0]['code'])->toBe('record_limit');
});

test('history SQL uses history bounds while ordinary inventory retains inventory bounds', function (): void {
    config()->set('imports.inventory.max_file_bytes', 200);
    config()->set('imports.inventory.max_rows', 1);
    $sale = "INSERT INTO \"sales\" VALUES (1,10,'Cashier',0,0,'2026-08-01 12:00:00',10,0,0,10,0,10,0,0);";
    $item = "INSERT INTO \"sales_items\" VALUES (1,1,1,'SKU-A','Synthetic part',1,10,10,'piece',10);";
    $source = historicalSource($this->historyRoot, 'history-limits.sql', historicalSql([$sale], [$item]));

    expect((new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila')->isValid())->toBeTrue();
    expect(fn () => (new CessnetSqlInventoryImportAdapter)->parse($source))
        ->toThrow(InventoryImportException::class);
});

test('history XLSX cell guard rejects a dense sheet before load without changing inventory defaults', function (): void {
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->fromArray([
        ['source_id', 'sold_at', 'sku', 'quantity', 'unit_price', 'total', 'paid'],
        ['s-1', '2026-08-01 12:00:00', 'SKU-A', '1', '10.00', '10.00', '10.00'],
    ]);
    $path = $this->historyRoot.'/dense.xlsx';
    (new Xlsx($spreadsheet))->save($path);
    $spreadsheet->disconnectWorksheets();
    $source = new InventoryImportSource($path, 'dense.xlsx', $this->historyRoot);
    config()->set('imports.history.xlsx.max_loaded_cells', 13);

    expect(fn () => (new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila'))
        ->toThrow(InventoryImportException::class);
    expect((new SafeXlsxInventoryReader)->read($source)->rows)->toHaveCount(1);
});
