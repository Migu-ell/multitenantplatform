<?php

declare(strict_types=1);

namespace App\Actions\Tenancy;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Stancl\Tenancy\Tenancy;

final class ReadTenantStaff
{
    public function __construct(private readonly Tenancy $tenancy) {}

    /**
     * @return Collection<int, User>
     */
    public function read(Tenant $tenant): Collection
    {
        try {
            $this->tenancy->initialize($tenant);

            return User::query()->orderBy('name')->get();
        } finally {
            if ($this->tenancy->initialized) {
                $this->tenancy->end();
            } else {
                $this->tenancy->tenant = null;
            }
        }
    }
}
