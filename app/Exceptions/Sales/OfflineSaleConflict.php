<?php

declare(strict_types=1);

namespace App\Exceptions\Sales;

use RuntimeException;

final class OfflineSaleConflict extends RuntimeException
{
    /**
     * @param  list<array<string, mixed>>  $conflicts
     */
    private function __construct(
        public readonly string $conflictCode,
        public readonly array $conflicts,
    ) {
        parent::__construct('This queued sale requires review.');
    }

    /**
     * @param  list<array<string, mixed>>  $conflicts
     */
    public static function sale(array $conflicts): self
    {
        return new self('sale_conflict', $conflicts);
    }

    public static function idempotency(): self
    {
        return new self('idempotency_conflict', []);
    }

    /**
     * @return array<string, mixed>
     */
    public function responsePayload(string $clientOperationId): array
    {
        return [
            'message' => $this->getMessage(),
            'code' => $this->conflictCode,
            'client_operation_id' => $clientOperationId,
            'conflicts' => $this->conflicts,
        ];
    }
}
