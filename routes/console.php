<?php

use App\Actions\IdempotentMutation;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('idempotency:prune', function (IdempotentMutation $mutations): void {
    $mutations->pruneExpired();
})->purpose('Prune expired idempotency keys');

Schedule::command('idempotency:prune')->hourly();
