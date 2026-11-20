<?php

use App\Models\Product;
use App\Models\Tenant;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

afterEach(function (): void {
    app(MaintenanceMode::class)->deactivate();
});

test('fresh tenant has no token table while central password recovery storage remains', function (): void {
    [$tenant] = tokenRetirementTenant('fresh');
    $fingerprint = app(TenantMigrationRunner::class)->verify($tenant)['schema_fingerprint'];

    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasTable('password_reset_tokens'))->toBeFalse()
        ->and(count(Schema::connection('tenant')->getTables()))->toBe(23)
        ->and(Schema::connection('tenant')->hasTable('users'))->toBeTrue()
        ->and(Schema::connection('tenant')->hasTable('sessions'))->toBeTrue()
        ->and($fingerprint)->toMatch('/\A[a-f0-9]{64}\z/D');
    tenancy()->end();

    expect(Schema::connection('central')->hasTable('password_reset_tokens'))->toBeTrue()
        ->and($tenant->fresh()->isReadyForActivation())->toBeTrue();
});

test('existing tenant upgrade retires the empty token table and preserves retained rows and attestation', function (): void {
    [$fresh] = tokenRetirementTenant('comparison');
    $freshFingerprint = app(TenantMigrationRunner::class)->verify($fresh)['schema_fingerprint'];
    [$tenant, $admin] = tokenRetirementTenant('upgrade');
    $centralEmail = 'synthetic-token-'.Str::lower(Str::random(12)).'@example.test';
    DB::connection('central')->table('password_reset_tokens')->insert([
        'email' => $centralEmail, 'token' => 'synthetic-central-token',
    ]);
    try {
        initializeTestTenant($tenant);
        $product = Product::query()->create([
            'sku' => 'TOKEN-RETAIN', 'name' => 'Synthetic retained product',
            'price' => '20.00', 'stock' => 7,
        ]);
        $tenantDb = DB::connection('tenant');
        $tenantDb->table('sessions')->insert([
            'id' => 'synthetic-retained-session', 'user_id' => $admin->id,
            'payload' => 'synthetic-session', 'last_activity' => time(),
        ]);
        $sessionBefore = (array) $tenantDb->table('sessions')->where('id', 'synthetic-retained-session')->first();
        $userBefore = (array) $tenantDb->table('users')->where('id', $admin->id)->first();
        $productBefore = (array) $tenantDb->table('products')->where('id', $product->id)->first();
        tenancy()->end();

        tokenRetirementMigratorConnection($tenant, function (): void {
            tokenRetirementMigration()->down();
            expect(Schema::hasTable('password_reset_tokens'))->toBeTrue();
            DB::table('migrations')->where('migration', '2026_10_28_151938_retire_unused_tenant_password_reset_tokens_table')->delete();
        });
        DB::connection('central')->table('tenant_schema_deployments')
            ->where('tenant_id', $tenant->getTenantKey())
            ->update(['migration_content_digest' => str_repeat('0', 64)]);
        expect($tenant->fresh()->isReadyForActivation())->toBeFalse();

        app(MaintenanceMode::class)->activate([]);
        $this->artisan('tenancy:deploy-schema', ['--tenant' => [(string) $tenant->getTenantKey()]])
            ->expectsOutputToContain("DEPLOYED: tenant [{$tenant->getTenantKey()}] schema verified and attested")
            ->assertSuccessful();
        expect(app(TenantMigrationRunner::class)->verify($tenant)['schema_fingerprint'])->toBe($freshFingerprint)
            ->and($tenant->fresh()->isReadyForActivation())->toBeTrue()
            ->and(DB::connection('central')->table('password_reset_tokens')->where('email', $centralEmail)->value('token'))->toBe('synthetic-central-token');

        initializeTestTenant($tenant);
        expect(Schema::connection('tenant')->hasTable('password_reset_tokens'))->toBeFalse()
            ->and((array) DB::connection('tenant')->table('products')->where('id', $product->id)->first())->toBe($productBefore)
            ->and((array) DB::connection('tenant')->table('users')->where('id', $admin->id)->first())->toBe($userBefore)
            ->and((array) DB::connection('tenant')->table('sessions')->where('id', 'synthetic-retained-session')->first())->toBe($sessionBefore);
        tenancy()->end();
    } finally {
        tenancy()->end();
        DB::connection('central')->table('password_reset_tokens')->where('email', $centralEmail)->delete();
    }
});

test('retirement refuses all existing token rows and external inbound foreign keys', function (): void {
    [$tenant] = tokenRetirementTenant('guarded');
    [$other] = tokenRetirementTenant('cross-fk');
    tokenRetirementMigratorConnection($tenant, function () use ($tenant, $other): void {
        $migration = tokenRetirementMigration();
        $migration->down();
        foreach (['2001-01-01 00:00:00', now()->format('Y-m-d H:i:s')] as $createdAt) {
            DB::table('password_reset_tokens')->insert([
                'email' => 'synthetic-token@example.test', 'token' => 'synthetic-token', 'created_at' => $createdAt,
            ]);
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire tenant password reset tokens while records exist.')
                ->and(Schema::hasTable('password_reset_tokens'))->toBeTrue();
            DB::table('password_reset_tokens')->delete();
        }

        Schema::create('synthetic_token_dependents', function (Blueprint $table): void {
            $table->id();
            $table->string('token_email');
            $table->foreign('token_email')->references('email')->on('password_reset_tokens');
        });
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire tenant password reset tokens with external foreign key dependencies.')
            ->and(Schema::hasTable('password_reset_tokens'))->toBeTrue();
        Schema::drop('synthetic_token_dependents');

        $admin = DB::connection('tenant_provisioner');
        $otherDb = MySqlTenantIdentifier::quoteIdentifier(MySqlTenantIdentifier::databaseNameFor($other));
        $tenantDb = MySqlTenantIdentifier::quoteIdentifier(MySqlTenantIdentifier::databaseNameFor($tenant));
        $admin->statement("CREATE TABLE {$otherDb}.`synthetic_cross_token_dependents` (`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `token_email` VARCHAR(255) NOT NULL, CONSTRAINT `synthetic_cross_token_fk` FOREIGN KEY (`token_email`) REFERENCES {$tenantDb}.`password_reset_tokens` (`email`)) ENGINE=InnoDB");
        try {
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Cannot retire tenant password reset tokens with external foreign key dependencies.')
                ->and(Schema::hasTable('password_reset_tokens'))->toBeTrue();
        } finally {
            $admin->statement("DROP TABLE {$otherDb}.`synthetic_cross_token_dependents`");
        }
    });
});

