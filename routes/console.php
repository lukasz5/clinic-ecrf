<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('clinic:heartbeat scheduler')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(3);

Schedule::command('clinic:purge-inbound-payloads')
    ->hourly()
    ->onOneServer()
    ->withoutOverlapping(65);

Schedule::command('clinic:regulated-operations-sweep')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping(10);

Schedule::command('clinic:privacy-operations-sweep')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(3);

Schedule::command('clinic:audit-chain-sweep')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping(60);
