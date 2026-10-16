<?php

use App\Exceptions\Imports\InventoryImportException;
use App\Http\Requests\Tenant\ImportProductsRequest;
use App\Services\Imports\Adapters\CessnetSqlInventoryImportAdapter;
use App\Services\Imports\Adapters\XlsxInventoryImportAdapter;
use App\Services\Imports\CanonicalInventoryDatasetFactory;
use App\Services\Imports\InventoryHeaderAliasMapper;
use App\Services\Imports\Readers\SafeCsvInventoryReader;
use App\Services\Imports\Readers\SafeXlsxInventoryReader;
use App\ValueObjects\Imports\InventoryImportSource;
use App\ValueObjects\Imports\TabularImportData;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->fixtureRoot = storage_path('framework/testing/inventory-import-'.Str::lower(Str::random(12)));
    File::ensureDirectoryExists($this->fixtureRoot);
});

afterEach(function (): void {
    File::deleteDirectory($this->fixtureRoot);
});

test('csv reader accepts utf8 bom delimiters escaped quotes and quoted multiline cells', function (string $delimiter): void {
    $csv = "\xEF\xBB\xBFsku{$delimiter}name{$delimiter}price\r\n"
        ."ITEM-1{$delimiter}\"Fake \"\"Workshop\"\"\nCable\"{$delimiter}12.50\r\n";
    $source = csvSource($this->fixtureRoot, $csv);

    $data = app(SafeCsvInventoryReader::class)->read($source);

    expect($data->headers)->toBe(['sku', 'name', 'price'])
        ->and($data->rows)->toHaveCount(1)
        ->and($data->rows[0]['row'])->toBe(2)
        ->and($data->rows[0]['values'])->toBe(['ITEM-1', "Fake \"Workshop\"\nCable", '12.50']);
})->with([',', ';', "\t"]);

test('csv reader rejects formula-like cells after leading whitespace', function (string $formula): void {
    $source = csvSource($this->fixtureRoot, "sku,name,price\nITEM-1, {$formula},12.50\n");

    expect(fn () => app(SafeCsvInventoryReader::class)->read($source))
        ->toThrow(InventoryImportException::class, 'Spreadsheet formulas are not allowed');
})->with(['=1+1', '+cmd', '-cmd', '@cmd']);

test('csv reader rejects header-only invalid encoding and configured bounds', function (): void {
    $headerOnly = csvSource($this->fixtureRoot, "sku,name,price\n", 'header.csv');
    expect(fn () => app(SafeCsvInventoryReader::class)->read($headerOnly))
        ->toThrow(InventoryImportException::class, 'no supported inventory records');

    $invalid = $this->fixtureRoot.'/invalid.csv';
    file_put_contents($invalid, "sku,name,price\nITEM-1,\xFF,1.00\n");
    expect(fn () => new InventoryImportSource($invalid, 'invalid.csv', $this->fixtureRoot))
        ->toThrow(InventoryImportException::class, 'UTF-8');

    config()->set('imports.inventory.max_rows', 1);
    $tooMany = csvSource($this->fixtureRoot, "sku,name,price\nA,Fake A,1.00\nB,Fake B,2.00\n", 'rows.csv');
    expect(fn () => app(SafeCsvInventoryReader::class)->read($tooMany))
        ->toThrow(InventoryImportException::class, 'more rows');

    config()->set('imports.inventory.max_rows', 5_000);
    config()->set('imports.inventory.max_line_bytes', 20);
    $tooWide = csvSource($this->fixtureRoot, "sku,name,price\nA,".str_repeat('x', 30).",1.00\n", 'wide.csv');
    expect(fn () => app(SafeCsvInventoryReader::class)->read($tooWide))
        ->toThrow(InventoryImportException::class, 'cell exceeds');
});

