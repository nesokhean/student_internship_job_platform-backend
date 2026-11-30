<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\JobPosting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobPostingTest extends TestCase
{
    use RefreshDatabase;

    private function companyUser(): array
    {
        $user = User::factory()->company()->create();
        $company = CompanyProfile::factory()->create(['user_id' => $user->id]);

        return [$user, $company];
    }

    public function test_public_can_list_published_jobs(): void
    {
        JobPosting::factory()->count(3)->published()->create();
        JobPosting::factory()->draft()->create();
        JobPosting::factory()->closed()->create();

        $response = $this->getJson('/api/jobs');

        $response->assertOk()
            ->assertJson(['success' => true])
            ->assertJsonCount(3, 'data')
            ->assertJsonStructure([
                'success',
                'data' => [
                    '*' => ['id', 'title', 'description', 'job_type', 'status', 'company'],
                ],
                'pagination',
            ]);
    }

    public function test_public_can_filter_jobs_by_search_keyword(): void
    {
        JobPosting::factory()->published()->create(['title' => 'Senior Laravel Developer']);
        JobPosting::factory()->published()->create(['title' => 'Junior React Developer']);

        $response = $this->getJson('/api/jobs?search=Laravel');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Senior Laravel Developer');
    }

    public function test_public_can_filter_jobs_by_job_type_and_location(): void
    {
        JobPosting::factory()->published()->create([
            'job_type' => 'internship',
            'location' => 'Phnom Penh',
        ]);
        JobPosting::factory()->published()->create([
            'job_type' => 'full_time',
            'location' => 'Siem Reap',
        ]);

        $response = $this->getJson('/api/jobs?job_type=internship&location=Phnom');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.job_type', 'internship');
    }

    public function test_public_can_view_single_published_job(): void
    {
        $job = JobPosting::factory()->published()->create();

        $response = $this->getJson("/api/jobs/{$job->id}");

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'id' => $job->id,
                    'title' => $job->title,
                ],
            ]);
    }

    public function test_public_cannot_view_draft_or_closed_job(): void
    {
        $draft = JobPosting::factory()->draft()->create();

        $response = $this->getJson("/api/jobs/{$draft->id}");

        $response->assertNotFound();
    }

    public function test_company_can_create_job_posting(): void
    {
        [$user, $company] = $this->companyUser();
        Sanctum::actingAs($user);

        $payload = [
            'title' => 'Backend Intern',
            'description' => 'Work with PHP & Laravel APIs',
            'requirements' => 'Knowledge of PHP',
            'job_type' => 'internship',
            'location' => 'Phnom Penh',
            'salary_min' => 200,
            'salary_max' => 400,
            'deadline' => now()->addDays(14)->toDateString(),
        ];

        $response = $this->postJson('/api/company/jobs', $payload);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'message' => 'Job posting created successfully.',
                'data' => [
                    'title' => 'Backend Intern',
                    'company_id' => $company->id,
                    'status' => 'draft',
                ],
            ]);

        $this->assertDatabaseHas('job_postings', [
            'title' => 'Backend Intern',
            'company_id' => $company->id,
        ]);
    }

    public function test_company_can_list_own_jobs(): void
    {
        [$user, $company] = $this->companyUser();
        JobPosting::factory()->count(2)->create(['company_id' => $company->id]);

        [$otherUser, $otherCompany] = $this->companyUser();
        JobPosting::factory()->create(['company_id' => $otherCompany->id]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/company/jobs');

        $response->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_company_can_update_own_job(): void
    {
        [$user, $company] = $this->companyUser();
        $job = JobPosting::factory()->create(['company_id' => $company->id, 'title' => 'Old Title']);

        Sanctum::actingAs($user);

        $response = $this->putJson("/api/company/jobs/{$job->id}", [
            'title' => 'Updated Title',
            'description' => $job->description,
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'id' => $job->id,
                    'title' => 'Updated Title',
                ],
            ]);
    }

    public function test_company_cannot_update_other_company_job(): void
    {
        [$user] = $this->companyUser();
        [, $otherCompany] = $this->companyUser();
        $job = JobPosting::factory()->create(['company_id' => $otherCompany->id]);

        Sanctum::actingAs($user);

        $response = $this->putJson("/api/company/jobs/{$job->id}", [
            'title' => 'Hijacked Title',
            'description' => 'Attempted hijack',
        ]);

        $response->assertForbidden();
    }

    public function test_company_can_publish_and_close_job(): void
    {
        [$user, $company] = $this->companyUser();
        $job = JobPosting::factory()->draft()->create(['company_id' => $company->id]);

        Sanctum::actingAs($user);

        $publishResponse = $this->postJson("/api/company/jobs/{$job->id}/publish");
        $publishResponse->assertOk()
            ->assertJsonPath('data.status', 'published');

        $closeResponse = $this->postJson("/api/company/jobs/{$job->id}/close");
        $closeResponse->assertOk()
            ->assertJsonPath('data.status', 'closed');
    }

    public function test_company_can_delete_own_job(): void
    {
        [$user, $company] = $this->companyUser();
        $job = JobPosting::factory()->create(['company_id' => $company->id]);

        Sanctum::actingAs($user);

        $response = $this->deleteJson("/api/company/jobs/{$job->id}");

        $response->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseMissing('job_postings', ['id' => $job->id]);
    }
}
