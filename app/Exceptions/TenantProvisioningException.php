<?php

namespace App\Exceptions;

use App\Enums\ProvisioningErrorCode;
use RuntimeException;
use Throwable;

final class TenantProvisioningException extends RuntimeException
{
    public function __construct(
        public readonly ProvisioningErrorCode $errorCode,
        ?Throwable $previous = null,
    ) {
        parent::__construct($errorCode->safeMessage(), 0, $previous);
    }
}
