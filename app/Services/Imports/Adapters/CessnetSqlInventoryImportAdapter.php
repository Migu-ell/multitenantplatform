<?php

namespace App\Services\Imports\Adapters;

use App\Contracts\Imports\InventoryImportAdapter;
use App\Exceptions\Imports\InventoryImportException;
use App\ValueObjects\Imports\CanonicalInventoryProduct;
use App\ValueObjects\Imports\InventoryImportDataset;
use App\ValueObjects\Imports\InventoryImportRowError;
use App\ValueObjects\Imports\InventoryImportSource;
use Illuminate\Support\Str;

final class CessnetSqlInventoryImportAdapter implements InventoryImportAdapter
{
    public const FORMAT = 'CessNet legacy SQLite export v1';

    private const SCHEMAS = [
        'categories' => ['id', 'name'],
        'products' => [
            'id', 'sku', 'name', 'price', 'stock', 'created_at', 'category',
            'uom', 'alt_uom', 'alt_factor', 'alt_price', 'cost', 'critical_stock',
        ],
    ];

    public function __construct(private readonly string $configPrefix = 'imports.inventory') {}

    private function limit(string $key, int $default): int
    {
        return (int) config($this->configPrefix.'.'.$key, $default);
    }

    public function supports(InventoryImportSource $source): bool
    {
        return in_array($source->extension, ['sql', 'txt'], true);
    }

    public function parse(InventoryImportSource $source, array $explicitMapping = []): InventoryImportDataset
    {
        if ($explicitMapping !== []) {
            throw InventoryImportException::for('mapping_invalid');
        }

        $handle = fopen($source->path, 'rb');
        if ($handle === false) {
            throw InventoryImportException::for('file_unreadable');
        }

        try {
            return $this->parseStream($handle);
        } finally {
            fclose($handle);
        }
    }

    public function parseContents(string $sql): InventoryImportDataset
    {
        if (strlen($sql) > $this->limit('max_file_bytes', 10_485_760)) {
            throw InventoryImportException::for('file_too_large');
        }

        $handle = fopen('php://temp', 'w+b');
        if ($handle === false || fwrite($handle, $sql) !== strlen($sql)) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            throw InventoryImportException::for('file_unreadable');
        }
        rewind($handle);

