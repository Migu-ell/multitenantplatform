<?php

use Symfony\Component\Process\Process;

test('forecasting config requires an explicit true environment setting', function (?string $setting, bool $expected): void {
    $process = new Process([
        PHP_BINARY,
        '-r',
        'require "vendor/autoload.php"; $services = require "config/services.php"; echo json_encode($services["ml_forecasting_enabled"]);',
    ], dirname(__DIR__, 2), ['ML_FORECASTING_ENABLED' => $setting ?? false]);
    $process->mustRun();

    expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe($expected);
})->with([
    'missing flag' => [null, false],
    'disabled flag' => ['false', false],
    'explicit enablement' => ['true', true],
]);
