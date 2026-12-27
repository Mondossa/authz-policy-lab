<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ApplicationClient;
use App\Models\Organization;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\NewAccessToken;

#[Signature('authz:application-token {organization : Organization ID} {client : Application name} {--revoke= : Revoke a token by ID}')]
#[Description('Issue or revoke an organization-scoped application authorization token')]
class ManageApplicationToken extends Command
{
    public function handle(): int
    {
        $organizationId = filter_var($this->argument('organization'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $name = trim((string) $this->argument('client'));
        if ($organizationId === false || $name === '' || mb_strlen($name) > 100) {
            $this->error('Provide a positive organization ID and an application name of 1–100 characters.');

            return self::INVALID;
        }

        $organization = Organization::query()->find($organizationId);
        if ($organization === null) {
            $this->error('Organization not found.');

            return self::FAILURE;
        }

        if ($this->option('revoke') !== null) {
            return $this->revoke($organization, $name, (string) $this->option('revoke'));
        }

        $issued = DB::transaction(static function () use ($organization, $name): NewAccessToken {
            $client = $organization->applicationClients()->firstOrCreate(['name' => $name]);

            return $client->createToken($name, [ApplicationClient::AUTHORIZE_ABILITY], now()->addDays(30));
        });

        $this->info('Token '.$issued->accessToken->getKey().' expires in 30 days. Store it in your backend’s secret configuration.');
        $this->line($issued->plainTextToken);

        return self::SUCCESS;
    }

    private function revoke(Organization $organization, string $name, string $id): int
    {
        $tokenId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($tokenId === false) {
            $this->error('Provide a positive token ID to revoke.');

            return self::INVALID;
        }

        $client = $organization->applicationClients()->where('name', $name)->first();
        if ($client === null || $client->tokens()->whereKey($tokenId)->delete() !== 1) {
            $this->error('Token not found for this organization and application.');

            return self::FAILURE;
        }

        $this->info('Application token revoked.');

        return self::SUCCESS;
    }
}
