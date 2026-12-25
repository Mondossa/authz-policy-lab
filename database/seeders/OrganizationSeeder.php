<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\OrganizationRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrganizationSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(OrganizationContext $context): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(static function () use ($context): void {
            $organization = Organization::factory()->create();
            $owner = User::factory()->create(['password' => Str::random(48)]);

            $context->run($organization->getKey(), static function () use ($organization, $owner): void {
                Membership::factory()->for($organization)->for($owner)->create([
                    'role' => OrganizationRole::OrgOwner,
                ]);
            });
        });
    }
}
