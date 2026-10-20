<?php

use App\Services\Tenancy\TenantCopyManifest;

test('central admin theme is excluded only from copied user rows', function (): void {
    $manifest = new TenantCopyManifest;
    $sourceUser = [
        'id' => 7,
        'tenant_id' => 'shop-1',
        'name' => 'Owner',
        'ui_theme' => 'midnight',
    ];

    expect($manifest->sourceOnlyColumns('users'))->toBe(['ui_theme' => 'varchar(32)'])
        ->and($manifest->sourceOnlyColumns('products'))->toBe([])
        ->and($manifest->targetRow($sourceUser, false, 'users'))->toBe([
            'id' => 7,
            'name' => 'Owner',
        ])
        ->and($manifest->targetRow([
            'id' => 8,
            'tenant_id' => 'shop-1',
            'name' => 'Widget',
        ], false, 'products'))->toBe([
            'id' => 8,
            'name' => 'Widget',
        ]);
});
