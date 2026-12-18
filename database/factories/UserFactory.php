<?php

namespace Database\Factories;

use App\Constants;
use App\Enums\KnowiiCommunityVisibility;
use App\Models\Community;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Visus\Cuid2\Cuid2;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * The number of usernames that the factories made in this process
     */
    private static int $usernames = 0;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    final public function definition(): array
    {
        return [
            'cuid' => (new Cuid2)->toString(),
            'name' => fake()->name(),
            // From the final name, so a name given by the test counts too
            'username' => static fn (array $attributes): string => self::uniqueUsername(is_string($attributes['name'] ?? null) ? $attributes['name'] : ''),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            // As a row of the database has it: the account of the pages reads it (UserResource)
            'two_factor_confirmed_at' => null,
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * A username that no other factory username of the process has (#1725): the letters and digits of the name, then a
     * hyphen and a number that only grows. A batch of models is made before any of them is saved, so a check in the
     * database (what the sign-up does) cannot see the other models of the batch. The sign-up runs in tests too: its
     * generator puts its number right after the name, so it makes one of these usernames only for a name that ends
     * with a hyphen. Valid for
     * Constants::ALLOWED_USER_USERNAME_CHARACTERS_REGEX and its lengths.
     */
    final public static function uniqueUsername(string $name): string
    {
        $suffix = '-'.(++self::$usernames);
        $base = (string) preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($name)));
        $base = substr($base === '' ? 'member' : $base, 0, Constants::MAX_LENGTH_USER_USERNAME - strlen($suffix));

        return $base.$suffix;
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    final public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the user should have a user profile.
     */
    final public function withUserProfile(?callable $callback = null): static
    {
        return $this->has(
            UserProfile::factory()
                ->state(fn (array $attributes, User $user) => [
                    'name' => $user->name,
                    'username' => $user->username,
                    'email' => $user->email,
                ])
                ->when(is_callable($callback), $callback),
            'profile'
        );
    }

    /**
     * Indicate that the user should have a personal community.
     */
    final public function withPersonalCommunity(?callable $callback = null): static
    {
        return $this->has(
            Community::factory()
                ->state(fn (array $attributes, User $user) => [
                    'name' => $user->name.'\'s Space',
                    // The slug is generated automatically
                    'description' => $user->name.'\'s Personal Space',
                    'owner_id' => $user->id,
                    'visibility' => KnowiiCommunityVisibility::Personal,
                ])
                ->when(is_callable($callback), $callback),
            'ownedCommunities'
        );
    }
}