test('rollback restores exact original token schema and absent-table retry is safe', function (): void {
    [$tenant] = tokenRetirementTenant('roundtrip');
    tokenRetirementMigratorConnection($tenant, function (): void {
        $migration = tokenRetirementMigration();
        $original = require database_path('migrations/tenant/2026_05_01_120000_create_tenant_auth_tables.php');
        $original->up();
        $originalColumns = Schema::getColumns('password_reset_tokens');
        $originalIndexes = Schema::getIndexes('password_reset_tokens');
        expect(array_column($originalColumns, 'name'))->toBe(['email', 'token', 'created_at'])
            ->and(collect($originalColumns)->keyBy('name')['created_at']['nullable'])->toBeTrue()
            ->and(collect($originalIndexes)->firstWhere('primary', true)['columns'])->toBe(['email']);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot restore tenant password reset tokens over an existing table.');
        $migration->up();
        $migration->up();
        expect(Schema::hasTable('password_reset_tokens'))->toBeFalse();
        $migration->down();
        expect(Schema::getColumns('password_reset_tokens'))->toBe($originalColumns)
            ->and(Schema::getIndexes('password_reset_tokens'))->toBe($originalIndexes);
    });
});

test('wrong connection, central alias and invalid ownership marker refuse before table work', function (): void {
    [$tenant] = tokenRetirementTenant('context');
    $migration = tokenRetirementMigration();
    $centralBefore = Schema::connection('central')->hasTable('password_reset_tokens');
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Tenant token retirement requires a verified tenant migration connection.')
        ->and(fn () => $migration->down())->toThrow(RuntimeException::class, 'Tenant token retirement requires a verified tenant migration connection.')
        ->and(Schema::connection('central')->hasTable('password_reset_tokens'))->toBe($centralBefore);

    $original = config('database.connections.tenant_migration');
    $alias = config('database.connections.central');
    unset($alias['url']);
    try {
        DB::purge('tenant_migration');
        config()->set('database.connections.tenant_migration', $alias);
        DB::setDefaultConnection('tenant_migration');
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Tenant token retirement requires a verified tenant migration connection.')
            ->and(fn () => $migration->down())->toThrow(RuntimeException::class, 'Tenant token retirement requires a verified tenant migration connection.')
            ->and(Schema::connection('central')->hasTable('password_reset_tokens'))->toBe($centralBefore);
    } finally {
        DB::setDefaultConnection('central');
        DB::purge('tenant_migration');
        config()->set('database.connections.tenant_migration', $original);
    }

    tokenRetirementMigratorConnection($tenant, function () use ($tenant): void {
        $migration = tokenRetirementMigration();
        $marker = (array) DB::table('tenant_database_metadata')->where('singleton_id', 1)->first();
        try {
            DB::table('tenant_database_metadata')->where('singleton_id', 1)->update(['tenant_id' => 'wrong-tenant']);
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Tenant token retirement requires a verified tenant migration connection.')
                ->and(fn () => $migration->down())->toThrow(RuntimeException::class, 'Tenant token retirement requires a verified tenant migration connection.')
                ->and(Schema::hasTable('password_reset_tokens'))->toBeFalse();
            DB::table('tenant_database_metadata')->where('singleton_id', 1)->update([
                'tenant_id' => (string) $tenant->getTenantKey(), 'database_name' => 'wrong-database',
            ]);
            expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Tenant token retirement requires a verified tenant migration connection.')
                ->and(fn () => $migration->down())->toThrow(RuntimeException::class, 'Tenant token retirement requires a verified tenant migration connection.')
                ->and(Schema::hasTable('password_reset_tokens'))->toBeFalse();
        } finally {
            DB::table('tenant_database_metadata')->where('singleton_id', 1)->update([
                'tenant_id' => $marker['tenant_id'], 'database_name' => $marker['database_name'],
            ]);
        }
    });
});

function tokenRetirementTenant(string $purpose): array
{
    $suffix = Str::lower(Str::random(8));

    return provisionTestTenant("token_retirement_{$purpose}_{$suffix}", "token-retirement-{$purpose}-{$suffix}.test");
}

function tokenRetirementMigration(): object
{
    return require database_path('migrations/tenant/2026_10_28_151938_retire_unused_tenant_password_reset_tokens_table.php');
}

function tokenRetirementMigratorConnection(Tenant $tenant, callable $callback): mixed
{
    $name = 'tenant_migration';
    $original = config("database.connections.{$name}");
    $previousDefault = DB::getDefaultConnection();
    $connection = $original;
    unset($connection['url']);
    $connection['database'] = MySqlTenantIdentifier::databaseNameFor($tenant);

    try {
        DB::purge($name);
        config()->set("database.connections.{$name}", $connection);
        DB::setDefaultConnection($name);

        return $callback();
    } finally {
        DB::setDefaultConnection($previousDefault);
        DB::purge($name);
        config()->set("database.connections.{$name}", $original);
    }
}
