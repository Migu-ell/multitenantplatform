<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TrustConfiguredProxies extends TrustProxies
{
    protected function proxies(): array
    {
        return array_values(array_filter(
            config('app.trusted_proxies', []),
            static function (string $proxy): bool {
                if (in_array($proxy, ['*', '**', 'REMOTE_ADDR'], true)) {
                    throw new InvalidArgumentException('TRUSTED_PROXIES must contain explicit IP addresses or CIDR ranges.');
                }

                [$address, $prefix] = array_pad(explode('/', $proxy, 2), 2, null);

                if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                    throw new InvalidArgumentException("Invalid trusted proxy address: {$proxy}");
                }

                if ($prefix === null) {
                    return true;
                }

                $maximum = str_contains($address, ':') ? 128 : 32;

                if (filter_var($prefix, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 0, 'max_range' => $maximum],
                ]) === false) {
                    throw new InvalidArgumentException("Invalid trusted proxy CIDR: {$proxy}");
                }

                return true;
            }
        ));
    }

    protected function headers(): int
    {
        $headers = (int) config('app.trusted_proxy_headers', 26);
        $supported = Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_PREFIX;

        if ($headers < 1 || ($headers & ~$supported) !== 0) {
            throw new InvalidArgumentException('TRUSTED_PROXY_HEADERS contains an unsupported header bit.');
        }

        return $headers;
    }
}
