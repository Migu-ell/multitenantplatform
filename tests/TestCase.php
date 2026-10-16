<?php

namespace Tests;

use App\Models\User;
use App\Support\Auth\TenantSessionFingerprint;
use App\Support\Tenancy\DestructiveTenantTestGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function actingAs(Authenticatable $user, $guard = null)
    {
        parent::actingAs($user, $guard);
        if ($user instanceof User && $user->originDatabaseName() !== null) {
            $this->withSession([TenantSessionFingerprint::SESSION_KEY => TenantSessionFingerprint::for($user)]);
        }

        return $this;
    }

    protected function setUpTraits()
    {
        $traits = $this->traitsUsedByTest ?? class_uses_recursive(static::class);

        if (isset($traits[RefreshDatabase::class])
            || isset($traits[DatabaseMigrations::class])
            || isset($traits[DatabaseTruncation::class])
            || isset($traits[DatabaseTransactions::class])
        ) {
            DestructiveTenantTestGuard::assertSafe();
        }

        return parent::setUpTraits();
    }
}
