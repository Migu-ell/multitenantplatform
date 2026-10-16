<?php

use App\Models\CentralUser;
use App\Support\Legal\PolicyDocument;

it('serves the current policy sources to guests on the central host', function () {
    $this->get('http://localhost/terms')
        ->assertOk()
        ->assertViewIs('legal.show')
        ->assertViewHas('policy', function (array $policy): bool {
            return $policy['title'] === 'Terms and Conditions'
                && $policy['version'] === '1.1'
                && $policy['effectiveDate'] === '9 October 2026'
                && $policy['isDraft'] === false
                && str_contains($policy['html'], 'href="'.rtrim(config('app.url'), '/').'/privacy"')
                && str_contains($policy['html'], '<h2 id="1-project-and-evaluation-access">')
                && str_contains($policy['html'], 'Miguel Romero')
                && str_contains($policy['html'], 'John Angelo Carandang')
                && str_contains($policy['html'], 'Jarell Cyrus Paulite')
                && str_contains($policy['html'], '23-30094@g.batstate-u.edu.ph')
                && str_contains($policy['html'], 'Access is free and planned for one calendar month')
                && count($policy['contents']) === 7;
        });

    $this->get('http://localhost/privacy')
        ->assertOk()
        ->assertViewIs('legal.show')
        ->assertViewHas('policy', function (array $policy): bool {
            return $policy['title'] === 'Privacy Policy'
                && $policy['version'] === '1.1'
                && $policy['isDraft'] === false
                && str_contains($policy['html'], 'href="'.rtrim(config('app.url'), '/').'/terms"')
                && str_contains($policy['html'], '<table>')
                && str_contains($policy['html'], 'Miguel Romero')
                && str_contains($policy['html'], 'John Angelo Carandang')
                && str_contains($policy['html'], 'Jarell Cyrus Paulite')
                && str_contains($policy['html'], '23-30094@g.batstate-u.edu.ph')
                && str_contains($policy['html'], 'team-managed rehearsal infrastructure')
                && str_contains($policy['html'], 'questionnaires, consent forms and evaluation notes manually, separately from the Platform')
                && str_contains($policy['html'], 'Manual study records have their own retention rule')
                && ! str_contains($policy['html'], '<td>Voluntary evaluation</td>')
                && count($policy['contents']) === 7;
        });
});

it('keeps legal pages available to signed-in central users', function () {
    $user = new CentralUser;
    $user->id = 1;
    $user->role = 'super_admin';

    $this->actingAs($user, 'central')
        ->get('http://localhost/terms')
        ->assertOk();
});

it('does not expose central policy routes on tenant hosts', function () {
    $this->get('http://sample.localhost/terms')->assertNotFound();
    $this->get('http://sample.localhost/privacy')->assertNotFound();
});

it('serves completed policies ready for acceptance', function () {
    $repository = app(PolicyDocument::class);

    expect($repository->bothReady())->toBeTrue();
    expect($repository->load('terms')['html'])->not->toContain('<h1');
    expect($repository->load('privacy')['html'])->not->toContain('privacy-policy.md');
});

it('strips raw HTML and unsafe links while assigning unique heading anchors', function () {
    $directory = storage_path('framework/testing/legal-render-'.bin2hex(random_bytes(8)));
    mkdir($directory, 0700, true);

    try {
        $markdown = <<<'MARKDOWN'
# Terms and Conditions

**Multi Tenant Platform (MTP)**  
**Effective date:** 1 January 2026  
**Last updated:** 1 January 2026  
**Version:** 1.0

## Same Heading

<script>window.bad()</script>

[unsafe](javascript:alert(1)) and [data](data:text/html,evil).

## Same Heading

| Name | Value |
| --- | --- |
| Safe | Kept |
MARKDOWN;
        file_put_contents($directory.'/terms-of-service.md', $markdown);
        $policy = (new PolicyDocument($directory))->load('terms');

        expect($policy['html'])
            ->toContain('<h2 id="same-heading">', '<h2 id="same-heading-2">', '<table>')
            ->not->toContain('<script', 'href="javascript:', 'href="data:');
        expect($policy['contents'])->toBe([
            ['id' => 'same-heading', 'title' => 'Same Heading'],
            ['id' => 'same-heading-2', 'title' => 'Same Heading'],
        ]);
        expect(fn () => (new PolicyDocument($directory))->load('unknown'))->toThrow(RuntimeException::class);
    } finally {
        unlink($directory.'/terms-of-service.md');
        rmdir($directory);
    }
});

it('requires complete, current and valid policy effective dates before acceptance', function () {
    $directory = storage_path('framework/testing/legal-ready-'.bin2hex(random_bytes(8)));
    mkdir($directory, 0700, true);

    try {
        $source = static fn (string $date, string $body = 'Ready.'): string => <<<MARKDOWN
# Policy

**Multi Tenant Platform (MTP)**  
**Effective date:** {$date}  
**Last updated:** 1 January 2026  
**Version:** 1.0

{$body}
MARKDOWN;
        $terms = $directory.'/terms-of-service.md';
        $privacy = $directory.'/privacy-policy.md';
        file_put_contents($terms, $source('1 January 2026'));
        file_put_contents($privacy, $source('2026-01-01'));
        $repository = new PolicyDocument($directory);

        expect($repository->bothReady())->toBeTrue();

        file_put_contents($terms, $source('31 February 2026'));
        expect($repository->bothReady())->toBeFalse();

        file_put_contents($terms, $source('31 December 2099'));
        expect($repository->bothReady())->toBeFalse();

        file_put_contents($terms, $source('1 January 2026', 'Contact [Support email].'));
        expect($repository->bothReady())->toBeFalse();
    } finally {
        unlink($directory.'/terms-of-service.md');
        unlink($directory.'/privacy-policy.md');
        rmdir($directory);
    }
});
