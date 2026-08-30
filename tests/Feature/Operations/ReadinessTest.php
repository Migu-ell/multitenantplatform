<?php

declare(strict_types=1);

use App\Support\Operations\ApplicationReadiness;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use RuntimeException as TestRuntimeException;

test('liveness remains independent from databases and redis', function (): void {
    $this->getJson('/up')
        ->assertOk();
});

test('readiness succeeds only when every dependency is available', function (): void {
    $readiness = Mockery::mock(ApplicationReadiness::class);
    $readiness->shouldReceive('check')->once()->andReturn([
        'ready' => true,
        'checks' => [
            'central_database' => true,
            'redis' => true,
            'provisioning_queue' => true,
        ],
    ]);
    app()->instance(ApplicationReadiness::class, $readiness);

    $this->getJson('/ready')
        ->assertOk()
        ->assertExactJson([
            'status' => 'ready',
            'checks' => [
                'central_database' => true,
                'redis' => true,
                'provisioning_queue' => true,
            ],
        ]);
});

test('database failure makes readiness fail without exposing an exception', function (): void {
    $readiness = Mockery::mock(ApplicationReadiness::class);
    $readiness->shouldReceive('check')->once()->andReturn([
        'ready' => false,
        'checks' => [
            'central_database' => false,
            'redis' => true,
            'provisioning_queue' => false,
        ],
    ]);
    app()->instance(ApplicationReadiness::class, $readiness);

    $this->getJson('/ready')
        ->assertStatus(503)
        ->assertJsonMissing(['exception'])
        ->assertJsonPath('checks.central_database', false);
});

test('redis failure makes readiness fail without exposing an exception', function (): void {
    $readiness = Mockery::mock(ApplicationReadiness::class);
    $readiness->shouldReceive('check')->once()->andReturn([
        'ready' => false,
        'checks' => [
            'central_database' => true,
            'redis' => false,
            'provisioning_queue' => true,
        ],
    ]);
    app()->instance(ApplicationReadiness::class, $readiness);

    $this->getJson('/ready')
        ->assertStatus(503)
        ->assertJsonMissing(['exception'])
        ->assertJsonPath('checks.redis', false);
});

test('readiness probe converts a central connection failure into unavailable state', function (): void {
    $databases = Mockery::mock(ConnectionResolverInterface::class);
    $databases->shouldReceive('connection')
        ->once()
        ->with('central')
        ->andThrow(new TestRuntimeException('connection detail must stay private'));

    $redisConnection = Mockery::mock();
    $redisConnection->shouldReceive('ping')->once()->andReturn(true);
    $redis = Mockery::mock(RedisFactory::class);
    $redis->shouldReceive('connection')->once()->with('default')->andReturn($redisConnection);

    $result = (new ApplicationReadiness($databases, $redis))->check();

    expect($result)->toBe([
        'ready' => false,
        'checks' => [
            'central_database' => false,
            'redis' => true,
            'provisioning_queue' => false,
        ],
    ]);
});

test('readiness probe converts a redis connection failure into unavailable state', function (): void {
    $central = Mockery::mock(ConnectionInterface::class);
    $central->shouldReceive('selectOne')->twice()->andReturn((object) ['value' => 1]);
    $databases = Mockery::mock(ConnectionResolverInterface::class);
    $databases->shouldReceive('connection')->once()->with('central')->andReturn($central);

    $redis = Mockery::mock(RedisFactory::class);
    $redis->shouldReceive('connection')
        ->once()
        ->with('default')
        ->andThrow(new TestRuntimeException('connection detail must stay private'));

    $result = (new ApplicationReadiness($databases, $redis))->check();

    expect($result)->toBe([
        'ready' => false,
        'checks' => [
            'central_database' => true,
            'redis' => false,
            'provisioning_queue' => true,
        ],
    ]);
});
