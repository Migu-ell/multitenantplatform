<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('imports:purge')
    ->dailyAt('02:15')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('imports:dispatch-pending')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('history-imports:dispatch-pending')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('history-imports:purge')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->onOneServer();
