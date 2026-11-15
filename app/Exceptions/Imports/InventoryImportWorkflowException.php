<?php

declare(strict_types=1);

namespace App\Exceptions\Imports;

use RuntimeException;

final class InventoryImportWorkflowException extends RuntimeException
{
    private const MESSAGES = [
        'batch_not_found' => 'The inventory import batch could not be found.',
        'batch_expired' => 'The inventory import batch has expired.',
        'duplicate_sku' => 'One or more SKUs already exist in this shop.',
        'draft_product' => 'An existing SKU belongs to a draft product. Review the draft before importing updates.',
        'invalid_state' => 'The inventory import batch is not ready for this operation.',
        'stale_batch' => 'This inventory import page is out of date. Reload it before continuing.',
        'lock_timeout' => 'Another inventory import is already running for this shop.',
        'source_hash_mismatch' => 'The uploaded inventory source failed its integrity check.',
        'staged_hash_mismatch' => 'The staged inventory data failed its integrity check.',
        'staged_invalid' => 'The staged inventory data is invalid.',
        'storage_failed' => 'The inventory import could not be stored safely.',
        'validation_failed' => 'The inventory import contains validation errors.',
        'import_failed' => 'The inventory import could not be completed.',
        'approval_missing' => 'This import has no recorded approver. No inventory was changed. Keep the source for manager reconciliation.',
        'tenant_context_missing' => 'The tenant context is unavailable for this inventory import.',
    ];

    private function __construct(public readonly string $safeCode)
    {
        parent::__construct(self::MESSAGES[$safeCode]);
    }

    public static function for(string $safeCode): self
    {
        return new self(array_key_exists($safeCode, self::MESSAGES) ? $safeCode : 'import_failed');
    }
}
