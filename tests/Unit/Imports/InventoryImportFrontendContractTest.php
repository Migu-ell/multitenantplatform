<?php

test('inventory mapping uses a semantic definition list', function (): void {
    $view = file_get_contents(dirname(__DIR__, 3).'/resources/views/app/products/import-mapping.blade.php');

    expect($view)->toContain('<dl class="import-fixed-mapping"')
        ->and($view)->toContain('</dl>')
        ->and($view)->not->toContain('<div class="import-fixed-mapping"');
});

test('inventory status polling times out requests and releases browser resources', function (): void {
    $script = file_get_contents(dirname(__DIR__, 3).'/resources/js/inventory-import-status.js');

    expect($script)->toContain('new AbortController()')
        ->and($script)->toContain('destroy()')
        ->and($script)->toContain("removeEventListener('visibilitychange'")
        ->and($script)->toContain("removeEventListener('online'")
        ->and($script)->toContain("removeEventListener('offline'")
        ->and($script)->toContain('this.offline = !navigator.onLine')
        ->and($script)->toContain("payload.data.status === 'uploaded'")
        ->and($script)->toContain('window.location.assign(payload.data.retry_url)');
});