        try {
            return $this->parseStream($handle);
        } finally {
            fclose($handle);
        }
    }

    /** @param resource $handle */
    private function parseStream($handle): InventoryImportDataset
    {
        $schemas = [];
        $categories = [];
        $products = [];
        $bytesRead = 0;
        $productRow = 0;
        $recordCount = 0;

        while (($statement = $this->nextStatement($handle, $bytesRead)) !== null) {
            $statement = $this->withoutLeadingComments($statement);
            if ($statement === '') {
                continue;
            }
            if (str_contains($statement, "\0") || ! mb_check_encoding($statement, 'UTF-8')) {
                throw InventoryImportException::for('invalid_encoding');
            }

            foreach (self::SCHEMAS as $table => $expectedColumns) {
                if ($this->startsWithStatement($statement, 'CREATE TABLE', $table)) {
                    $this->assertSchemaStatement($statement, $table, $expectedColumns);
                    $schemas[$table] = true;

                    continue 2;
                }
            }

            if ($this->startsWithStatement($statement, 'INSERT INTO', 'categories')) {
                $row = $this->insertTuple($statement, 'categories');
                if (count($row) !== 2) {
                    throw InventoryImportException::for('malformed_record');
                }

                $this->integer($row[0]);
                $name = $this->text($row[1], false, 255);
                $categories[Str::lower($name)] = $name;
                $recordCount++;
            } elseif ($this->startsWithStatement($statement, 'INSERT INTO', 'products')) {
                $row = $this->insertTuple($statement, 'products');
                if (count($row) !== 13) {
                    throw InventoryImportException::for('malformed_record');
                }

                $this->integer($row[0]);
                $productRow++;
                $products[] = new CanonicalInventoryProduct(
                    $productRow,
                    $this->text($row[1], false, 100),
                    $this->text($row[2], false, 100),
                    $this->decimal($row[3], 8),
                    $this->text($row[6], true, 255),
                    $this->decimal($row[11], 8),
                    $this->integer($row[4], 2_147_483_647),
                    $this->wholeDecimal($row[12], 2_147_483_647),
                    $this->text($row[7], true, 50),
                    $this->text($row[8], true, 50),
                    $row[9]['value'] === null ? '1.00' : $this->decimal($row[9], 6),
                    $row[10]['value'] === null ? null : $this->decimal($row[10], 8),
                );
                $recordCount++;
            }

            if ($recordCount > $this->limit('max_rows', 5_000)) {
                throw InventoryImportException::for('record_limit');
            }
        }

        if (count($schemas) !== count(self::SCHEMAS)
            || array_diff(array_keys(self::SCHEMAS), array_keys($schemas)) !== []) {
            throw InventoryImportException::for('invalid_cessnet_schema');
        }
        if ($categories === [] && $products === []) {
            throw InventoryImportException::for('no_records');
        }

        return new InventoryImportDataset(
            'cessnet_sql_v1',
            [],
            [],
            array_values($categories),
            $products,
            $this->duplicateSkuErrors($products),
            count($products),
        );
    }

    /** @param resource $handle */
    private function nextStatement($handle, int &$bytesRead): ?string
    {
        $statement = '';
        $inQuote = false;
        $maximumFileBytes = $this->limit('max_file_bytes', 10_485_760);
        $maximumStatementBytes = $this->limit('max_line_bytes', 65_536);

        while (($character = fgetc($handle)) !== false) {
            $bytesRead++;
            if ($bytesRead > $maximumFileBytes) {
                throw InventoryImportException::for('file_too_large');
            }

            $statement .= $character;
            if (strlen($statement) > $maximumStatementBytes) {
                throw InventoryImportException::for('cell_limit');
            }

            if ($character === "'") {
                if ($inQuote) {
                    $next = fgetc($handle);
                    if ($next === "'") {
                        $bytesRead++;
                        $statement .= "'";
                        if ($bytesRead > $maximumFileBytes) {
                            throw InventoryImportException::for('file_too_large');
                        }
                        if (strlen($statement) > $maximumStatementBytes) {
                            throw InventoryImportException::for('cell_limit');
                        }

                        continue;
                    }
                    if ($next !== false) {
                        fseek($handle, -1, SEEK_CUR);
                    }
                }

                $inQuote = ! $inQuote;
            } elseif ($character === ';' && ! $inQuote) {
                return $statement;
            }
        }

        if ($inQuote) {
            throw InventoryImportException::for('malformed_record');
        }

        return trim($statement) === '' ? null : $statement;
    }

    private function withoutLeadingComments(string $statement): string
    {
        return trim(preg_replace('/\A(?:\s*--[^\r\n]*(?:\r\n|\r|\n|\z))+/u', '', $statement) ?? $statement);
    }

    private function startsWithStatement(string $statement, string $verb, string $table): bool
    {
        return preg_match(
            '/\A'.preg_quote($verb, '/').'\s+(?:IF\s+NOT\s+EXISTS\s+)?"'.preg_quote($table, '/').'"(?=\s|\()/i',
            ltrim($statement),
        ) === 1;
    }

    /** @param list<string> $expected */
    private function assertSchemaStatement(string $statement, string $table, array $expected): void
    {
        $pattern = '/\ACREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?"'.preg_quote($table, '/').'"\s*\((.*)\)\s*;\z/is';
        if (preg_match($pattern, trim($statement), $match) !== 1) {
            throw InventoryImportException::for('invalid_cessnet_schema');
        }

        preg_match_all('/^\s*"([a-z_][a-z0-9_]*)"\s+/mi', $match[1], $columns);
        if (($columns[1] ?? []) !== $expected) {
            throw InventoryImportException::for('invalid_cessnet_schema');
        }
    }

    /** @return list<array{value: string|null, quoted: bool}> */
    private function insertTuple(string $statement, string $table): array
    {
        $pattern = '/\AINSERT\s+INTO\s+"'.preg_quote($table, '/').'"\s+VALUES\s*(\(.*\))\s*;\z/is';
        if (preg_match($pattern, trim($statement), $match) !== 1) {
            throw InventoryImportException::for('malformed_record');
        }

        return $this->tuple($match[1]);
    }

    /** @return list<array{value: string|null, quoted: bool}> */
    private function tuple(string $tuple): array
    {
        $tokens = [];
        $buffer = '';
        $quoted = false;
        $state = 'unquoted';
        $length = strlen($tuple);

        for ($index = 1; $index < $length - 1; $index++) {
            $character = $tuple[$index];

            if ($state === 'quoted') {
                if ($character !== "'") {
                    $buffer .= $character;

                    continue;
                }
                if (($tuple[$index + 1] ?? null) === "'") {
                    $buffer .= "'";
                    $index++;

                    continue;
                }

                $state = 'after_quote';

                continue;
            }

            if ($state === 'after_quote') {
                if ($character === ',') {
                    $tokens[] = $this->token($buffer, true);
                    $buffer = '';
                    $quoted = false;
                    $state = 'unquoted';

                    continue;
                }
                if (! ctype_space($character)) {
                    throw InventoryImportException::for('malformed_record');
                }

                continue;
            }

            if ($character === ',') {
                $tokens[] = $this->token($buffer, $quoted);
                $buffer = '';
                $quoted = false;

                continue;
            }
            if ($character === "'") {
                if (trim($buffer) !== '') {
                    throw InventoryImportException::for('malformed_record');
                }

                $buffer = '';
                $quoted = true;
                $state = 'quoted';

                continue;
            }

            $buffer .= $character;
        }

        if ($state === 'quoted') {
            throw InventoryImportException::for('malformed_record');
        }

        $tokens[] = $this->token($buffer, $state === 'after_quote' || $quoted);

        return $tokens;
    }

    /** @return array{value: string|null, quoted: bool} */
    private function token(string $value, bool $quoted): array
    {
        $value = trim($value);

        return [
            'value' => ! $quoted && strcasecmp($value, 'NULL') === 0 ? null : $value,
            'quoted' => $quoted,
        ];
    }

    /** @param array{value: string|null, quoted: bool} $token */
    private function text(array $token, bool $nullable, int $maximumCharacters): ?string
    {
        if ($token['value'] === null) {
            if ($nullable) {
                return null;
            }

            throw InventoryImportException::for('malformed_record');
        }
        if (! $token['quoted']) {
            throw InventoryImportException::for('malformed_record');
        }

        $value = trim($token['value']);
        if ($value === '' && $nullable) {
            return null;
        }
        if ($value === '' || mb_strlen($value) > $maximumCharacters) {
            throw InventoryImportException::for('malformed_record');
        }

        return $value;
    }

    /** @param array{value: string|null, quoted: bool} $token */
    private function integer(array $token, int $max = PHP_INT_MAX): int
    {
        if ($token['quoted'] || $token['value'] === null || preg_match('/\A[0-9]+\z/', $token['value']) !== 1) {
            throw InventoryImportException::for('malformed_record');
        }
        if (strlen($token['value']) > strlen((string) $max) || (int) $token['value'] > $max) {
            throw InventoryImportException::for('malformed_record');
        }

        return (int) $token['value'];
    }

    /** @param array{value: string|null, quoted: bool} $token */
    private function decimal(array $token, int $wholeDigits): string
    {
        if ($token['quoted'] || $token['value'] === null
            || preg_match('/\A(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?\z/', $token['value'], $match) !== 1
            || strlen($match[1] ?? '') > $wholeDigits) {
            throw InventoryImportException::for('malformed_record');
        }

        return $match[1].'.'.str_pad($match[2] ?? '', 2, '0');
    }

    /** @param array{value: string|null, quoted: bool} $token */
    private function wholeDecimal(array $token, int $max): int
    {
        $value = $this->decimal($token, 10);
        [$whole, $fraction] = explode('.', $value);
        if ($fraction !== '00' || (int) $whole > $max) {
            throw InventoryImportException::for('malformed_record');
        }

        return (int) $whole;
    }

    /**
     * @param  list<CanonicalInventoryProduct>  $products
     * @return list<InventoryImportRowError>
     */
    private function duplicateSkuErrors(array $products): array
    {
        $rowsBySku = [];
        foreach ($products as $product) {
            $rowsBySku[Str::lower($product->sku)][] = $product->sourceRow;
        }

        $errors = [];
        foreach ($rowsBySku as $rows) {
            if (count($rows) < 2) {
                continue;
            }

            foreach ($rows as $row) {
                $errors[] = new InventoryImportRowError($row, 'sku', 'duplicate_sku');
            }
        }

        return $errors;
    }
}
