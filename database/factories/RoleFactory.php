<?php

namespace Database\Factories;

use App\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Role>
 */
class RoleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre' => fake()->unique()->slug(1),
            'etiqueta' => fake()->word(),
            'descripcion' => fake()->sentence(),
            'activo' => true,
        ];
    }

    public function superadmin(): static
    {
        return $this->state(fn () => [
            'nombre' => 'superadmin',
            'etiqueta' => 'Superadministrador',
        ]);
    }

    public function adminSucursal(): static
    {
        return $this->state(fn () => [
            'nombre' => 'admin_sucursal',
            'etiqueta' => 'Administrador de Sucursal',
        ]);
    }

    public function cajero(): static
    {
        return $this->state(fn () => [
            'nombre' => 'cajero',
            'etiqueta' => 'Cajero / Vendedor',
        ]);
    }

    public function farmaceutico(): static
    {
        return $this->state(fn () => [
            'nombre' => 'farmaceutico',
            'etiqueta' => 'Farmacéutico',
        ]);
    }
}