test('pilot csv row boundary accepts 500 records and rejects the next record', function (): void {
    config()->set('imports.inventory.max_rows', 500);
    $csv = "sku,name,price\n";
    for ($row = 1; $row <= 500; $row++) {
        $csv .= "PILOT-{$row},Synthetic item {$row},1.00\n";
    }
    expect(app(SafeCsvInventoryReader::class)->read(csvSource($this->fixtureRoot, $csv, 'limit.csv'))->rows)
        ->toHaveCount(500);
    expect(fn () => app(SafeCsvInventoryReader::class)->read(csvSource(
        $this->fixtureRoot, $csv."PILOT-501,Synthetic extra,1.00\n", 'over.csv',
    )))->toThrow(InventoryImportException::class, 'more rows');
});

test('pilot upload and parser enforce the same two megabyte bound with accurate feedback', function (): void {
    config()->set('imports.inventory.max_file_bytes', 2 * 1024 * 1024);
    $contents = "sku,name,price\n".str_repeat('x', 2 * 1024 * 1024);
    $request = new ImportProductsRequest;
    $validator = Validator::make([
        'upload_token' => (string) Str::uuid(),
        'inventory_file' => UploadedFile::fake()->createWithContent('oversize.csv', $contents),
    ], $request->rules(), $request->messages());
    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->get('inventory_file'))->toContain('The inventory file must not be larger than 2 MB.');
    expect(fn () => app(SafeCsvInventoryReader::class)->read(csvSource($this->fixtureRoot, $contents)))
        ->toThrow(InventoryImportException::class, 'supported size limit');
});

test('pilot xlsx archive expansion is bounded before worksheet loading', function (): void {
    config()->set('imports.inventory.xlsx.max_uncompressed_bytes', 8 * 1024 * 1024);
    config()->set('imports.inventory.xlsx.max_compression_ratio', 10_000);
    $path = $this->fixtureRoot.'/expansion.xlsx';
    createWorkbook($path, ['Inventory' => [['sku', 'name', 'price'], ['PILOT-1', 'Synthetic', '1.00']]]);
    $archive = new ZipArchive;
    expect($archive->open($path))->toBeTrue();
    $archive->addFromString('xl/pilot-padding.bin', str_repeat('x', 8 * 1024 * 1024));
    $archive->close();
    expect(fn () => app(SafeXlsxInventoryReader::class)->read(
        new InventoryImportSource($path, 'expansion.xlsx', $this->fixtureRoot),
    ))->toThrow(InventoryImportException::class, 'security check');
});

test('source requires a confined regular file with matching extension mime and signature', function (): void {
    $outsideRoot = storage_path('framework/testing/outside-'.Str::lower(Str::random(12)));
    File::ensureDirectoryExists($outsideRoot);
    $outside = $outsideRoot.'/source.csv';
    file_put_contents($outside, "sku,name,price\nA,Fake,1.00\n");

    try {
        expect(fn () => new InventoryImportSource($outside, 'source.csv', $this->fixtureRoot))
            ->toThrow(InventoryImportException::class, 'outside the permitted');

        $inside = $this->fixtureRoot.'/inside.csv';
        file_put_contents($inside, "sku,name,price\nA,Fake,1.00\n");
        $link = $this->fixtureRoot.'/linked.csv';
        symlink($inside, $link);
        expect(fn () => new InventoryImportSource($link, 'linked.csv', $this->fixtureRoot))
            ->toThrow(InventoryImportException::class, 'outside the permitted');

        $nestedTarget = $this->fixtureRoot.'/nested-target';
        File::ensureDirectoryExists($nestedTarget);
        file_put_contents($nestedTarget.'/source.csv', "sku,name,price\nA,Fake,1.00\n");
        $nestedLink = $this->fixtureRoot.'/nested-link';
        symlink($nestedTarget, $nestedLink);
        expect(fn () => new InventoryImportSource(
            $nestedLink.'/source.csv',
            'source.csv',
            $this->fixtureRoot,
        ))->toThrow(InventoryImportException::class, 'outside the permitted');

        expect(fn () => new InventoryImportSource($inside, 'renamed.xlsx', $this->fixtureRoot))
            ->toThrow(InventoryImportException::class, 'do not match');
    } finally {
        File::deleteDirectory($outsideRoot);
    }
});

