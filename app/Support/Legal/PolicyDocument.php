<?php

declare(strict_types=1);

namespace App\Support\Legal;

use DateTimeImmutable;
use DateTimeZone;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use RuntimeException;

final class PolicyDocument
{
    private const FILES = [
        'terms' => 'terms-of-service.md',
        'privacy' => 'privacy-policy.md',
    ];

    public function __construct(private readonly ?string $documentsDirectory = null) {}

    public function bothReady(): bool
    {
        return $this->isReady('terms') && $this->isReady('privacy');
    }

    public function isReady(string $name): bool
    {
        $policy = $this->load($name);
        if ($policy['isDraft'] || $policy['version'] === '') {
            return false;
        }

        $date = $this->parseEffectiveDate($policy['effectiveDate']);

        return $date !== false && $date <= new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
    }

    /**
     * @return array{title: string, version: string, effectiveDate: string, lastUpdated: string, isDraft: bool, html: string, contents: array<int, array{id: string, title: string}>}
     */
    public function load(string $name): array
    {
        if (! isset(self::FILES[$name])) {
            throw new RuntimeException('Unknown legal policy.');
        }

        $directory = $this->documentsDirectory ?? (string) config('legal.documents_directory', base_path('docs/legal'));
        $markdown = file_get_contents(rtrim($directory, '/').'/'.self::FILES[$name]);

        if ($markdown === false) {
            throw new RuntimeException('Legal policy source is unavailable.');
        }

        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $lines = explode("\n", $markdown);
        $title = $this->title($lines);
        $version = $this->metadata($lines, 'Version');
        $effectiveDate = $this->metadata($lines, 'Effective date');
        $lastUpdated = $this->metadata($lines, 'Last updated');
        $body = $this->body($lines);
        $body = str_replace(
            ['](terms-of-service.md)', '](privacy-policy.md)'],
            [']('.$this->centralUrl('/terms').')', ']('.$this->centralUrl('/privacy').')'],
            $body
        );

        $converter = new GithubFlavoredMarkdownConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
        $html = (string) $converter->convert($body);
        $contents = [];
        $seen = [];
        $html = preg_replace_callback('/<h2>(.*?)<\/h2>/s', static function (array $matches) use (&$contents, &$seen): string {
            $heading = trim(html_entity_decode(strip_tags($matches[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $base = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($heading)) ?? '', '-');
            $base = $base !== '' ? $base : 'section';
            $seen[$base] = ($seen[$base] ?? 0) + 1;
            $id = $seen[$base] === 1 ? $base : $base.'-'.$seen[$base];
            $contents[] = ['id' => $id, 'title' => $heading];

            return '<h2 id="'.$id.'">'.$matches[1].'</h2>';
        }, $html) ?? $html;

        return [
            'title' => $title,
            'version' => $version,
            'effectiveDate' => $effectiveDate,
            'lastUpdated' => $lastUpdated,
            'isDraft' => preg_match('/\[[^\]\r\n]+\](?!\()/', $markdown) === 1,
            'html' => $html,
            'contents' => $contents,
        ];
    }

    /** @param array<int, string> $lines */
    private function title(array $lines): string
    {
        if (! preg_match('/^# (.+)$/', $lines[0] ?? '', $matches)) {
            throw new RuntimeException('Legal policy title is missing.');
        }

        return trim($matches[1]);
    }

    /** @param array<int, string> $lines */
    private function metadata(array $lines, string $label): string
    {
        foreach (array_slice($lines, 0, 12) as $line) {
            if (preg_match('/^\*\*'.preg_quote($label, '/').':\*\*\s*(.*?)\s*$/', $line, $matches)) {
                return trim($matches[1]);
            }
        }

        throw new RuntimeException("Legal policy {$label} is missing.");
    }

    /** @param array<int, string> $lines */
    private function body(array $lines): string
    {
        $index = 1;
        while (isset($lines[$index]) && (trim($lines[$index]) === ''
            || preg_match('/^\*\*(?:Multi Tenant Platform \(MTP\)|Effective date:|Last updated:|Version:)/', $lines[$index]))) {
            $index++;
        }

        return implode("\n", array_slice($lines, $index));
    }

    private function centralUrl(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }

    private function parseEffectiveDate(string $value): DateTimeImmutable|false
    {
        foreach (['j F Y', 'Y-m-d'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('Asia/Manila'));
            if ($date !== false && DateTimeImmutable::getLastErrors() === false && $date->format($format) === $value) {
                return $date;
            }
        }

        return false;
    }
}
