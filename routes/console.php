<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('subscriptions:process-lifecycle')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onOneServer();

Schedule::command('subscriptions:reconcile-payments --limit=50')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

Schedule::command('cafe-promotions:process-lifecycle --limit=100')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onOneServer();
