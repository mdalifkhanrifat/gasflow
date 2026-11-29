<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;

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
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * A user an administrator has invited who has not signed in yet.
     */
    public function invited(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'invited',
            'email_verified_at' => null,
        ]);
    }

    /**
     * A user who may not sign in until an administrator lifts the suspension.
     */
    public function suspended(): static
    {
        return $this->afterCreating(
            fn (User $user) => $user->transitionTo('suspended', reason: 'Suspended by the test factory'),
        );
    }

    /**
     * A user whose account is closed for good.
     */
    public function closed(): static
    {
        return $this->afterCreating(
            fn (User $user) => $user->transitionTo('closed', reason: 'Closed by the test factory'),
        );
    }

    /**
     * A user with a preferred language (`bn` or `en`).
     */
    public function locale(string $locale): static
    {
        return $this->state(fn (array $attributes) => [
            'locale' => $locale,
        ]);
    }

    /**
     * A user with confirmed two-factor sign-in (a fixed test secret and two
     * recovery codes), as a role that requires it needs before working (D63).
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes) => [
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['first-code', 'second-code'])),
            'two_factor_confirmed_at' => now(),
        ]);
    }
}
