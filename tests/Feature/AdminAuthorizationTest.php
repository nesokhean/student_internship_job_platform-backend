<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\CompanyProfile;
use App\Models\JobPosting;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'admin',
            'status' => 'active',
        ], $attributes));
    }

    private function bearer(User $user): string
    {
        return $user->createToken('test-token')->plainTextToken;
    }

    public function test_unauthenticated_requests_to_admin_endpoints_return_401(): void
    {
        $target = User::factory()->create(['role' => 'student']);

        $endpoints = [
            ['GET', '/api/admin/dashboard'],
            ['GET', '/api/admin/users'],
            ['GET', '/api/admin/users/'.$target->id],
            ['PATCH', '/api/admin/users/'.$target->id.'/status'],
            ['DELETE', '/api/admin/users/'.$target->id],
            ['GET', '/api/admin/students'],
            ['GET', '/api/admin/companies'],
            ['GET', '/api/admin/jobs'],
            ['GET', '/api/admin/applications'],
        ];

        foreach ($endpoints as [$method, $uri]) {
            $this->json($method, $uri)->assertStatus(401);
        }
    }

    public function test_student_and_company_accounts_receive_403_for_admin_endpoints(): void
    {
        foreach (['student', 'company'] as $role) {
            $user = User::factory()->create(['role' => $role, 'status' => 'active']);

            $this->withToken($this->bearer($user))
                ->getJson('/api/admin/dashboard')
                ->assertStatus(403)
                ->assertJson(['success' => false]);
        }
    }

    public function test_blocked_admin_token_is_rejected_and_revoked(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'blocked']);
        $token = $this->bearer($admin);

        $this->withToken($token)
            ->getJson('/api/admin/dashboard')
            ->assertStatus(403);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_suspended_admin_token_is_rejected_and_revoked(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'suspended']);
        $token = $this->bearer($admin);

        $this->withToken($token)
            ->getJson('/api/admin/dashboard')
            ->assertStatus(403);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_unverified_admin_is_rejected(): void
    {
        $admin = User::factory()->unverified()->create(['role' => 'admin', 'status' => 'active']);

        $this->withToken($this->bearer($admin))
            ->getJson('/api/admin/dashboard')
            ->assertStatus(403);
    }

    public function test_authorized_admin_can_access_list_and_detail_endpoints(): void
    {
        $admin = $this->admin();
        $target = User::factory()->create(['role' => 'student']);

        $token = $this->bearer($admin);

        $this->withToken($token)->getJson('/api/admin/dashboard')
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->withToken($token)->getJson('/api/admin/users')
            ->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonStructure(['success', 'data']);

        $this->withToken($token)->getJson('/api/admin/users/'.$target->id)
            ->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonPath('data.id', $target->id);

        $this->withToken($token)->getJson('/api/admin/students')
            ->assertStatus(200)->assertJson(['success' => true]);

        $this->withToken($token)->getJson('/api/admin/companies')
            ->assertStatus(200)->assertJson(['success' => true]);

        $this->withToken($token)->getJson('/api/admin/jobs')
            ->assertStatus(200)->assertJson(['success' => true]);

        $this->withToken($token)->getJson('/api/admin/applications')
            ->assertStatus(200)->assertJson(['success' => true]);
    }

    public function test_admin_status_update_rejects_invalid_input(): void
    {
        $admin = $this->admin();
        $target = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $token = $this->bearer($admin);

        $this->withToken($token)
            ->patchJson('/api/admin/users/'.$target->id.'/status', ['status' => 'banned'])
            ->assertStatus(422);

        $this->withToken($token)
            ->patchJson('/api/admin/users/'.$target->id.'/status', [])
            ->assertStatus(422);

        $this->withToken($token)
            ->patchJson('/api/admin/users/'.$target->id.'/status', ['status' => 'suspended'])
            ->assertStatus(422);

        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'status' => 'active',
        ]);
    }

    public function test_admin_status_update_to_blocked_revokes_target_tokens(): void
    {
        $admin = $this->admin();
        $target = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $this->bearer($target);

        $this->assertSame(1, $target->tokens()->count());

        $this->withToken($this->bearer($admin))
            ->patchJson('/api/admin/users/'.$target->id.'/status', ['status' => 'blocked'])
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'status' => 'blocked',
        ]);

        $this->assertSame(0, $target->tokens()->count());
    }

    public function test_admin_cannot_change_own_status_or_delete_own_account(): void
    {
        $admin = $this->admin();
        $token = $this->bearer($admin);

        $this->withToken($token)
            ->patchJson('/api/admin/users/'.$admin->id.'/status', ['status' => 'blocked'])
            ->assertStatus(403);

        $this->withToken($token)
            ->deleteJson('/api/admin/users/'.$admin->id)
            ->assertStatus(403);

        $this->assertDatabaseHas('users', [
            'id' => $admin->id,
            'status' => 'active',
        ]);
    }

    public function test_admin_user_deletion_cascades_related_records(): void
    {
        $admin = $this->admin();

        $company = User::factory()->create(['role' => 'company', 'status' => 'active']);
        $companyProfile = CompanyProfile::create([
            'user_id' => $company->id,
            'company_name' => 'Acme Inc',
        ]);
        $job = JobPosting::create([
            'company_id' => $companyProfile->id,
            'title' => 'Developer',
            'description' => 'Build things',
            'status' => 'published',
        ]);

        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $studentProfile = StudentProfile::create(['user_id' => $student->id]);
        $application = Application::create([
            'job_posting_id' => $job->id,
            'student_id' => $studentProfile->id,
            'status' => 'pending',
        ]);

        $this->withToken($this->bearer($admin))
            ->deleteJson('/api/admin/users/'.$company->id)
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseMissing('users', ['id' => $company->id]);
        $this->assertDatabaseMissing('company_profiles', ['id' => $companyProfile->id]);
        $this->assertDatabaseMissing('job_postings', ['id' => $job->id]);
        $this->assertDatabaseMissing('applications', ['id' => $application->id]);

        $this->assertDatabaseHas('users', ['id' => $student->id]);
    }

    public function test_dashboard_counts_match_existing_fixtures(): void
    {
        $admin = $this->admin();

        $studentOne = User::factory()->create(['role' => 'student']);
        $studentTwo = User::factory()->create(['role' => 'student']);
        $company = User::factory()->create(['role' => 'company']);

        $companyProfile = CompanyProfile::create([
            'user_id' => $company->id,
            'company_name' => 'Acme Inc',
        ]);

        $publishedOne = JobPosting::create([
            'company_id' => $companyProfile->id,
            'title' => 'Job One',
            'description' => 'Desc',
            'status' => 'published',
        ]);
        $publishedTwo = JobPosting::create([
            'company_id' => $companyProfile->id,
            'title' => 'Job Two',
            'description' => 'Desc',
            'status' => 'published',
        ]);
        $closed = JobPosting::create([
            'company_id' => $companyProfile->id,
            'title' => 'Job Three',
            'description' => 'Desc',
            'status' => 'closed',
        ]);

        $studentProfileOne = StudentProfile::create(['user_id' => $studentOne->id]);
        $studentProfileTwo = StudentProfile::create(['user_id' => $studentTwo->id]);

        Application::create([
            'job_posting_id' => $publishedOne->id,
            'student_id' => $studentProfileOne->id,
            'status' => 'pending',
        ]);
        Application::create([
            'job_posting_id' => $publishedOne->id,
            'student_id' => $studentProfileTwo->id,
            'status' => 'reviewing',
        ]);
        Application::create([
            'job_posting_id' => $publishedTwo->id,
            'student_id' => $studentProfileOne->id,
            'status' => 'accepted',
        ]);
        Application::create([
            'job_posting_id' => $closed->id,
            'student_id' => $studentProfileTwo->id,
            'status' => 'rejected',
        ]);

        $this->withToken($this->bearer($admin))
            ->getJson('/api/admin/dashboard')
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'total_users' => 4,
                    'total_students' => 2,
                    'total_companies' => 1,
                    'total_jobs' => 3,
                    'published_jobs' => 2,
                    'closed_jobs' => 1,
                    'total_applications' => 4,
                    'pending_applications' => 1,
                    'reviewing_applications' => 1,
                    'accepted_applications' => 1,
                    'rejected_applications' => 1,
                ],
            ]);
    }

    public function test_admin_cannot_change_another_users_role(): void
    {
        $admin = $this->admin();
        $target = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $token = $this->bearer($admin);

        $this->withToken($token)
            ->patchJson('/api/admin/users/'.$target->id.'/status', [
                'status' => 'blocked',
                'role' => 'admin',
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'role' => 'student',
        ]);
        $this->assertDatabaseMissing('users', [
            'id' => $target->id,
            'role' => 'admin',
        ]);

        $this->withToken($token)
            ->patchJson('/api/admin/users/'.$target->id, ['role' => 'admin'])
            ->assertStatus(405);
    }

    public function test_delete_user_revokes_target_tokens_and_preserves_admin_token(): void
    {
        $admin = $this->admin();
        $adminToken = $this->bearer($admin);

        $target = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $this->bearer($target);

        $this->assertSame(1, $target->tokens()->count());

        $this->withToken($adminToken)
            ->deleteJson('/api/admin/users/'.$target->id)
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseMissing('users', ['id' => $target->id]);
        $this->assertSame(0, $target->tokens()->count());
        $this->assertSame(1, $admin->tokens()->count());

        $this->withToken($adminToken)
            ->getJson('/api/admin/dashboard')
            ->assertStatus(200);
    }

    public function test_delete_user_revokes_tokens_and_still_cascades_related_records(): void
    {
        $admin = $this->admin();

        $company = User::factory()->create(['role' => 'company', 'status' => 'active']);
        $this->bearer($company);

        $companyProfile = CompanyProfile::create([
            'user_id' => $company->id,
            'company_name' => 'Acme Inc',
        ]);
        $job = JobPosting::create([
            'company_id' => $companyProfile->id,
            'title' => 'Developer',
            'description' => 'Build things',
            'status' => 'published',
        ]);

        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $studentProfile = StudentProfile::create(['user_id' => $student->id]);
        $application = Application::create([
            'job_posting_id' => $job->id,
            'student_id' => $studentProfile->id,
            'status' => 'pending',
        ]);

        $this->assertSame(1, $company->tokens()->count());

        $this->withToken($this->bearer($admin))
            ->deleteJson('/api/admin/users/'.$company->id)
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseMissing('users', ['id' => $company->id]);
        $this->assertSame(0, $company->tokens()->count());
        $this->assertDatabaseMissing('company_profiles', ['id' => $companyProfile->id]);
        $this->assertDatabaseMissing('job_postings', ['id' => $job->id]);
        $this->assertDatabaseMissing('applications', ['id' => $application->id]);
        $this->assertDatabaseHas('users', ['id' => $student->id]);
    }

    public function test_admin_cannot_block_another_administrator(): void
    {
        $admin = $this->admin();
        $otherAdmin = $this->admin();

        $this->withToken($this->bearer($admin))
            ->patchJson('/api/admin/users/'.$otherAdmin->id.'/status', ['status' => 'blocked'])
            ->assertStatus(403)
            ->assertJson(['success' => false]);

        $this->assertDatabaseHas('users', [
            'id' => $otherAdmin->id,
            'status' => 'active',
        ]);
    }

    public function test_admin_cannot_delete_another_administrator(): void
    {
        $admin = $this->admin();
        $otherAdmin = $this->admin();

        $this->withToken($this->bearer($admin))
            ->deleteJson('/api/admin/users/'.$otherAdmin->id)
            ->assertStatus(403)
            ->assertJson(['success' => false]);

        $this->assertDatabaseHas('users', ['id' => $otherAdmin->id]);
    }

    public function test_student_and_company_management_still_works_with_multiple_admins(): void
    {
        $admin = $this->admin();
        $this->admin();

        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $company = User::factory()->create(['role' => 'company', 'status' => 'active']);
        $token = $this->bearer($admin);

        $this->withToken($token)
            ->patchJson('/api/admin/users/'.$student->id.'/status', ['status' => 'blocked'])
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->withToken($token)
            ->patchJson('/api/admin/users/'.$company->id.'/status', ['status' => 'blocked'])
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('users', ['id' => $student->id, 'status' => 'blocked']);
        $this->assertDatabaseHas('users', ['id' => $company->id, 'status' => 'blocked']);
    }

    public function test_last_active_administrator_cannot_be_blocked_or_deleted(): void
    {
        $admin = $this->admin();
        $token = $this->bearer($admin);

        $this->withToken($token)
            ->patchJson('/api/admin/users/'.$admin->id.'/status', ['status' => 'blocked'])
            ->assertStatus(403);

        $this->withToken($token)
            ->deleteJson('/api/admin/users/'.$admin->id)
            ->assertStatus(403);

        $this->assertSame(1, User::where('role', 'admin')->where('status', 'active')->count());
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'status' => 'active']);
    }

    public function test_blocking_or_deleting_another_administrator_is_forbidden_regardless_of_admin_count(): void
    {
        $admin = $this->admin();
        $second = $this->admin();
        $third = $this->admin();
        $token = $this->bearer($admin);

        $this->withToken($token)
            ->patchJson('/api/admin/users/'.$second->id.'/status', ['status' => 'blocked'])
            ->assertStatus(403);

        $this->withToken($token)
            ->deleteJson('/api/admin/users/'.$third->id)
            ->assertStatus(403);

        $this->assertSame(3, User::where('role', 'admin')->where('status', 'active')->count());
        $this->assertDatabaseHas('users', ['id' => $second->id, 'status' => 'active']);
        $this->assertDatabaseHas('users', ['id' => $third->id, 'status' => 'active']);
    }
}
