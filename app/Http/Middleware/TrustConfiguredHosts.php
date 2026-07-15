<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustHosts;

class TrustConfiguredHosts extends TrustHosts
{
    public function hosts(): array
    {
        $canonicalHost = trim((string) config('app.canonical_host'));
        $hosts = collect(config('app.trusted_hosts', []))
            ->filter()
            ->map(static fn (string $host): string => '^'.preg_quote(trim($host), '/').'$')
            ->values()
            ->all();

        if ($canonicalHost !== '') {
            $hosts[] = '^(.+\.)?'.preg_quote($canonicalHost, '/').'$';
        }

        return array_values(array_unique($hosts));
    }
}
