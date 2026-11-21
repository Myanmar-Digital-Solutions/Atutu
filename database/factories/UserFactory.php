<?php

namespace Database\Factories;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'phone' => '+959'.fake()->unique()->numerify('9########'),
            'username' => fake()->boolean(80) ? fake()->unique()->userName() : null,
            'avatar_url' => null,
            'last_seen_at' => now(),
        ];
    }

    public function admin(): static
    {
        return $this->withPrivilegedAttributes(['is_admin' => true]);
    }

    public function banned(): static
    {
        return $this->withPrivilegedAttributes(['banned_at' => now()]);
    }

    public function verified(): static
    {
        return $this->withPrivilegedAttributes(['verified_at' => now()]);
    }

    /**
     * Privileged flags are not mass assignable, so force-fill them after the
     * model has been made and persist them when the factory creates the row.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function withPrivilegedAttributes(array $attributes): static
    {
        return $this->afterMaking(fn (User $user) => $user->forceFill($attributes));
    }
}
