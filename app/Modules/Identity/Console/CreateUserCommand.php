<?php

declare(strict_types=1);

namespace App\Modules\Identity\Console;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Creates an active console user, e.g. the first super admin:
 *   php artisan catapp:create-user admin@example.com "Asha Admin" --role=super_admin
 * Prints a generated password unless --password is given. Staff enrol TOTP on
 * their first sign-in.
 */
final class CreateUserCommand extends Command
{
    protected $signature = 'catapp:create-user {email} {name} {--role=* : role keys} {--password= : omit to generate one}';

    protected $description = 'Create an active staff or partner console user';

    public function handle(): int
    {
        $email = Str::lower((string) $this->argument('email'));
        /** @var list<string> $roleKeys */
        $roleKeys = (array) $this->option('role');
        if ($roleKeys === []) {
            $this->error('Give at least one --role.');

            return self::FAILURE;
        }

        $roles = Role::query()->whereIn('key', $roleKeys)->get();
        if ($roles->count() !== count(array_unique($roleKeys))) {
            $this->error('Unknown role. Run `php artisan db:seed` first. Known: '.Role::query()->pluck('key')->implode(', '));

            return self::FAILURE;
        }

        $workspaces = $roles->map(fn (Role $r) => $r->workspace)->unique();
        if ($workspaces->count() !== 1) {
            $this->error('Roles must all be internal or all partner.');

            return self::FAILURE;
        }
        /** @var Workspace $workspace */
        $workspace = $workspaces->first();

        if (User::query()->where('email', $email)->exists()) {
            $this->error('A user with this email already exists.');

            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?: Str::password(16));
        $user = User::query()->create([
            'email' => $email,
            'name' => (string) $this->argument('name'),
            'password' => $password,
            'status' => UserStatus::Active,
            'workspace' => $workspace,
            'partner_id' => $workspace === Workspace::Partner ? (string) Str::ulid() : null,
        ]);
        $user->syncRoleKeys($roleKeys);

        Audit::record('user.created_by_cli', $user, after: ['roles' => $roleKeys], entityLabel: $email);

        $this->info("Created {$workspace->value} user {$email}.");
        if (! $this->option('password')) {
            $this->line("Password: {$password}");
        }

        return self::SUCCESS;
    }
}
