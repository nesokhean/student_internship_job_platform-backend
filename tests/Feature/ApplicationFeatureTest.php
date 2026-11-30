<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\CompanyProfile;
use App\Models\JobPosting;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ApplicationFeatureTest extends TestCase
{
    use RefreshDatabase;

    private function actingStudent(?User $user = null, bool $withProfile = true): array
    {
        $user ??= User::factory()->student()->create();
        $profile = $withProfile ? StudentProfile::factory()->for($user)->create() : null;
        $token = $user->createToken('test-token')->plainTextToken;

        return [$user, $profile, $token];
    }

    private function actingCompany(?User $user = null, bool $withProfile = true): array
    {
        $user ??= User::factory()->company()->create();
        $profile = $withProfile ? CompanyProfile::factory()->for($user)->create() : null;
        $token = $user->createToken('test-token')->plainTextToken;

        return [$user, $profile, $token];
    }

    public function test_student_can_apply_to_published_job(): void
    {
        [, $studentProfile, $token] = $this->actingStudent();
        $job = JobPosting::factory()->published()->create();

        $response = $this->withToken($token)->postJson("/api/jobs/{$job->id}/apply", [
            'cover_letter' => 'I am interested.',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.has_cv', false)
            ->assertJsonMissingPath('data.cv_path');

        $this->assertDatabaseHas('applications', [
            'job_posting_id' => $job->id,
            'student_id' => $studentProfile->id,
            'status' => 'pending',
            'cover_letter' => 'I am interested.',
        ]);
    }

    public function test_student_cannot_apply_twice_to_same_job(): void
    {
        [, $studentProfile, $token] = $this->actingStudent();
        $job = JobPosting::factory()->published()->create();
        Application::factory()->for($job, 'jobPosting')->for($studentProfile, 'studentProfile')->create();

        $this->withToken($token)
            ->postJson("/api/jobs/{$job->id}/apply")
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_student_cannot_apply_to_unpublished_or_expired_job(): void
    {
        [, , $token] = $this->actingStudent();

        $draft = JobPosting::factory()->draft()->create();
        $this->withToken($token)->postJson("/api/jobs/{$draft->id}/apply")->assertStatus(403);

        $closed = JobPosting::factory()->closed()->create();
        $this->withToken($token)->postJson("/api/jobs/{$closed->id}/apply")->assertStatus(403);

        $expired = JobPosting::factory()->published()->expired()->create();
        $this->withToken($token)->postJson("/api/jobs/{$expired->id}/apply")->assertStatus(403);
    }

    public function test_student_daily_application_limit_is_enforced(): void
    {
        [, $studentProfile, $token] = $this->actingStudent();
        $jobs = JobPosting::factory()->published()->count(6)->create();

        foreach ($jobs->take(5) as $job) {
            Application::factory()->for($job, 'jobPosting')->for($studentProfile, 'studentProfile')->create([
                'applied_at' => now(),
            ]);
        }

        $this->withToken($token)
            ->getJson('/api/student/applications/daily-limit')
            ->assertStatus(200)
            ->assertJsonPath('data.used', 5)
            ->assertJsonPath('data.remaining', 0);

        $this->withToken($token)
            ->postJson("/api/jobs/{$jobs->last()->id}/apply")
            ->assertStatus(429)
            ->assertJsonPath('success', false);
    }

    public function test_student_can_list_view_cancel_own_pending_application_only(): void
    {
        [, $studentProfile, $token] = $this->actingStudent();
        $own = Application::factory()->pending()->for($studentProfile, 'studentProfile')->create();
        $other = Application::factory()->pending()->create();

        $list = $this->withToken($token)->getJson('/api/student/applications');
        $list->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data');

        $this->withToken($token)->getJson("/api/student/applications/{$own->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $own->id);

        $this->withToken($token)->getJson("/api/student/applications/{$other->id}")
            ->assertStatus(403);

        $this->withToken($token)->deleteJson("/api/student/applications/{$own->id}")
            ->assertStatus(200)
            ->assertJsonPath('success', true);
        $this->assertDatabaseMissing('applications', ['id' => $own->id]);
    }

    public function test_student_cannot_cancel_non_pending_application(): void
    {
        [, $studentProfile, $token] = $this->actingStudent();
        $application = Application::factory()->reviewing()->for($studentProfile, 'studentProfile')->create();

        $this->withToken($token)
            ->deleteJson("/api/student/applications/{$application->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('applications', ['id' => $application->id, 'status' => 'reviewing']);
    }

    public function test_company_can_list_view_and_update_application_status_with_valid_transitions(): void
    {
        [, $companyProfile, $token] = $this->actingCompany();
        $job = JobPosting::factory()->for($companyProfile, 'companyProfile')->published()->create();
        $application = Application::factory()->pending()->for($job, 'jobPosting')->create();

        $this->withToken($token)->getJson("/api/company/jobs/{$job->id}/applications")
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data');

        $this->withToken($token)->getJson("/api/company/applications/{$application->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $application->id);

        $this->withToken($token)
            ->patchJson("/api/company/applications/{$application->id}/status", ['status' => 'reviewing'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'reviewing');

        $this->withToken($token)
            ->patchJson("/api/company/applications/{$application->id}/status", ['status' => 'accepted'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'accepted');

        $this->withToken($token)
            ->patchJson("/api/company/applications/{$application->id}/status", ['status' => 'rejected'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_company_cannot_access_other_company_applications(): void
    {
        [, , $token] = $this->actingCompany();
        $otherJob = JobPosting::factory()->published()->create();
        $application = Application::factory()->for($otherJob, 'jobPosting')->create();

        $this->withToken($token)->getJson("/api/company/jobs/{$otherJob->id}/applications")->assertStatus(403);
        $this->withToken($token)->getJson("/api/company/applications/{$application->id}")->assertStatus(403);
        $this->withToken($token)
            ->patchJson("/api/company/applications/{$application->id}/status", ['status' => 'reviewing'])
            ->assertStatus(403);
    }

    public function test_apply_requires_verified_active_student_profile(): void
    {
        $unverified = User::factory()->student()->unverified()->create();
        $token = $unverified->createToken('test-token')->plainTextToken;
        $job = JobPosting::factory()->published()->create();

        $this->withToken($token)->postJson("/api/jobs/{$job->id}/apply")->assertStatus(403);

        [, , $verifiedToken] = $this->actingStudent(null, false);
        Auth::forgetGuards();

        $this->withToken($verifiedToken)
            ->postJson("/api/jobs/{$job->id}/apply")
            ->assertStatus(404)
            ->assertJsonPath('success', false);
    }

    public function test_authorized_cv_downloads_for_student_and_company(): void
    {
        Storage::fake('private');
        $cv = UploadedFile::fake()->create('resume.pdf', 100, 'application/pdf');
        $path = $cv->storeAs('cvs', 'resume.pdf', 'private');

        [, $companyProfile, $companyToken] = $this->actingCompany();
        $job = JobPosting::factory()->for($companyProfile, 'companyProfile')->published()->create();
        [, $studentProfile, $studentToken] = $this->actingStudent();
        $application = Application::factory()
            ->for($job, 'jobPosting')
            ->for($studentProfile, 'studentProfile')
            ->create(['cv_path' => $path]);

        $this->withToken($studentToken)->get("/api/student/applications/{$application->id}/cv")->assertOk();

        Auth::forgetGuards();
        $this->withToken($companyToken)->get("/api/company/applications/{$application->id}/cv")->assertOk();

        [, , $otherCompanyToken] = $this->actingCompany();
        Auth::forgetGuards();
        $this->withToken($otherCompanyToken)->get("/api/company/applications/{$application->id}/cv")->assertStatus(403);
    }
}