test('header mapper rejects ambiguity duplicate headings and source column reuse', function (): void {
    $mapper = app(InventoryHeaderAliasMapper::class);

    $ambiguous = $mapper->map(['sku', 'item code', 'name', 'price']);
    expect(collect($ambiguous->errors)->pluck('code')->all())->toContain('ambiguous_header');

    $duplicate = $mapper->map(['sku', 'name', 'price', 'name']);
    expect(collect($duplicate->errors)->pluck('code')->all())->toContain('duplicate_header');

    expect(fn () => $mapper->map(
        ['code', 'price'],
        ['sku' => 'code', 'name' => 'code', 'price' => 'price'],
    ))->toThrow(InventoryImportException::class, 'mapping is invalid');
});

test('canonical spreadsheet validation requires sku enforces database lengths and dot decimals', function (): void {
    $factory = app(CanonicalInventoryDatasetFactory::class);
    $data = new TabularImportData(
        ['sku', 'name', 'price', 'uom', 'alt_uom'],
        [
            ['row' => 2, 'values' => [null, 'Fake item', '12,50', 'piece', null]],
            ['row' => 3, 'values' => [str_repeat('S', 101), str_repeat('N', 101), '1.00', str_repeat('U', 51), str_repeat('A', 51)]],
            ['row' => 4, 'values' => ['DUP-1', 'Fake one', '1.00', null, null]],
            ['row' => 5, 'values' => ['dup-1', 'Fake two', '2.00', null, null]],
        ],
    );

    $dataset = $factory->fromTabular('csv', $data);
    $errors = collect($dataset->errors)->map(fn ($error): string => "{$error->row}:{$error->field}:{$error->code}")->all();

    expect($errors)->toContain(
        '2:sku:required',
        '2:price:invalid_decimal',
        '3:sku:too_long',
        '3:name:too_long',
        '3:uom:too_long',
        '3:alt_uom:too_long',
        '4:sku:duplicate_sku',
        '5:sku:duplicate_sku',
    );
});

test('xlsx reader selects a worksheet and rejects formulas and header-only sheets', function (): void {
    $path = $this->fixtureRoot.'/sheets.xlsx';
    createWorkbook($path, [
        'Ignore' => [['not', 'inventory']],
        'Inventory' => [['sku', 'name', 'price'], ['ITEM-1', 'Fake Cable', '25.50']],
    ]);
    $source = new InventoryImportSource($path, 'sheets.xlsx', $this->fixtureRoot, 'Inventory');

    $data = app(SafeXlsxInventoryReader::class)->read($source);
    expect($data->headers)->toBe(['sku', 'name', 'price'])
        ->and($data->rows[0]['values'])->toBe(['ITEM-1', 'Fake Cable', '25.5']);

    $formulaPath = $this->fixtureRoot.'/formula.xlsx';
    createWorkbook($formulaPath, [
        'Inventory' => [['sku', 'name', 'price'], ['ITEM-2', '=1+1', '1.00']],
    ], formulaCell: 'B2');
    $formulaSource = new InventoryImportSource($formulaPath, 'formula.xlsx', $this->fixtureRoot);
    expect(fn () => app(SafeXlsxInventoryReader::class)->read($formulaSource))
        ->toThrow(InventoryImportException::class, 'formulas are not allowed');

    $headerPath = $this->fixtureRoot.'/header.xlsx';
    createWorkbook($headerPath, ['Inventory' => [['sku', 'name', 'price']]]);
    $headerSource = new InventoryImportSource($headerPath, 'header.xlsx', $this->fixtureRoot);
    expect(fn () => app(SafeXlsxInventoryReader::class)->read($headerSource))
        ->toThrow(InventoryImportException::class, 'no supported inventory records');
});

