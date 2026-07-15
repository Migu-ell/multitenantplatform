<?php

namespace App\Models\Concerns;

use LogicException;

trait ImmutableLedger
{
    protected static function bootImmutableLedger(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Ledger records cannot be updated.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Ledger records cannot be deleted.');
        });
    }
}
