<?php

declare(strict_types=1);

namespace App\Support\Operations;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\ConnectionResolverInterface;
use Throwable;

class ApplicationReadiness
{
    public function __construct(
        private readonly ConnectionResolverInterface $databases,
        private readonly RedisFactory $redis,
    ) {}

    /**
     * @return array{ready: bool, checks: array{central_database: bool, redis: bool, provisioning_queue: bool}}
     */
    public function check(): array
    {
        $checks = [
            'central_database' => false,
            'redis' => false,
            'provisioning_queue' => false,
        ];

        try {
            $central = $this->databases->connection('central');
            $central->selectOne('SELECT 1');
            $checks['central_database'] = true;

            $queue = config('queue.connections.central_database');
            if (is_array($queue)
                && ($queue['driver'] ?? null) === 'database'
                && ($queue['connection'] ?? null) === 'central'
                && ($queue['table'] ?? null) === 'jobs'
            ) {
                $central->selectOne('SELECT 1 FROM `jobs` LIMIT 1');
                $checks['provisioning_queue'] = true;
            }
        } catch (Throwable) {
            // Readiness exposes component state only. Exception details stay out of HTTP responses.
        }

        try {
            $pong = $this->redis->connection('default')->ping();
            $checks['redis'] = $pong === true || strtoupper((string) $pong) === 'PONG';
        } catch (Throwable) {
            // A Redis outage makes this instance unready without leaking connection details.
        }

        return [
            'ready' => ! in_array(false, $checks, true),
            'checks' => $checks,
        ];
    }
}