test('xlsx reader rejects dimensions unsafe archive entries and invalid worksheet selection', function (): void {
    $path = $this->fixtureRoot.'/bounded.xlsx';
    createWorkbook($path, [
        'Inventory' => [['sku', 'name', 'price'], ['ITEM-1', 'Fake', '1.00'], ['ITEM-2', 'Fake', '2.00']],
    ]);
    $source = new InventoryImportSource($path, 'bounded.xlsx', $this->fixtureRoot);

    config()->set('imports.inventory.max_rows', 1);
    expect(fn () => app(SafeXlsxInventoryReader::class)->read($source))
        ->toThrow(InventoryImportException::class, 'more rows');
    config()->set('imports.inventory.max_rows', 5_000);

    $missingSheet = new InventoryImportSource($path, 'bounded.xlsx', $this->fixtureRoot, 'Missing');
    expect(fn () => app(SafeXlsxInventoryReader::class)->read($missingSheet))
        ->toThrow(InventoryImportException::class, 'selected worksheet');

    $archive = new ZipArchive;
    expect($archive->open($path))->toBeTrue();
    $archive->addFromString('../unsafe.xml', '<root/>');
    $archive->close();
    $unsafe = new InventoryImportSource($path, 'bounded.xlsx', $this->fixtureRoot);
    expect(fn () => app(SafeXlsxInventoryReader::class)->read($unsafe))
        ->toThrow(InventoryImportException::class, 'security check');
});

test('xlsx adapter canonicalizes valid synthetic workbook data', function (): void {
    $path = $this->fixtureRoot.'/inventory.xlsx';
    createWorkbook($path, [
        'Inventory' => [
            ['Item Code', 'Description', 'Selling Price', 'QOH'],
            ['ITEM-1', 'Fake Adapter', '18.25', '4'],
        ],
    ]);

    $dataset = app(XlsxInventoryImportAdapter::class)->parse(
        new InventoryImportSource($path, 'inventory.xlsx', $this->fixtureRoot),
    );

    expect($dataset->isValid())->toBeTrue()
        ->and($dataset->products)->toHaveCount(1)
        ->and($dataset->products[0]->sku)->toBe('ITEM-1')
        ->and($dataset->products[0]->openingStock)->toBe(4);
});

test('cessnet parser accepts strict synthetic schema escaping and rejects blank sku values', function (): void {
    $sql = cessnetSql([
        "INSERT INTO \"products\" VALUES (1,'CABLE-1','Fake O''Brien Cable',12.50,4,'2026-01-01','Parts','piece',NULL,1,NULL,8.25,2.0);",
        "INSERT INTO \"products\" VALUES (2,'ADAPTER-1','Fake Adapter',20,1,'2026-01-01','Parts','piece',NULL,1,NULL,10,1.0);",
    ]);

    $dataset = app(CessnetSqlInventoryImportAdapter::class)->parseContents($sql);

    expect($dataset->isValid())->toBeTrue()
        ->and($dataset->products)->toHaveCount(2)
        ->and($dataset->products[0]->sku)->toBe('CABLE-1')
        ->and($dataset->products[0]->name)->toBe("Fake O'Brien Cable")
        ->and($dataset->errors)->toBe([]);

    $path = $this->fixtureRoot.'/legacy.sql';
    file_put_contents($path, $sql);
    $source = new InventoryImportSource($path, 'legacy.sql', $this->fixtureRoot);
    expect(app(CessnetSqlInventoryImportAdapter::class)->parse($source)->products)->toHaveCount(2);

    $blankSku = cessnetSql([
        "INSERT INTO \"products\" VALUES (1,NULL,'Fake Cable',12.50,4,'2026-01-01','Parts','piece',NULL,1,NULL,8.25,2.0);",
    ]);
    expect(fn () => app(CessnetSqlInventoryImportAdapter::class)->parseContents($blankSku))
        ->toThrow(InventoryImportException::class, 'malformed');
});

