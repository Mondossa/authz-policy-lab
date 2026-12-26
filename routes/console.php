<?php

use App\Actions\IdempotentMutation;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Database\Seeders\ResourceSeeder;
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

Artisan::command('playground:demo {email}', function (OrganizationContext $context): int {
    if (! app()->environment('local')) {
        $this->error('This command requires the local environment.');

        return 1;
    }

    $user = User::query()->where('email', $this->argument('email'))->first();
    if ($user === null) {
        $this->error('No existing account matched.');

        return 1;
    }

    ResourceSeeder::seedFor($user, $context);
    $this->info('Playground demo created.');

    return 0;
})->purpose('Seed a demo organization for an existing local account');
