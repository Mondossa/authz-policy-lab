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
use Illuminate\Console\ManuallyFailedException;
use Illuminate\Database\Seeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PlaygroundAccountsSeeder extends Seeder
{
    private const array ACCOUNTS = [
        'owner' => OrganizationRole::OrgOwner,
        'admin' => OrganizationRole::OrgAdmin,
        'member' => OrganizationRole::Member,
        'auditor' => OrganizationRole::Auditor,
        'viewer' => OrganizationRole::Viewer,
    ];

    public function run(OrganizationContext $context): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new ManuallyFailedException('Playground accounts can only be seeded in local or testing environments.');
        }

        $emails = array_map(static fn (string $account): string => $account.'@policy-lab.test', array_keys(self::ACCOUNTS));

        try {
            $password = $this->createAccounts($context, $emails);
        } catch (ManuallyFailedException $exception) {
            throw $exception;
        } catch (UniqueConstraintViolationException) {
            throw new ManuallyFailedException('A database uniqueness rule prevented seeding. Check whether demo accounts already exist.');
        } catch (PDOException) {
            throw new ManuallyFailedException('The demo database could not be read or written. Check the database connection and run the pending migrations.');
        } catch (Throwable) {
            throw new ManuallyFailedException('An unexpected error interrupted demo account creation. No credentials were printed.');
        }

        $this->command->line('Local demo sign-in emails');
        foreach ($emails as $email) {
            $this->command->line($email);
        }

        $this->command->getOutput()->writeln('Shared demo password: '.$password, OutputInterface::OUTPUT_RAW);
    }

    /** @param list<string> $emails */
    private function createAccounts(OrganizationContext $context, array $emails): string
    {
        if (User::query()->whereIn('email', $emails)->exists()) {
            throw new ManuallyFailedException('A demo email already exists. Sign in with the password chosen when those accounts were seeded.');
        }

        try {
            $password = $this->command?->secret('Choose a shared local demo password (12–72 bytes)', fallback: false);
        } catch (ConsoleRuntimeException $exception) {
            throw new ManuallyFailedException('Password entry was unavailable. Run php artisan db:seed in an interactive terminal.', previous: $exception);
        }

        if ($password === null || (is_string($password) && trim($password) === '')) {
            throw new ManuallyFailedException('No password was entered. Run php artisan db:seed in a terminal and enter a demo password.');
        }

        if (! is_string($password) || strlen($password) < 12 || strlen($password) > 72 || preg_match('/[\x00-\x1f\x7f]/', $password) === 1) {
            throw new ManuallyFailedException('Choose a password between 12 and 72 bytes without control characters.');
        }

        DB::transaction(static function () use ($context, $password): void {
            $organization = Organization::factory()->create(['name' => 'Playground demo']);
            $context->run($organization->getKey(), static function () use ($organization, $password): void {
                $brief = Resource::factory()->for($organization)->create(['name' => 'Project brief']);
                Resource::factory()->for($organization)->create(['name' => 'Restricted archive']);

                foreach (self::ACCOUNTS as $account => $role) {
                    $user = User::factory()->create([
                        'name' => 'Demo '.ucfirst($account),
                        'email' => $account.'@policy-lab.test',
                        'password' => $password,
                        'remember_token' => null,
                    ]);

                    Membership::factory()->for($organization)->for($user)->create(['role' => $role]);
                    Policy::factory()->for($organization)->for($brief)->create(['role' => $role]);
                }
            });
        });

        return $password;
    }
}
