<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\TenantDataCopy;
use App\Services\Tenancy\TenantCopyVerifier;
use Illuminate\Console\Command;
use Throwable;

class AssertTenantCopiesComplete extends Command
{
    protected $signature = 'tenancy:assert-copy-complete
                            {--allow-empty : Permit an intentionally empty central tenant registry}';

    protected $description = 'Fail unless every central tenant has a completed and verified database copy';

    public function handle(TenantCopyVerifier $verifier): int
    {
        if (! app()->isDownForMaintenance()) {
            $this->components->error('SOURCE FREEZE REQUIRED: maintenance mode is not active.');

            return self::FAILURE;
        }

        if (Tenant::query()->doesntExist() && ! $this->option('allow-empty')) {
            $this->components->error(
                'CUTOVER ABORTED: the central tenant registry is empty; verify the database target or use --allow-empty.'
            );

            return self::FAILURE;
        }

        $failed = [];

        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use (&$failed, $verifier): void {
            $copy = TenantDataCopy::query()->where('tenant_id', $tenant->getTenantKey())->first();
            $expectedDatabase = $tenant->database()->getName();

            if (
                $copy === null
                || $copy->status !== 'completed'
                || $copy->verified_at === null
                || $copy->completed_at === null
                || ! $this->mapsAreIdentical($copy->source_counts, $copy->target_counts)
                || ! $this->mapsAreIdentical($copy->source_checksums, $copy->target_checksums)
                || ! hash_equals($expectedDatabase, (string) $copy->target_database)
            ) {
                $failed[] = (string) $tenant->getTenantKey();

                return;
            }

            try {
                $snapshot = $tenant->run(
                    fn (): array => $verifier->verify((string) $tenant->getTenantKey())
                );

                if (
                    ! $this->mapsAreIdentical($snapshot['source_counts'], $copy->source_counts)
                    || ! $this->mapsAreIdentical($snapshot['target_counts'], $copy->target_counts)
                    || ! $this->mapsAreIdentical($snapshot['source_checksums'], $copy->source_checksums)
                    || ! $this->mapsAreIdentical($snapshot['target_checksums'], $copy->target_checksums)
                ) {
                    $failed[] = (string) $tenant->getTenantKey();
                }
            } catch (Throwable) {
                $failed[] = (string) $tenant->getTenantKey();
            } finally {
                if (tenancy()->initialized) {
                    tenancy()->end();
                }
            }
        });

        if ($failed !== []) {
            $this->components->error(
                'CUTOVER ABORTED: incomplete or unverified tenant copies: '.implode(', ', $failed)
            );

            return self::FAILURE;
        }

        $this->components->info('Every central tenant has a completed, verified copy for its expected database.');

        return self::SUCCESS;
    }

    private function mapsAreIdentical(?array $left, ?array $right): bool
    {
        if ($left === null || $right === null) {
            return false;
        }

        ksort($left, SORT_STRING);
        ksort($right, SORT_STRING);

        return $left === $right;
    }
}
