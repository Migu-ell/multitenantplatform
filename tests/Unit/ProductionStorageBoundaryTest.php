<?php

function productionComposeSection(string $compose, string $start, string $end): string
{
    $startOffset = strpos($compose, $start);
    $endOffset = strpos($compose, $end, $startOffset === false ? 0 : $startOffset);

    expect($startOffset)->not->toBeFalse()
        ->and($endOffset)->not->toBeFalse();

    return substr($compose, $startOffset, $endOffset - $startOffset);
}

test('tenant storage is persistent for every tenant-aware production service', function (): void {
    $root = dirname(__DIR__, 2);
    $compose = file_get_contents($root.'/compose.production.yaml');
    $tenancy = file_get_contents($root.'/config/tenancy.php');

    expect($compose)->not->toBeFalse()
        ->and($tenancy)->not->toBeFalse()
        ->and($tenancy)->toContain("'suffix_base' => 'tenant'")
        ->toContain("'suffix_storage_path' => true");

    $sections = [
        productionComposeSection($compose, 'x-app: &app', 'services:'),
        productionComposeSection($compose, '  central-provisioning-worker:', '  scheduler:'),
        productionComposeSection($compose, '  tenant-migrator:', '  mysql-grant-reconciler:'),
    ];

    foreach ($sections as $section) {
        expect($section)
            ->toContain('source: ${SAAS_STORAGE_PATH:-/srv/saas/storage}')
            ->toContain('target: /var/www/html/storage')
            ->not->toContain('source: ${SAAS_STORAGE_PATH:-/srv/saas/storage}/app')
            ->not->toContain('source: ${SAAS_STORAGE_PATH:-/srv/saas/storage}/logs');
    }

    expect($sections[0])
        ->toContain('/var/www/html/storage/framework:size=128m')
        ->toContain('read_only: true');

    expect($compose)->not->toContain('  legacy-cutover:', 'tenancy:copy-central-data', 'SAAS_GRANT_PROFILE: cutover');
});

test('nginx receives only the central public storage directory', function (): void {
    $compose = file_get_contents(dirname(__DIR__, 2).'/compose.production.yaml');
    $web = productionComposeSection($compose, '  web:', '  worker:');

    expect($web)
        ->toContain('source: ${SAAS_STORAGE_PATH:-/srv/saas/storage}/app/public')
        ->toContain('target: /var/www/html/storage/app/public')
        ->toContain('read_only: true')
        ->not->toMatch('/target:\s*\/var\/www\/html\/storage\s*(?:\r?\n|$)/')
        ->not->toContain('/var/www/html/storage/tenant');
});
