<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Tenancy\CopyLegacyTenantData;
use App\Models\Tenant;
use App\Tenancy\LegacyCopySourceBarrier;
use Illuminate\Console\Command;
use Throwable;

final class AssertTenantCopiesComplete extends Command
{
    protected $signature = 'tenancy:assert-copy-complete
                            {--allow-empty : Permit an intentionally empty central tenant registry}';

    protected $description = 'Fail unless every central tenant has a live, verified legacy copy lifecycle';

    public function handle(
        CopyLegacyTenantData $copyAction,
        LegacyCopySourceBarrier $sourceBarrier,
    ): int {
        if (! app()->isDownForMaintenance()) {
            $this->components->error('SOURCE FREEZE REQUIRED: maintenance mode is not active.');

            return self::FAILURE;
        }

        try {
            return $sourceBarrier->run(
                fn (): int => $this->assertCopies($copyAction),
            );
        } catch (Throwable) {
            $this->components->error(
                'CUTOVER ABORTED: the legacy-table read barrier could not be held.',
            );

            return self::FAILURE;
        }
    }

    private function assertCopies(CopyLegacyTenantData $copyAction): int
    {
        try {
            $copyAction->assertGlobalPreconditions();
        } catch (Throwable) {
            $this->components->error('CUTOVER ABORTED: global ownership evidence failed.');

            return self::FAILURE;
        }

        if (Tenant::query()->doesntExist() && ! $this->option('allow-empty')) {
            $this->components->error(
                'CUTOVER ABORTED: the central tenant registry is empty; verify the database target or use --allow-empty.',
            );

            return self::FAILURE;
        }

        $failed = [];
        Tenant::query()->orderBy('id')->each(
            function (Tenant $tenant) use (&$failed, $copyAction): void {
                try {
                    $copyAction->assertCompleted($tenant);
                } catch (Throwable) {
                    $failed[] = (string) $tenant->getTenantKey();
                }
            },
        );

        if ($failed !== []) {
            $this->components->error(
                'CUTOVER ABORTED: incomplete or unverified tenant copies: '.implode(', ', $failed),
            );

            return self::FAILURE;
        }

        $this->components->info(
            'Every central tenant has a linked, live-verified legacy copy for its expected database.',
        );

        return self::SUCCESS;
    }
}
