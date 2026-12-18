<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Database\Eloquent\Factories\Factory;
use Visus\Cuid2\Cuid2;

/**
 * @extends Factory<UserProfile>
 */
class UserProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    final public function definition(): array
    {
        return [
            'cuid' => (new Cuid2)->toString(),
            // A profile always belongs to an account (#1261, ADR 0024)
            'user_id' => User::factory(),
            'name' => fake()->name(),
            // Unique in a batch too (#1725), from the final name
            'username' => static fn (array $attributes): string => UserFactory::uniqueUsername(is_string($attributes['name'] ?? null) ? $attributes['name'] : ''),
            'email' => fake()->unique()->safeEmail(),
            // TODO missing all the other fields
        ];
    }
}
