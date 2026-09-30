<?php

use Illuminate\Support\Facades\Http;

test('disabled forecasting keeps tenant analytics local and makes no microservice requests', function (): void {
    [$tenant, $admin] = provisionTestTenant('forecast_disabled', 'forecast-disabled.test');
    config(['services.ml_forecasting_enabled' => false]);
    Http::fake();
    Http::preventStrayRequests();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->get('http://forecast-disabled.test/analytics')
        ->assertOk()
        ->assertViewHas('forecastEnabled', false)
        ->assertSee('Forecasting is currently unavailable.')
        ->assertViewHas('forecastableProducts', []);

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->getJson('http://forecast-disabled.test/analytics/forecast?product_id=1')
        ->assertStatus(503)
        ->assertJson(['error' => 'Forecasting is currently unavailable.']);

    Http::assertNothingSent();
});
