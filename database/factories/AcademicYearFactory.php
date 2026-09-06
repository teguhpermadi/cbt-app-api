<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\AcademicYear>
 */
class AcademicYearFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Tahun unik agar tidak bentrok dengan unique constraint (year, semester)
            'year' => fake()->unique()->year(),
            'semester' => fake()->randomElement(['1', '2']),
            'user_id' => User::factory(),
            'is_active' => false,
        ];
    }
}
