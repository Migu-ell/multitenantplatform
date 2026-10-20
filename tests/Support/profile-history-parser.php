<?php

use App\Services\HistoricalImports\HistoricalImportParser;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Contracts\Console\Kernel;

// Synthetic resource check: run through Sail with php -d memory_limit=96M.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$root = storage_path('framework/testing/history-profile-'.bin2hex(random_bytes(4)));
mkdir($root, 0700, true);
$mode = $argv[2] ?? 'csv';
$path = $root.'/synthetic.'.($mode === 'xlsx' ? 'xlsx' : ($mode === 'sql' ? 'sql' : 'csv'));
try {
    $count = (int) ($argv[1] ?? 10_000);
    if ($mode === 'xlsx') {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="History" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $headers = ['source_id', 'sold_at', 'sku', 'quantity', 'unit_price', 'total', 'paid', 'line_id'];
        $xml = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1">';
        foreach ($headers as $index => $header) {
            $xml .= '<c r="'.chr(65 + $index).'1" t="inlineStr"><is><t>'.$header.'</t></is></c>';
        }
        $xml .= '</row>';
        for ($row = 1; $row <= $count; $row++) {
            $number = $row + 1;
            $values = ['sale-'.$row, '2026-08-01 12:00:00', 'SKU-A', '1', '10.00', '10.00', '10.00', 'line-'.$row];
            $xml .= '<row r="'.$number.'">';
            foreach ($values as $index => $value) {
                $xml .= '<c r="'.chr(65 + $index).$number.'" t="inlineStr"><is><t>'.$value.'</t></is></c>';
            }
            $xml .= '</row>';
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml.'</sheetData></worksheet>');
        $zip->close();
        unset($xml, $zip);
    } elseif ($mode === 'sql') {
        $handle = fopen($path, 'wb');
        $schemas = [
            'categories' => ['id', 'name'],
            'products' => ['id', 'sku', 'name', 'price', 'stock', 'created_at', 'category', 'uom', 'alt_uom', 'alt_factor', 'alt_price', 'cost', 'critical_stock'],
            'sales' => ['id', 'total', 'seller', 'amount_paid', 'vat_amount', 'created_at', 'subtotal', 'discount_pct', 'discount_amount', 'subtotal_after_discount', 'vat', 'paid', 'change_amount', 'vat_enabled'],
            'sales_items' => ['id', 'sale_id', 'product_id', 'sku', 'name', 'qty', 'price', 'line_total', 'uom', 'unit_price'],
        ];
        foreach ($schemas as $table => $columns) {
            fwrite($handle, 'CREATE TABLE "'.$table.'" ('."\n".implode(",\n", array_map(
                static fn (string $column): string => '"'.$column.'" TEXT', $columns,
            ))."\n);\n");
        }
        fwrite($handle, "INSERT INTO \"categories\" VALUES (1,'Parts');\n");
        fwrite($handle, "INSERT INTO \"products\" VALUES (1,'SKU-A','Synthetic part',10,10,'2026-01-01','Parts','piece',NULL,1,NULL,5,1);\n");
        for ($row = 1; $row <= $count; $row++) {
            fwrite($handle, "INSERT INTO \"sales\" VALUES ({$row},10,'Cashier',0,0,'2026-08-01 12:00:00',10,0,0,10,0,10,0,0);\n");
            fwrite($handle, "INSERT INTO \"sales_items\" VALUES ({$row},{$row},1,'SKU-A','Synthetic part',1,10,10,'piece',10);\n");
        }
        fclose($handle);
    } else {
        $handle = fopen($path, 'wb');
        fwrite($handle, "source_id,line_id,sold_at,sku,quantity,unit_price,total,paid\n");
        for ($row = 1; $row <= $count; $row++) {
            fwrite($handle, sprintf("sale-%05d,line-%05d,2026-08-01 12:00:00,SKU-A,1,10.00,20.00,20.00\n", intdiv($row - 1, 2) + 1, $row));
        }
        fclose($handle);
    }
    $source = new InventoryImportSource($path, basename($path), $root);
    $dataset = (new HistoricalImportParser)->parse($source, 'sales', 'Asia/Manila');
    echo json_encode([
        'rows' => $dataset->sourceRows,
        'records' => count($dataset->records),
        'errors' => array_count_values(array_column($dataset->errors, 'code')),
        'peak_bytes' => memory_get_peak_usage(true),
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    unlink($path);
    rmdir($root);
}
