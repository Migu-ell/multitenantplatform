<?php

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

test('shared fields associate labels and validation messages without repopulating passwords', function (): void {
    view()->share('errors', (new ViewErrorBag)->put('default', new MessageBag(['role' => 'Choose an allowed role.'])));
    $html = Blade::render('<x-input name="email" id="contact-email" label="Email" error="Enter a valid email." aria-describedby="email-help" required /><x-select name="role" id="staff-role" label="Role" :options="[\'cashier\' => \'Cashier\']" required /><x-input name="password" type="password" value="never-show-this" label="Password" />');
    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    expect($xpath->query('//label[@for="contact-email"]')->length)->toBe(1)
        ->and($xpath->query('//input[@id="contact-email" and @aria-invalid="true" and @aria-describedby="email-help contact-email-error" and @required]')->length)->toBe(1)
        ->and($xpath->query('//p[@id="contact-email-error"]')->item(0)->textContent)->toBe('Enter a valid email.')
        ->and($xpath->query('//select[@id="staff-role" and @aria-describedby="staff-role-error" and @aria-invalid="true"]')->length)->toBe(1)
        ->and($xpath->query('//input[@type="password"]')->item(0)->getAttribute('value'))->toBe('')
        ->and($html)->not->toContain('never-show-this');
});

test('disabled link buttons cannot navigate and enabled links retain their destination', function (): void {
    $html = Blade::render('<x-button href="/disabled-destination" disabled>Unavailable</x-button><x-button href="/working-destination">Continue</x-button>');
    expect($html)->toContain('aria-disabled="true"', 'tabindex="-1"', 'href="/working-destination"')
        ->not->toContain('href="/disabled-destination"');
});

test('pagination keeps the active filter context but resets the old page', function (): void {
    request()->query->replace(['q' => 'low', 'stock_status' => 'low', 'sort' => 'price', 'direction' => 'desc', 'page' => 4, 'per_page' => 10]);
    $paginator = new LengthAwarePaginator([], 80, 10, 4, ['path' => '/products']);
    $html = Blade::render('<x-records-pagination :paginator="$paginator" id="product-page-size" />', compact('paginator'));
    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    expect($xpath->query('//form/input[@name="stock_status" and @value="low"]')->length)->toBe(1)
        ->and($xpath->query('//form/input[@name="q" and @value="low"]')->length)->toBe(1)
        ->and($xpath->query('//form/input[@name="page" or @name="per_page"]')->length)->toBe(0)
        ->and($xpath->query('//label[@for="product-page-size"]')->length)->toBe(1);
});

test('applied filters escape search text and distinguish stock labels from literal search terms', function (): void {
    request()->query->replace(['q' => '<script>low</script>', 'stock_status' => 'low', 'sort' => 'newest', 'direction' => ['invalid']]);
    $html = Blade::render('<x-active-filters clear-url="/products" :fields="[\'q\' => \'Search\', \'stock_status\' => \'Stock\', \'sort\' => \'Sort\', \'direction\' => \'Direction\']" />');
    expect($html)->toContain('Low stock', '&lt;script&gt;low&lt;/script&gt;', 'Applied filters')
        ->not->toContain('<script>', 'Newest', 'Invalid');
});

test('summary cards distinguish transaction count from revenue without changing live values', function (): void {
    $stats = [['label' => 'Sales This Month', 'value' => '44'], ['label' => 'Sales Value Today', 'value' => '120.00']];
    $html = Blade::render('<x-records-hero eyebrow="Shop" title="Dashboard" description="Summary" :stats="$stats" scope="Monthly performance" :live="true" />', compact('stats'));
    expect($html)->toContain('Transactions this month', 'Revenue today', '44', '120.00', 'summaryLabel(', 'pageSummary[1]', 'Monthly performance');
});

test('modal fallback focus quotes negative tabindex values in its CSS selector', function (): void {
    $html = Blade::render('<x-modal name="focus-regression" label="Details" focusable><button type="button">Close details</button></x-modal>');
    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    $expression = $xpath->query('//*[@x-data]')->item(0)->getAttribute('x-data');
    expect($expression)->toContain('[tabindex="-1"]')->not->toContain('[tabindex=-1]');
});

test('summary refresh aligns with the month input without changing either control action', function (): void {
    $options = [['value' => '2026-10', 'label' => 'October 2026']];
    $html = Blade::render('<x-page-summary-hero page="dashboard" eyebrow="Shop" title="Dashboard" description="Summary" month="2026-10"><x-slot:actions><x-summary-month-filter :options="$options" selected="2026-10" /></x-slot:actions></x-page-summary-hero>', compact('options'));
    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    $button = $xpath->query('//button[contains(@class,"workspace-summary-refresh")]')->item(0);
    expect(explode(' ', $button->getAttribute('class')))->toContain('self-end')
        ->and(explode(' ', $button->getAttribute('class')))->toContain('h-11', 'w-11')
        ->and(trim($button->textContent))->toBe('')
        ->and($button->getAttribute('aria-label'))->toBe('Refresh now')
        ->and($button->getAttribute('title'))->toBe('Refresh now')
        ->and($html)->not->toContain('Auto-refresh on')
        ->and($html)->toContain('manualRefresh()')
        ->and($html)->toContain('xl:grid-cols-[minmax(0,1fr)_minmax(20rem,30rem)]')
        ->and($html)->not->toContain('lg:grid-cols-[minmax(0,1fr)_minmax(20rem,30rem)]')
        ->and($xpath->query('//select[@id="summary-month" and @name="month" and @onchange="this.form.submit()"]')->length)->toBe(1)
        ->and($xpath->query('//label[@for="summary-month"]')->item(0)->textContent)->toBe('Reporting month');
    expect($xpath->query('//select[@id="summary-month"]/ancestor::form/following-sibling::div[contains(@class,"workspace-refresh-status")]/button[contains(@class,"workspace-summary-refresh")]')->length)->toBe(1)
        ->and($xpath->query('//button[contains(@class,"workspace-summary-refresh")]/following-sibling::*[1][contains(@class,"update-health")]')->length)->toBe(1);
});

test('sort and reporting month dropdowns reserve room for the caret and preserve their selected values', function (): void {
    $options = [['value' => '2026-09', 'label' => 'September 2026']];
    $html = Blade::render('<x-list-sort id="caret-sort" value="oldest" /><x-summary-month-filter :options="$options" selected="2026-09" />', compact('options'));
    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    foreach (['caret-sort', 'summary-month'] as $id) {
        $select = $xpath->query('//select[@id="'.$id.'"]')->item(0);
        expect(explode(' ', $select->getAttribute('class')))->toContain('pr-10');
    }
    expect(explode(' ', $xpath->query('//select[@id="summary-month"]')->item(0)->getAttribute('class')))->toContain('min-w-48')
        ->and($xpath->query('//select[@id="caret-sort"]/option[@value="oldest" and @selected]')->length)->toBe(1)
        ->and($xpath->query('//select[@id="summary-month"]/option[@value="2026-09" and @selected]')->length)->toBe(1)
        ->and($xpath->query('//select[@id="summary-month"]')->item(0)->getAttribute('onchange'))->toBe('this.form.submit()');
});
