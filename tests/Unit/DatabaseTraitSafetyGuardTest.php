<?php

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class);

test('unsafe database trait setup stops before any database operation', function (bool $optIn, string $prefix, string $connection, string $message): void {
    config()->set([
        'tenancy.destructive_tests_allowed' => $optIn,
        'tenancy.database.prefix' => $prefix,
        'database.default' => $connection,
    ]);

    $probes = [
        new class('refresh-probe') extends TestCase
        {
            use RefreshDatabase;

            public bool $entered = false;

            public function refreshDatabase(): void
            {
                $this->entered = true;
            }

            public function runTraitSetup(): void
            {
                $this->setUpTraits();
            }
        },
        new class('migration-probe') extends TestCase
        {
            use DatabaseMigrations;

            public bool $entered = false;

            public function runDatabaseMigrations(): void
            {
                $this->entered = true;
            }

            public function runTraitSetup(): void
            {
                $this->setUpTraits();
            }
        },
        new class('truncation-probe') extends TestCase
        {
            use DatabaseTruncation;

            public bool $entered = false;

            protected function truncateDatabaseTables(): void
            {
                $this->entered = true;
            }

            public function runTraitSetup(): void
            {
                $this->setUpTraits();
            }
        },
        new class('transaction-probe') extends TestCase
        {
            use DatabaseTransactions;

            public bool $entered = false;

            public function beginDatabaseTransaction(): void
            {
                $this->entered = true;
            }

            public function runTraitSetup(): void
            {
                $this->setUpTraits();
            }
        },
    ];

    foreach ($probes as $probe) {
        expect(fn () => $probe->runTraitSetup())
            ->toThrow(LogicException::class, $message);
        expect($probe->entered)->toBeFalse();
    }
})->with([
    'missing opt-in' => [false, 'testing_', 'central', 'explicit environment opt-in'],
    'inherited rehearsal prefix' => [true, 'tenant_', 'central', 'testing environment and testing_ prefix'],
    'wrong default connection' => [true, 'testing_', 'tenant', 'central default connection'],
]);
