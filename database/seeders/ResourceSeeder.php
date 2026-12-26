<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\OrganizationRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class ResourceSeeder extends Seeder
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
            $owner = User::factory()->create(['password' => Str::random(48)]);
            self::seedFor($owner, $context);
        });
    }

    public static function seedFor(User $owner, OrganizationContext $context): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('Playground fixtures are available only in local and testing environments.');
        }

        DB::transaction(static function () use ($context, $owner): void {
            $organization = Organization::factory()->create(['name' => 'Playground demo']);
            $context->run($organization->getKey(), static function () use ($organization, $owner): void {
                Membership::factory()->for($organization)->for($owner)->create([
                    'role' => OrganizationRole::OrgOwner,
                ]);
                $resource = Resource::factory()->for($organization)->for($owner, 'owner')->create(['name' => 'Project brief']);
                Resource::factory()->for($organization)->create(['name' => 'Restricted archive']);
                Policy::factory()->for($organization)->for($resource)->create([
                    'role' => OrganizationRole::OrgOwner,
                    'owner_only' => true,
                ]);
            });
        });
    }
}
