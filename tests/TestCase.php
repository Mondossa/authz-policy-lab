<?php

declare(strict_types=1);

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function actingAsVerified(User $user): static
    {
        if (! $user->twoFactorEnabled() && $user->requiresTwoFactor()) {
            $state = User::factory()->withTwoFactor()->make();
            $user->forceFill([
                'two_factor_secret' => $state->two_factor_secret,
                'two_factor_version' => $state->two_factor_version,
            ])->save();
        }

        return $this->actingAs($user, 'web')->withSession(['two_factor.proof' => $user->twoFactorProof()]);
    }

    public function createApplication(): Application
    {
        $app = parent::createApplication();

        if (getenv('AUTHZ_POSTGRES_TEST') === '1') {
            PostgresTestDatabase::assertConnected();
        }

        return $app;
    }
}
