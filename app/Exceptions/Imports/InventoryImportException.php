<?php

namespace App\Exceptions\Imports;

use RuntimeException;

final class InventoryImportException extends RuntimeException
{
    private const MESSAGES = [
        'file_unreadable' => 'The import file could not be read.',
        'source_not_allowed' => 'The import file is outside the permitted private staging area.',
        'content_type_mismatch' => 'The import file contents do not match its file extension.',
        'file_too_large' => 'The import file exceeds the supported size limit.',
        'unsupported_format' => 'The import file format is not supported.',
        'invalid_encoding' => 'Text imports must use UTF-8 encoding.',
        'invalid_csv' => 'The CSV file is malformed or unsupported.',
        'invalid_xlsx' => 'The XLSX workbook is malformed or unsupported.',
        'invalid_cessnet_schema' => 'Unsupported file format. Expected CessNet legacy SQLite export v1.',
        'record_limit' => 'The import contains more rows than the supported limit.',
        'column_limit' => 'The import contains more columns than the supported limit.',
        'cell_limit' => 'An import cell exceeds the supported length limit.',
        'formula_not_allowed' => 'Spreadsheet formulas are not allowed in inventory imports.',
        'macro_not_allowed' => 'Macro-enabled workbooks are not allowed.',
        'external_reference_not_allowed' => 'External workbook references are not allowed.',
        'unsafe_archive' => 'The workbook archive failed a security check.',
        'encrypted_archive' => 'Encrypted workbooks are not supported.',
        'worksheet_required' => 'The selected worksheet does not exist.',
        'worksheet_limit' => 'The workbook contains too many worksheets.',
        'mapping_invalid' => 'The requested column mapping is invalid.',
        'invalid_template_headers' => 'Use the shop product template headings exactly. SKU, name, and price are required; extra headings, including cost, are not supported.',
        'no_records' => 'The file contains no supported inventory records.',
        'malformed_record' => 'An inventory record is malformed or unsupported.',
    ];

    private function __construct(public readonly string $safeCode)
    {
        parent::__construct(self::MESSAGES[$safeCode]);
    }

    public static function for(string $safeCode): self
    {
        if (! array_key_exists($safeCode, self::MESSAGES)) {
            return new self('unsupported_format');
        }

        return new self($safeCode);
    }
}
