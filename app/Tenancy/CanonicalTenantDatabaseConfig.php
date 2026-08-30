<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Contracts\Tenancy\TenantRuntimeConnectionResolver;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\ValueObjects\TenantRuntimeCredentials;
use DomainException;
use Stancl\Tenancy\DatabaseConfig;

final class CanonicalTenantDatabaseConfig extends DatabaseConfig
{
    public function __construct(
        Tenant $tenant,
        private readonly TenantRuntimeConnectionResolver $runtimeConnectionResolver,
    ) {
        parent::__construct($tenant);
    }

    public function getName(): string
    {
        return MySqlTenantIdentifier::databaseNameFor($this->tenant);
    }

    public function getUsername(): ?string
    {
        return $this->runtimeCredentials()->username();
    }

    public function getPassword(): ?string
    {
        return $this->runtimeCredentials()->password();
    }

    public function makeCredentials(): void
    {
        // Runtime credentials come only from the explicit resolver seam.
    }

    public function getTemplateConnectionName(): string
    {
        $connection = config('tenancy.database.template_tenant_connection');

        if (! is_string($connection)
            || $connection === ''
            || ! is_array(config("database.connections.{$connection}"))
        ) {
            throw new DomainException('Tenant template connection is invalid.');
        }

        return $connection;
    }

    public function connection(): array
    {
        $template = config("database.connections.{$this->getTemplateConnectionName()}");
        unset($template['url']);

        $template['username'] = $this->getUsername();
        $template['password'] = $this->getPassword();

        return $this->manager()->makeConnectionConfig($template, $this->getName());
    }

    public function tenantConfig(): array
    {
        return [];
    }

    private function runtimeCredentials(): TenantRuntimeCredentials
    {
        return $this->runtimeConnectionResolver->resolve($this->tenant);
    }
}
