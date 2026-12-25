<?php

declare(strict_types=1);

use App\Models\Policy;
use Carbon\CarbonImmutable;
use Tests\TestCase;

uses(TestCase::class);

test('policy attributes are conjunctive and time windows include only their start', function (
    ?string $environment,
    string $time,
    bool $ownsResource,
    bool $matches,
) {
    $policy = new Policy([
        'environment' => 'testing',
        'starts_at' => '2026-07-15 10:00:00',
        'ends_at' => '2026-07-15 11:00:00',
        'owner_only' => true,
    ]);

    expect($policy->matchesAttributes($environment, CarbonImmutable::parse($time, 'UTC'), $ownsResource))
        ->toBe($matches);
})->with([
    'inclusive start' => ['testing', '2026-07-15 10:00:00', true, true],
    'exclusive end' => ['testing', '2026-07-15 11:00:00', true, false],
    'before start' => ['testing', '2026-07-15 09:59:59', true, false],
    'wrong environment' => ['production', '2026-07-15 10:30:00', true, false],
    'missing environment' => [null, '2026-07-15 10:30:00', true, false],
    'no ownership' => ['testing', '2026-07-15 10:30:00', false, false],
]);

test('unrestricted policy attributes do not require an owner or environment', function () {
    expect((new Policy)->matchesAttributes(null, CarbonImmutable::parse('2026-07-15 10:30:00', 'UTC'), false))
        ->toBeTrue();
});
