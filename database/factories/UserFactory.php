<?php

namespace Database\Factories;

use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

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
            'nombre' => fake()->name(),
            'username' => fake()->unique()->userName(),
            'email' => fake()->unique()->safeEmail(),
            'password' => static::$password ??= Hash::make('password'),
            'role_id' => Role::factory(),
            'sucursal_id' => Sucursal::factory(),
            'activo' => true,
            'remember_token' => Str::random(10),
        ];
    }

    public function superadmin(): static
    {
        return $this->state(fn () => [
            'role_id' => Role::factory()->superadmin(),
            'sucursal_id' => null,
        ]);
    }

    public function adminSucursal(?int $sucursalId = null): static
    {
        return $this->state(fn () => [
            'role_id' => Role::factory()->adminSucursal(),
            'sucursal_id' => $sucursalId ?? Sucursal::factory(),
        ]);
    }

    public function cajero(?int $sucursalId = null): static
    {
        return $this->state(fn () => [
            'role_id' => Role::factory()->cajero(),
            'sucursal_id' => $sucursalId ?? Sucursal::factory(),
        ]);
    }
}
