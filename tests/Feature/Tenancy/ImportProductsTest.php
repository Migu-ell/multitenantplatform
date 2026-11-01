<?php

use Illuminate\Support\Str;

test('import screen describes the fixed product template and review step', function (): void {
    [$tenant, $admin] = provisionTestTenant(importTenantId(), importDomain());
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get('http://'.$tenant->domains->first()->domain.'/import')
        ->assertOk()
        ->assertSeeText('Download product template')
        ->assertSeeText('Product template columns')
        ->assertSeeText('Upload and review')
        ->assertSeeText('Opening stock applies only to new products.')
        ->assertDontSeeText('SQL export')
        ->assertDontSeeText('Source column mapping');
});

function importTenantId(): string
{
    return 'import_'.Str::lower(Str::random(8));
}

function importDomain(): string
{
    return 'import-'.Str::lower(Str::random(8)).'.test';
}
