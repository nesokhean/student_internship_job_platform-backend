<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\CompanyProfile;
use App\Models\JobPosting;
use App\Models\StudentProfile;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApplicationTest extends TestCase
{
    use RefreshDatabase;

    private function studentWithProfile(): array
    {
        $user = User::factory()->student()->create();
        $student = StudentProfile::factory()->create([
            'user_id' => $user->id,
            'cv_path' => 'cvs/default-cv.pdf',
        ]);

        return [$user, $student];
    }

    private function companyWithJob(array $jobAttributes = []): array
    {
        $user = User::factory()->company()->create();
        $company = CompanyProfile::factory()->create(['user_id' => $user->id]);
        $job = JobPosting::factory()->published()->create(array_merge([
            'company_id' => $company->id,
            'deadline' => now()->addDays(7)->toDateString(),
        ], $jobAttributes));

        return [$user, $company, $job];
    }

    public function test_student_can_apply_to_published_job(): void
    {
        Storage::fake('private');

        [$studentUser, $student] = $this->studentWithProfile();
        [, , $job] = $this->companyWithJob();

        Sanctum::actingAs($studentUser);

        $file = UploadedFile::fake()->create('custom-resume.pdf', 150, 'application/pdf');

        $response = $this->postJson("/api/jobs/{$job->id}/apply", [
            'cover_letter' => 'I am very excited about this role.',
            'cv' => $file,
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'message' => 'Application submitted successfully.',
                'data' => [
                    'job_posting_id' => $job->id,
                    'student_id' => $student->id,
                    'status' => 'pending',
                ],
            ]);

        $this->assertDatabaseHas('applications', [
            'job_posting_id' => $job->id,
            'student_id' => $student->id,
            'status' => 'pending',
        ]);
    }

    public function test_student_cannot_apply_to_draft_or_closed_job(): void
    {
        [$studentUser] = $this->studentWithProfile();
        [, , $draftJob] = $this->companyWithJob(['status' => 'draft']);

        Sanctum::actingAs($studentUser);

        $response = $this->postJson("/api/jobs/{$draftJob->id}/apply", [
            'cover_letter' => 'Interested',
        ]);

        $response->assertStatus(403)
            ->assertJson([
                'success' => false,
                'message' => 'Job is not available for applications.',
            ]);
    }

    public function test_student_cannot_apply_if_deadline_has_passed(): void
    {
        [$studentUser] = $this->studentWithProfile();
        [, , $expiredJob] = $this->companyWithJob([
            'deadline' => Carbon::now()->subDay()->toDateString(),
        ]);

        Sanctum::actingAs($studentUser);

        $response = $this->postJson("/api/jobs/{$expiredJob->id}/apply", [
            'cover_letter' => 'Interested',
        ]);

        $response->assertStatus(403)
            ->assertJson([
                'success' => false,
                'message' => 'Application deadline has passed.',
            ]);
    }

    public function test_student_cannot_apply_twice_to_the_same_job(): void
    {
        [$studentUser, $student] = $this->studentWithProfile();
        [, , $job] = $this->companyWithJob();

        Application::factory()->create([
            'student_id' => $student->id,
            'job_posting_id' => $job->id,
        ]);

        Sanctum::actingAs($studentUser);

        $response = $this->postJson("/api/jobs/{$job->id}/apply", [
            'cover_letter' => 'Second attempt',
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'You have already applied for this job.',
            ]);
    }

    public function test_student_cannot_exceed_five_applications_per_day(): void
    {
        [$studentUser, $student] = $this->studentWithProfile();
        Sanctum::actingAs($studentUser);

        for ($i = 0; $i < 5; $i++) {
            [, , $existingJob] = $this->companyWithJob();
            Application::factory()->create([
                'student_id' => $student->id,
                'job_posting_id' => $existingJob->id,
                'created_at' => Carbon::today()->addMinutes($i),
            ]);
        }

        [, , $sixthJob] = $this->companyWithJob();

        $response = $this->postJson("/api/jobs/{$sixthJob->id}/apply", [
            'cover_letter' => 'Sixth application',
        ]);

        $response->assertStatus(429)
            ->assertJson([
                'success' => false,
                'message' => 'Daily application limit (5) reached.',
            ]);
    }

    public function test_student_can_check_daily_application_limit(): void
    {
        [$studentUser, $student] = $this->studentWithProfile();
        Sanctum::actingAs($studentUser);

        Application::factory()->count(2)->create([
            'student_id' => $student->id,
            'created_at' => Carbon::today(),
        ]);

        $response = $this->getJson('/api/student/applications/daily-limit');

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'limit' => 5,
                    'used' => 2,
                    'remaining' => 3,
                ],
            ]);
    }

    public function test_student_can_view_own_applications(): void
    {
        [$studentUser, $student] = $this->studentWithProfile();
        Application::factory()->count(2)->create(['student_id' => $student->id]);

        Sanctum::actingAs($studentUser);

        $response = $this->getJson('/api/student/applications');

        $response->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_student_can_cancel_pending_application(): void
    {
        [$studentUser, $student] = $this->studentWithProfile();
        $application = Application::factory()->pending()->create(['student_id' => $student->id]);

        Sanctum::actingAs($studentUser);

        $response = $this->deleteJson("/api/student/applications/{$application->id}");

        $response->assertOk()
            ->assertJson(['success' => true, 'message' => 'Application cancelled successfully.']);

        $this->assertDatabaseMissing('applications', ['id' => $application->id]);
    }

    public function test_student_cannot_cancel_non_pending_application(): void
    {
        [$studentUser, $student] = $this->studentWithProfile();
        $application = Application::factory()->reviewing()->create(['student_id' => $student->id]);

        Sanctum::actingAs($studentUser);

        $response = $this->deleteJson("/api/student/applications/{$application->id}");

        $response->assertStatus(403)
            ->assertJson([
                'success' => false,
                'message' => 'Only pending applications can be cancelled.',
            ]);
    }

    public function test_company_can_view_applications_for_their_job(): void
    {
        [$companyUser, , $job] = $this->companyWithJob();
        Application::factory()->count(3)->create(['job_posting_id' => $job->id]);

        Sanctum::actingAs($companyUser);

        $response = $this->getJson("/api/company/jobs/{$job->id}/applications");

        $response->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function test_company_cannot_view_applications_for_other_company_job(): void
    {
        [$companyUser] = $this->companyWithJob();
        [, , $otherJob] = $this->companyWithJob();

        Sanctum::actingAs($companyUser);

        $response = $this->getJson("/api/company/jobs/{$otherJob->id}/applications");

        $response->assertForbidden();
    }

    public function test_company_can_update_application_status(): void
    {
        [$companyUser, , $job] = $this->companyWithJob();
        $application = Application::factory()->pending()->create(['job_posting_id' => $job->id]);

        Sanctum::actingAs($companyUser);

        $response = $this->patchJson("/api/company/applications/{$application->id}/status", [
            'status' => 'reviewing',
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Application status updated successfully.',
                'data' => [
                    'id' => $application->id,
                    'status' => 'reviewing',
                ],
            ]);

        $this->assertDatabaseHas('applications', [
            'id' => $application->id,
            'status' => 'reviewing',
        ]);
    }

    public function test_company_cannot_transition_to_invalid_status(): void
    {
        [$companyUser, , $job] = $this->companyWithJob();
        $application = Application::factory()->accepted()->create(['job_posting_id' => $job->id]);

        Sanctum::actingAs($companyUser);

        $response = $this->patchJson("/api/company/applications/{$application->id}/status", [
            'status' => 'pending',
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Invalid status transition.',
            ]);
    }
}
