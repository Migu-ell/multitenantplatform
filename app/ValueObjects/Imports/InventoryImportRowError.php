<?php

namespace App\ValueObjects\Imports;

final readonly class InventoryImportRowError
{
    private const MESSAGES = [
        'required' => 'This field is required.',
        'too_long' => 'This field exceeds the supported length.',
        'invalid_decimal' => 'Enter a non-negative number using a dot decimal separator and at most two decimal places.',
        'invalid_integer' => 'Enter a non-negative whole number.',
        'duplicate_sku' => 'This SKU appears more than once in the uploaded file.',
        'missing_header' => 'A required column could not be identified.',
        'ambiguous_header' => 'More than one column could match this field. Choose a column explicitly.',
        'duplicate_header' => 'The uploaded file contains duplicate column headings.',
        'source_column_reused' => 'One uploaded column cannot be mapped to more than one field.',
    ];

    public string $message;

    public function __construct(
        public int $row,
        public string $field,
        public string $code,
    ) {
        $this->message = self::MESSAGES[$code] ?? 'This value is invalid.';
    }

    /** @return array{row: int, field: string, code: string, message: string} */
    public function toArray(): array
    {
        return [
            'row' => $this->row,
            'field' => $this->field,
            'code' => $this->code,
            'message' => $this->message,
        ];
    }
}
