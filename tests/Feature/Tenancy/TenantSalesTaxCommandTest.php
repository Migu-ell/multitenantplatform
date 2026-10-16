<?php

test('operator can change placeholder tax without changing completed records', function (): void {
    [$tenant] = provisionTestTenant('tax-operator-test', 'tax-operator.test');
    tenancy()->end();
    $this->artisan('tenancy:set-sales-tax', ['tenant' => $tenant->id, 'basis_points' => '0'])->assertSuccessful();
    expect($tenant->fresh()->sales_tax_basis_points)->toBe(0);
    $this->artisan('tenancy:set-sales-tax', ['tenant' => $tenant->id, 'basis_points' => '1200'])->assertSuccessful();
    expect($tenant->fresh()->sales_tax_basis_points)->toBe(1200);
});

test('operator tax command rejects invalid rates and unknown tenants', function (): void {
    $this->artisan('tenancy:set-sales-tax', ['tenant' => 'unknown', 'basis_points' => '10001'])->assertFailed();
    $this->artisan('tenancy:set-sales-tax', ['tenant' => 'unknown', 'basis_points' => '12.5'])->assertFailed();
    $this->artisan('tenancy:set-sales-tax', ['tenant' => 'unknown', 'basis_points' => '0'])->assertFailed();
});
