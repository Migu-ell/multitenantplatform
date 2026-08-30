<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Testing\BrowserFixtureManager;
use Illuminate\Console\Command;
use Throwable;

final class BrowserFixture extends Command
{
    protected $signature = 'browser-fixture
        {action=prepare : Either prepare or cleanup}
        {--confirm-cleanup= : Must equal magjp_browser when action is cleanup}';

    protected $description = 'Prepare or clean the isolated MAGJP browser-test fixture';

    public function handle(BrowserFixtureManager $fixtures): int
    {
        try {
            $fixtures->assertSafe();
            $action = (string) $this->argument('action');

            if ($action === 'prepare') {
                $result = $fixtures->prepare();
                $this->components->info(
                    "Browser fixture ready: {$result['tenant_domain']} ({$result['tenant_database']}).",
                );

                return self::SUCCESS;
            }

            if ($action === 'cleanup'
                && hash_equals('magjp_browser', (string) $this->option('confirm-cleanup'))
            ) {
                $fixtures->cleanup();
                $this->components->info('Browser fixture cleanup completed.');

                return self::SUCCESS;
            }

            $this->components->error(
                'Action must be prepare, or cleanup with --confirm-cleanup=magjp_browser.',
            );

            return self::INVALID;
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error('Browser fixture operation refused or failed.');

            return self::FAILURE;
        }
    }
}
