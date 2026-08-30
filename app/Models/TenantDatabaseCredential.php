<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\MySqlTenantIdentifier;
use DomainException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantDatabaseCredential extends Model
{
    protected $connection = 'central';

    protected $primaryKey = 'tenant_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    protected $hidden = [
        'tenant_id',
        'canonical_database_name',
        'runtime_username',
        'runtime_account_key',
        'runtime_account_host',
        'runtime_password',
        'issued_for_attempt_id',
        'issued_for_run_generation',
        'credential_generation',
        'created_at',
        'updated_at',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $credential): void {
            if ($credential->canonical_database_name !== null) {
                MySqlTenantIdentifier::assertDatabaseName((string) $credential->canonical_database_name);
            }

            if ($credential->runtime_account_host !== null) {
                self::assertRuntimeAccountHost((string) $credential->runtime_account_host);
            }

            if ($credential->tenant_id !== null
                && $credential->runtime_account_host !== null
                && ! hash_equals(
                    self::runtimeAccountKey(
                        (string) $credential->tenant_id,
                        (string) $credential->runtime_account_host,
                    ),
                    (string) $credential->runtime_account_key,
                )
            ) {
                throw new DomainException('Tenant runtime account key is invalid.');
            }

            if ($credential->exists && $credential->isDirty('tenant_id')) {
                throw new DomainException('Tenant database credential ownership cannot be changed.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'runtime_password' => 'encrypted',
            'issued_for_run_generation' => 'integer',
            'credential_generation' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function issuedForAttempt(): BelongsTo
    {
        return $this->belongsTo(TenantProvisioningAttempt::class, 'issued_for_attempt_id');
    }

    protected function runtimeUsername(): Attribute
    {
        return Attribute::make(
            get: fn (): string => MySqlTenantIdentifier::runtimeUsernameForTenantId(
                (string) $this->tenant_id,
            ),
        );
    }

    public static function runtimeAccountKey(string $tenantId, string $host): string
    {
        return hash(
            'sha256',
            MySqlTenantIdentifier::runtimeUsernameForTenantId($tenantId)."\0".$host,
        );
    }

    public static function assertRuntimeAccountHost(string $host): void
    {
        if ($host === '') {
            throw new DomainException('Tenant runtime account host is required.');
        }

        if ($host === '%') {
            if (app()->environment('testing') && config('tenancy.destructive_tests_allowed') === true) {
                return;
            }

            throw new DomainException('Wildcard tenant runtime account hosts are not allowed.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            if (! self::isPrivateIpv4(self::ipv4ToInteger($host))) {
                throw new DomainException('Tenant runtime account host must be a private IPv4 address.');
            }

            return;
        }

        $parts = explode('/', $host);
        if (count($parts) !== 2
            || filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
        ) {
            throw new DomainException('Tenant runtime account host is invalid.');
        }

        $network = unpack('N', inet_pton($parts[0]))[1];
        $netmask = unpack('N', inet_pton($parts[1]))[1];
        $maskBits = str_pad(decbin($netmask), 32, '0', STR_PAD_LEFT);
        $minimumPrefixLength = (int) config('tenancy.runtime_account_min_prefix_length', 16);
        $prefixLength = substr_count($maskBits, '1');
        $broadcast = $network | (~$netmask & 0xFFFFFFFF);

        if ($minimumPrefixLength < 16
            || $minimumPrefixLength > 32
            || preg_match('/\A1*0*\z/D', $maskBits) !== 1
            || $prefixLength < $minimumPrefixLength
            || ($network & $netmask) !== $network
            || ! self::isPrivateIpv4($network)
            || ! self::isPrivateIpv4($broadcast)
        ) {
            throw new DomainException('Tenant runtime account host is invalid.');
        }
    }

    private static function ipv4ToInteger(string $address): int
    {
        return (int) unpack('N', inet_pton($address))[1];
    }

    private static function isPrivateIpv4(int $address): bool
    {
        return ($address & 0xFF000000) === 0x0A000000
            || ($address & 0xFFF00000) === 0xAC100000
            || ($address & 0xFFFF0000) === 0xC0A80000;
    }
}
