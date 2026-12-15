<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
final class UserFactory extends Factory
{
    protected $model = User::class;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => Str::lower(fake()->unique()->userName()).'@catapp.test',
            'password' => 'correct-horse-battery',
            'status' => UserStatus::Active,
            'workspace' => Workspace::Internal,
            'avatar_color' => '#4F46E5',
        ];
    }

    public function partner(): self
    {
        // A partner user always belongs to a service partner (FK since M1).
        return $this->state(fn () => ['workspace' => Workspace::Partner, 'partner_id' => ServicePartnerFactory::new()]);
    }

    public function status(UserStatus $status): self
    {
        return $this->state(fn () => ['status' => $status]);
    }

    /** @param list<string> $roleKeys */
    public function withRoles(array $roleKeys): self
    {
        return $this->afterCreating(fn (User $u) => $u->syncRoleKeys($roleKeys));
    }
}
