<?php

declare(strict_types=1);

namespace App\ValueObjects;

use App\Models\TenantDatabaseCredential;
use App\Support\Tenancy\MySqlTenantIdentifier;
use DomainException;

final readonly class TenantRuntimeCredentials
{
    public function __construct(
        private string $username,
        private string $password,
        private string $accountHost,
    ) {
        MySqlTenantIdentifier::assertRuntimeUsername($username);
        TenantDatabaseCredential::assertRuntimeAccountHost($accountHost);

        if ($password === '') {
            throw new DomainException('Tenant runtime password is required.');
        }
    }

    public function username(): string
    {
        return $this->username;
    }

    public function password(): string
    {
        return $this->password;
    }

    public function accountHost(): string
    {
        return $this->accountHost;
    }

    /** @return array{username: string, account_host: string, password: string} */
    public function __debugInfo(): array
    {
        return [
            'username' => $this->username,
            'account_host' => $this->accountHost,
            'password' => '[redacted]',
        ];
    }
}
