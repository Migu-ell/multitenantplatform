<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Tenancy\AssessTenantRuntimeReadiness;
use App\Actions\Testing\AppendSyntheticSales as AppendSales;
use App\Actions\Testing\BrowserFixtureManager;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Sandbox\SandboxDatabaseSnapshot;
use App\Support\Sales\TenantSalesTax;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\TenantDatabaseOwnershipMarker;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class AppendSyntheticSales extends Command
{
    private const TENANT_ID = 'cessnet-xpmon5aheeaf';

    protected $signature = 'pilot:append-synthetic-sales
        {tenant : Exact approved local CESSNET tenant ID}
        {--batch=eval-20261021-a : Stable synthetic batch identifier}
        {--sales=10000 : Number of additional fictional receipts}
        {--products=60 : Number of separate fictional catalog entries}
        {--days=730 : Complete calendar days in the fictional history}
        {--end-date= : Last fictional sale date, YYYY-MM-DD}
        {--prepare : Create and verify the private backup without adding records}
        {--apply : Back up and append the reviewed profile}
        {--confirm-synthetic : Acknowledge that generated records are fictional}';

    protected $description = 'Preview or append fictional sales to the approved local CESSNET review, preserving existing rows';

    public function handle(BrowserFixtureManager $browser, AssessTenantRuntimeReadiness $readiness, TenantDatabaseOwnershipMarker $ownership, SandboxDatabaseSnapshot $snapshots, TenantSalesTax $tax, AppendSales $append): int
    {
        $lock = null;
        $directory = null;
        try {
            if (tenancy()->initialized || ! app()->environment('browser')
                || (string) $this->argument('tenant') !== self::TENANT_ID
                || config('browser-testing.compose_project') !== 'magjp-merge-browser'
                || (int) config('browser-testing.app_port') !== 18084) {
                throw new RuntimeException('Only the approved local CESSNET review is enabled.');
            }
            $browser->assertSafe();
            $tenant = Tenant::query()->with('domains')->findOrFail(self::TENANT_ID);
            if ($tenant->domains->pluck('domain')->all() !== [self::TENANT_ID.'.localhost']
                || ! $readiness->assess($tenant)) {
                throw new RuntimeException('The approved local tenant is not ready.');
            }
            $database = MySqlTenantIdentifier::databaseNameFor($tenant);
            $marker = $ownership->read(DB::connection('tenant_provisioner'), $tenant);
            if (($marker['tenant_id'] ?? null) !== self::TENANT_ID || ($marker['database_name'] ?? null) !== $database) {
                throw new RuntimeException('Tenant ownership verification failed.');
            }
            $batch = (string) $this->option('batch');
            if (! preg_match('/\A[a-z0-9][a-z0-9-]{0,31}\z/D', $batch)) {
                throw new RuntimeException('Use a stable lowercase batch ID of at most 32 characters.');
            }
            $sales = $this->integerOption('sales', 1, 100000);
            $products = $this->integerOption('products', 12, 200);
            $days = $this->integerOption('days', 56, 730);
            $endText = $this->option('end-date') ?: CarbonImmutable::now('Asia/Manila')->subDay()->toDateString();
            $end = CarbonImmutable::createFromFormat('!Y-m-d', (string) $endText, 'Asia/Manila');
            if ($end === false || $end->toDateString() !== $endText || ! $end->lt(CarbonImmutable::now('Asia/Manila')->startOfDay())) {
                throw new RuntimeException('The history must end on a complete date before today.');
            }
            tenancy()->initialize($tenant);
            if (DB::connection('tenant')->getDatabaseName() !== $database || DB::connection('tenant')->getConfig('host') !== 'mysql') {
                throw new RuntimeException('Unexpected tenant connection.');
            }
            $actor = User::query()->where('role', 'shop_admin')->where('is_active', true)->sole();
            $profile = [
                'version' => 1, 'tenant_id' => self::TENANT_ID, 'batch' => $batch,
                'sales' => $sales, 'product_count' => $products, 'history_days' => $days,
                'end_date' => $end->toDateString(), 'actor_id' => $actor->getKey(),
                'tax_basis_points' => $tax->currentBasisPoints(),
            ];
            if ($this->option('prepare') && $this->option('apply')) {
                throw new RuntimeException('Choose either --prepare or --apply.');
            }
            $this->line(json_encode(['mode' => $this->option('apply') ? 'apply' : ($this->option('prepare') ? 'prepare' : 'dry-run'), 'profile' => $profile,
                'first_sale_date' => $end->subDays($days - 1)->toDateString(), 'separate_synthetic_products' => true,
                'existing_products' => DB::connection('tenant')->table('products')->count(),
                'existing_sales' => DB::connection('tenant')->table('sales')->count(),
                'original_rows_will_not_be_updated' => true], JSON_THROW_ON_ERROR));
            if (! $this->option('apply') && ! $this->option('prepare')) {
                return self::SUCCESS;
            }
            if (! $this->option('confirm-synthetic')) {
                throw new RuntimeException('Apply requires --confirm-synthetic.');
            }
            $lock = 'synthetic:'.substr(hash('sha256', $database), 0, 40);
            if ((int) DB::connection('tenant')->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock])->acquired !== 1) {
                throw new RuntimeException('Another synthetic generation is active for this tenant.');
            }
            $directory = storage_path('app/private/synthetic-evaluation/'.self::TENANT_ID.'/'.$batch);
            if (! is_dir($directory) && ! mkdir($directory, 0700, true)) {
                throw new RuntimeException('Private checkpoint directory could not be created.');
            }
            $profilePath = $directory.'/profile.json';
            if (is_file($profilePath)) {
                if (json_decode(file_get_contents($profilePath), true, flags: JSON_THROW_ON_ERROR) !== $profile) {
                    throw new RuntimeException('This batch already has a different pinned profile.');
                }
            } else {
                $this->writePrivate($profilePath, $profile);
            }
            if (! is_file($directory.'/before.json')) {
                $this->writePrivate($directory.'/before.json', $this->baseline($database));
                $this->writePrivate($directory.'/other-tenants-before.json', $this->otherTenants($snapshots));
            }
            if (! is_file($directory.'/backup.json')) {
                $backup = $snapshots->backup($database, $directory);
                $this->writePrivate($directory.'/backup.json', $backup);
            }
            $backup = json_decode(file_get_contents($directory.'/backup.json'), true, flags: JSON_THROW_ON_ERROR);
            if (! is_file($directory.'/before.sql') || filesize($directory.'/before.sql') !== $backup['bytes']
                || ! hash_equals($backup['sha256'], hash_file('sha256', $directory.'/before.sql'))) {
                throw new RuntimeException('The private prewrite backup failed verification.');
            }
            $before = json_decode(file_get_contents($directory.'/before.json'), true, flags: JSON_THROW_ON_ERROR);
            $this->verifyOriginals($database, $before);
            if ($this->option('prepare')) {
                $this->line(json_encode(['backup_ready' => true, 'tenant_records_unchanged' => true, 'backup_bytes' => $backup['bytes']], JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            $this->info('Private backup verified. Appending only fictional catalog entries and receipts.');
            $result = $append->execute($actor, $profile, function (array $progress) use ($directory): void {
                $this->writePrivate($directory.'/checkpoint.json', $progress);
                $this->line(json_encode(['progress' => $progress], JSON_THROW_ON_ERROR));
            });
            $this->verifyOriginals($database, $before);
            $otherBefore = json_decode(file_get_contents($directory.'/other-tenants-before.json'), true, flags: JSON_THROW_ON_ERROR);
            if ($otherBefore !== $this->otherTenants($snapshots)) {
                throw new RuntimeException('Other tenant records changed; inspect the private baseline.');
            }
            $verification = ['original_records_unchanged' => true, 'other_tenants_unchanged' => true, 'result' => $result];
            $this->writePrivate($directory.'/verified.json', $verification);
            $this->line(json_encode($verification, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            if ($directory !== null) {
                $this->writePrivate($directory.'/last-error.json', ['type' => $exception::class, 'message' => $exception->getMessage()]);
            }
            $this->error('Synthetic generation stopped: '.$exception->getMessage());

            return self::FAILURE;
        } finally {
            if ($lock !== null && tenancy()->initialized) {
                DB::connection('tenant')->select('SELECT RELEASE_LOCK(?)', [$lock]);
            }
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }

    private function integerOption(string $name, int $minimum, int $maximum): int
    {
        $value = (string) $this->option($name);
        if (! ctype_digit($value) || (int) $value < $minimum || (int) $value > $maximum) {
            throw new RuntimeException("Invalid {$name}: choose {$minimum} to {$maximum}.");
        }

        return (int) $value;
    }

    private function writePrivate(string $path, array $data): void
    {
        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        if (file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n", LOCK_EX) === false
            || ! chmod($temporary, 0600) || ! rename($temporary, $path)) {
            throw new RuntimeException('Private checkpoint write failed.');
        }
    }

    private function baseline(string $database, ?array $previous = null): array
    {
        $connection = DB::connection('tenant_provisioner');
        $tables = $connection->table('information_schema.tables')->where('TABLE_SCHEMA', $database)
            ->where('TABLE_TYPE', 'BASE TABLE')->orderBy('TABLE_NAME')->pluck('TABLE_NAME');
        $result = [];
        foreach ($tables as $table) {
            if (in_array($table, ['sessions', 'forecast_revisions'], true)) {
                continue;
            }
            MySqlTenantIdentifier::quoteIdentifier($table);
            $query = $connection->table($database.'.'.$table);
            $columns = $connection->table('information_schema.columns')->where('TABLE_SCHEMA', $database)->where('TABLE_NAME', $table)->pluck('COLUMN_NAME');
            $hasId = $columns->contains('id');
            $limit = $previous !== null
                ? ($previous[$table]['id_limit'] ?? null)
                : ($hasId ? (clone $query)->max('id') : null);
            if ($previous !== null && $hasId) {
                $limit === null ? $query->whereRaw('1 = 0') : $query->where('id', '<=', $limit);
            }
            $hashes = [];
            foreach ($query->cursor() as $row) {
                $values = (array) $row;
                ksort($values);
                $hashes[] = hash('sha256', serialize($values));
            }
            sort($hashes, SORT_STRING);
            $result[$table] = ['id_limit' => $limit, 'count' => count($hashes), 'sha256' => hash('sha256', implode('', $hashes))];
        }

        return $result;
    }

    private function verifyOriginals(string $database, array $before): void
    {
        if ($before !== $this->baseline($database, $before)) {
            throw new RuntimeException('Existing tenant rows changed; the private baseline must be reviewed.');
        }
    }

    private function otherTenants(SandboxDatabaseSnapshot $snapshots): array
    {
        $result = [];
        foreach (Tenant::query()->whereKeyNot(self::TENANT_ID)->orderBy('id')->get() as $other) {
            $result[(string) $other->id] = $snapshots->fingerprints(MySqlTenantIdentifier::databaseNameFor($other), true);
        }

        return $result;
    }
}
