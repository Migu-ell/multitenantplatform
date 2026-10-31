<?php

use Illuminate\Support\Facades\Blade;

test('mobile header simplification preserves desktop text live values and a single heading', function (): void {
    $stats = [['label' => 'Low Stock', 'value' => '73', 'description' => 'At or below the alert threshold']];
    $html = Blade::render('<x-records-hero eyebrow="Shop Admin Dashboard" title="Shop Dashboard" mobile-title="Dashboard" description="Review your shop." :stats="$stats" :live="true" />', compact('stats'));
    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    expect($xpath->query('//h1')->length)->toBe(1)
        ->and($xpath->query('//h1/span[@class="workspace-desktop-copy"]')->item(0)->textContent)->toBe('Shop Dashboard')
        ->and($xpath->query('//h1/span[@class="workspace-mobile-copy"]')->item(0)->textContent)->toBe('Dashboard')
        ->and($xpath->query('//p[contains(@class,"workspace-mobile-redundant")]')->length)->toBe(3)
        ->and($html)->toContain('73', 'Low Stock', 'pageSummary[0]', 'Review your shop.', 'At or below the alert threshold');
});

test('secondary actions retain one original destination and accessible disclosure controls', function (): void {
    $html = Blade::render('<x-mobile-actions id="inventory-tools"><a href="/products/export">Export CSV</a><a href="/import">Import products</a></x-mobile-actions>');
    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    expect($xpath->query('//button[@type="button" and @aria-label="More actions" and @aria-controls="inventory-tools"]')->length)->toBe(1)
        ->and($xpath->query('//*[@id="inventory-tools"]/a')->length)->toBe(2)
        ->and($xpath->query('//a[@href="/products/export"]')->length)->toBe(1)
        ->and($html)->toContain(':aria-expanded', '@keydown.escape', '@click.outside');
});

test('long mobile help stays available behind a disclosure without removing desktop content', function (): void {
    $html = Blade::render('<x-mobile-help id="export-help" label="CSV export details"><p>All matching records across every page.</p></x-mobile-help>');
    expect($html)->toContain('aria-controls="export-help"', ':aria-expanded', 'All matching records across every page.', 'workspace-mobile-help-copy', 'CSV export details');
});

test('grouped export links encode filtered query parameters only once', function (): void {
    $destination = '/products/export?q=Memory&sort=price&direction=desc&stock_status=low';
    $html = Blade::render('<x-mobile-actions id="export-tools"><x-button :href="$destination" variant="secondary">Export CSV</x-button></x-mobile-actions>', compact('destination'));
    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    expect($xpath->query('//a')->item(0)->getAttribute('href'))->toBe($destination);
});
