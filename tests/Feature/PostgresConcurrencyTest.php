<?php

declare(strict_types=1);

use App\Actions\AuditTrail;
use App\Enums\OrganizationRole;
use App\Models\AuditLog;
use App\Models\IdempotencyKey;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\PostgresTestDatabase;

test('concurrent mutations serialize replays and append the correct number of audit entries', function (array $keys, array $names, array $statuses, int $writes, bool $differentActors = false) {
    $organization = Organization::factory()->create();
    $context = app(OrganizationContext::class);
    $createToken = static function () use ($organization, $context): string {
        $actor = User::factory()->withTwoFactor()->create();
        $context->run($organization->id, fn (): Membership => Membership::factory()->for($organization)
            ->for($actor)->create(['role' => OrganizationRole::OrgOwner]));

        return $actor->createToken('postgres-concurrency')->plainTextToken;
    };
    $token = $createToken();
    $secondToken = $differentActors ? $createToken() : $token;
    $url = route('api.v1.organizations.resources.store', $organization, absolute: false);
    $raceId = 'authz-'.Str::random(12);
    $workers = [$raceId.'-1', $raceId.'-2'];
    $processes = [
        PostgresTestDatabase::mutationProcess($url, $token, $keys[0], $names[0], $workers[0]),
        PostgresTestDatabase::mutationProcess($url, $secondToken, $keys[1], $names[1], $workers[1]),
    ];
    $queuedBefore = DB::table('jobs')->where('queue', 'audit')->count();

    try {
        DB::transaction(static function () use ($organization, $processes, $workers, $differentActors): void {
            if ($differentActors) {
                DB::statement('select pg_advisory_xact_lock(cast(? as bigint))', [$organization->id]);
            } else {
                Organization::query()->lockForUpdate()->findOrFail($organization->id);
            }
            foreach ($processes as $process) {
                $process->start();
            }

            $deadline = microtime(true) + 35;
            do {
                DB::selectOne('select pg_stat_clear_snapshot()');
                $waiting = DB::selectOne(
                    "select count(*) as waiting from pg_stat_activity where application_name in (?, ?) and wait_event_type = 'Lock' and (not ? or wait_event = 'advisory')",
                    [...$workers, $differentActors],
                );
                if ((int) $waiting->waiting === 2) {
                    return;
                }

                foreach ($processes as $process) {
                    if (! $process->isRunning()) {
                        throw new RuntimeException('A request exited before both requests reached the database lock.');
                    }
                }
                usleep(50_000);
            } while (microtime(true) < $deadline);

            throw new RuntimeException('PostgreSQL did not observe both requests waiting for the lock.');
        });

        $responses = array_map(static function (Process $process): array {
            if ($process->wait() !== 0) {
                throw new RuntimeException('A concurrent request process failed.');
            }

            return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }, $processes);
    } finally {
        foreach ($processes as $process) {
            $process->stop();
        }
    }

    $actualStatuses = array_column($responses, 'status');
    sort($actualStatuses);
    expect($actualStatuses)->toBe($statuses);
    expect(DB::table('jobs')->where('queue', 'audit')->count() - $queuedBefore)->toBe($writes);

    if (! $differentActors && $keys[0] === $keys[1] && $names[0] === $names[1]) {
        expect($responses[0]['body'])->toBe($responses[1]['body']);
    }

    $context->run($organization->id, function () use ($organization, $writes): void {
        expect($organization->resources()->count())->toBe($writes)
            ->and(IdempotencyKey::query()->count())->toBe($writes);

        $events = AuditLog::query()->orderBy('sequence')->get();
        expect($events)->toHaveCount($writes);
        $previousHash = null;
        foreach ($events as $index => $event) {
            app(AuditTrail::class)->verify($event, $index + 1, $previousHash);
            $previousHash = $event->hash;
        }
    });
})->with([
    'same key and payload' => [['same', 'same'], ['First', 'First'], [201, 201], 1],
    'same key and different payload' => [['same', 'same'], ['First', 'Second'], [201, 422], 1],
    'different keys append a continuous chain' => [['first', 'second'], ['First', 'Second'], [201, 201], 2],
    'different actors reach the audit lock concurrently and can reuse the same key' => [['shared', 'shared'], ['First', 'Second'], [201, 201], 2, true],
]);