test('cessnet parser rejects schema drift malformed escaping and configured bounds', function (): void {
    $drifted = str_replace('"critical_stock" REAL', '"unexpected" REAL', cessnetSql());
    expect(fn () => app(CessnetSqlInventoryImportAdapter::class)->parseContents($drifted))
        ->toThrow(InventoryImportException::class, 'Expected CessNet');

    $malformed = cessnetSql([
        "INSERT INTO \"products\" VALUES (1,'SKU-1','Fake'x,12.50,4,'2026-01-01','Parts','piece',NULL,1,NULL,8.25,2.0);",
    ]);
    expect(fn () => app(CessnetSqlInventoryImportAdapter::class)->parseContents($malformed))
        ->toThrow(InventoryImportException::class, 'malformed');

    $duplicateDataset = app(CessnetSqlInventoryImportAdapter::class)->parseContents(cessnetSql([
        "INSERT INTO \"products\" VALUES (1,'SKU-1','Fake One',1,1,'2026-01-01','Parts','piece',NULL,1,NULL,1,1.0);",
        "INSERT INTO \"products\" VALUES (2,'sku-1','Fake Two',2,1,'2026-01-01','Parts','piece',NULL,1,NULL,1,1.0);",
    ]));
    expect(collect($duplicateDataset->errors)->pluck('code')->all())
        ->toBe(['duplicate_sku', 'duplicate_sku']);

    $overlongName = cessnetSql([
        "INSERT INTO \"products\" VALUES (1,'SKU-1','".str_repeat('N', 101)."',1,1,'2026-01-01','Parts','piece',NULL,1,NULL,1,1.0);",
    ]);
    expect(fn () => app(CessnetSqlInventoryImportAdapter::class)->parseContents($overlongName))
        ->toThrow(InventoryImportException::class, 'malformed');

    config()->set('imports.inventory.max_rows', 1);
    expect(fn () => app(CessnetSqlInventoryImportAdapter::class)->parseContents(cessnetSql()))
        ->toThrow(InventoryImportException::class, 'more rows');

    config()->set('imports.inventory.max_rows', 5_000);
    config()->set('imports.inventory.max_line_bytes', 50);
    expect(fn () => app(CessnetSqlInventoryImportAdapter::class)->parseContents(cessnetSql()))
        ->toThrow(InventoryImportException::class, 'cell exceeds');
});

function csvSource(string $root, string $contents, string $name = 'inventory.csv'): InventoryImportSource
{
    $path = $root.'/'.$name;
    file_put_contents($path, $contents);

    return new InventoryImportSource($path, $name, $root);
}

/** @param array<string, list<list<string>>> $worksheets */
function createWorkbook(string $path, array $worksheets, ?string $formulaCell = null): void
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->removeSheetByIndex(0);

    foreach ($worksheets as $name => $rows) {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle($name);
        $sheet->fromArray($rows);
    }

    if ($formulaCell !== null) {
        $spreadsheet->getSheet(0)->setCellValue($formulaCell, '=1+1');
    }

    (new Xlsx($spreadsheet))->save($path);
    $spreadsheet->disconnectWorksheets();
}

/** @param list<string> $productStatements */
function cessnetSql(array $productStatements = []): string
{
    $productStatements = $productStatements === [] ? [
        "INSERT INTO \"products\" VALUES (1,'SKU-1','Fake Cable',12.50,4,'2026-01-01','Parts','piece',NULL,1,NULL,8.25,2.0);",
    ] : $productStatements;

    return <<<'SQL'
BEGIN TRANSACTION;
CREATE TABLE IF NOT EXISTS "categories" (
    "id" INTEGER,
    "name" TEXT NOT NULL UNIQUE,
    PRIMARY KEY("id" AUTOINCREMENT)
);
CREATE TABLE IF NOT EXISTS "products" (
    "id" INTEGER,
    "sku" TEXT UNIQUE,
    "name" TEXT,
    "price" REAL,
    "stock" INTEGER,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "category" TEXT,
    "uom" TEXT,
    "alt_uom" TEXT DEFAULT NULL,
    "alt_factor" REAL DEFAULT 1,
    "alt_price" REAL DEFAULT NULL,
    "cost" REAL DEFAULT 0,
    "critical_stock" REAL DEFAULT 10,
    PRIMARY KEY("id" AUTOINCREMENT)
);
INSERT INTO "categories" VALUES (1,'Parts');
SQL
        ."\n".implode("\n", $productStatements)."\nCOMMIT;\n";
}
