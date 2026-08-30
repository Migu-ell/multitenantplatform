<?php

declare(strict_types=1);

namespace App\ValueObjects;

use App\Enums\TenantDomainAccessState;
use App\Models\Tenant;

final readonly class TenantDomainAccess
{
    public function __construct(
        public TenantDomainAccessState $state,
        public ?Tenant $tenant = null,
    ) {}

    public function isReady(): bool
    {
        return $this->state === TenantDomainAccessState::Ready;
    }
}
