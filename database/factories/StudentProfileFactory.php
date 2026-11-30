<?php

namespace Database\Factories;

use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StudentProfile>
 */
class StudentProfileFactory extends Factory
{
    protected $model = StudentProfile::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory()->student(),
            'phone' => fake()->phoneNumber(),
            'date_of_birth' => fake()->date('Y-m-d', '-20 years'),
            'gender' => fake()->randomElement(['male', 'female', 'other']),
            'university' => fake()->randomElement([
                'Royal University of Phnom Penh',
                'Institute of Technology of Cambodia',
                'National University of Management',
            ]),
            'major' => fake()->randomElement(['Computer Science', 'Information Technology', 'Software Engineering']),
            'year' => fake()->numberBetween(1, 4),
            'bio' => fake()->paragraph(),
            'skills' => 'PHP, Laravel, JavaScript, MySQL',
            'address' => fake()->address(),
            'profile_image' => null,
            'cv_path' => null,
        ];
    }
}
