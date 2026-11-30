<?php

namespace Database\Factories;

use App\Models\CompanyProfile;
use App\Models\JobPosting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JobPosting>
 */
class JobPostingFactory extends Factory
{
    protected $model = JobPosting::class;

    public function definition(): array
    {
        return [
            'company_id' => CompanyProfile::factory(),
            'title' => fake()->jobTitle(),
            'description' => fake()->paragraphs(3, true),
            'requirements' => fake()->paragraph(),
            'responsibilities' => fake()->paragraph(),
            'location' => fake()->city(),
            'job_type' => fake()->randomElement(['full_time', 'part_time', 'internship', 'contract']),
            'salary_min' => 200,
            'salary_max' => 600,
            'deadline' => now()->addDays(30)->toDateString(),
            'status' => 'published',
        ];
    }

    public function published(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'published',
        ]);
    }

    public function draft(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'draft',
        ]);
    }

    public function closed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'closed',
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'deadline' => now()->subDay()->toDateString(),
        ]);
    }
}
