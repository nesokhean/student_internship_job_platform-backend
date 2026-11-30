<?php

namespace Tests\Feature;

use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StudentProfileTest extends TestCase
{
    use RefreshDatabase;

    private function studentUser(): User
    {
        return User::factory()->student()->create();
    }

    public function test_unauthenticated_user_cannot_access_student_profile(): void
    {
        $this->getJson('/api/student/profile')->assertUnauthorized();
    }

    public function test_company_user_cannot_access_student_profile(): void
    {
        $companyUser = User::factory()->company()->create();
        Sanctum::actingAs($companyUser);

        $this->getJson('/api/student/profile')->assertForbidden();
    }

    public function test_student_returns_404_when_profile_does_not_exist(): void
    {
        $student = $this->studentUser();
        Sanctum::actingAs($student);

        $this->getJson('/api/student/profile')
            ->assertNotFound()
            ->assertJson(['success' => false, 'message' => 'Profile not found.']);
    }

    public function test_student_can_create_and_view_profile(): void
    {
        $student = $this->studentUser();
        Sanctum::actingAs($student);

        $payload = [
            'phone' => '012345678',
            'university' => 'Royal University of Phnom Penh',
            'major' => 'Computer Science',
            'year' => 3,
            'skills' => 'PHP, Laravel',
            'bio' => 'Aspiring software engineer',
        ];

        $postResponse = $this->postJson('/api/student/profile', $payload);
        $postResponse->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Profile saved successfully.',
                'data' => [
                    'university' => 'Royal University of Phnom Penh',
                    'major' => 'Computer Science',
                    'year' => 3,
                ],
            ]);

        $this->assertDatabaseHas('student_profiles', [
            'user_id' => $student->id,
            'university' => 'Royal University of Phnom Penh',
        ]);

        $getResponse = $this->getJson('/api/student/profile');
        $getResponse->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'university' => 'Royal University of Phnom Penh',
                ],
            ]);
    }

    public function test_student_can_upload_and_download_cv(): void
    {
        Storage::fake('private');

        $student = $this->studentUser();
        StudentProfile::factory()->create(['user_id' => $student->id]);
        Sanctum::actingAs($student);

        $file = UploadedFile::fake()->create('resume.pdf', 200, 'application/pdf');

        $uploadResponse = $this->postJson('/api/student/profile/cv', [
            'cv' => $file,
        ]);

        $uploadResponse->assertOk()
            ->assertJson(['success' => true, 'message' => 'CV uploaded successfully.'])
            ->assertJsonStructure(['data' => ['cv_path']]);

        $cvPath = $uploadResponse->json('data.cv_path');
        Storage::disk('private')->assertExists($cvPath);

        $downloadResponse = $this->get('/api/student/profile/cv');
        $downloadResponse->assertOk();
    }

    public function test_student_can_delete_cv(): void
    {
        Storage::fake('private');

        $student = $this->studentUser();
        $profile = StudentProfile::factory()->create([
            'user_id' => $student->id,
            'cv_path' => 'cvs/test-cv.pdf',
        ]);
        Storage::disk('private')->put('cvs/test-cv.pdf', 'dummy content');

        Sanctum::actingAs($student);

        $response = $this->deleteJson('/api/student/profile/cv');
        $response->assertOk()
            ->assertJson(['success' => true, 'message' => 'CV deleted successfully.']);

        $this->assertNull($profile->fresh()->cv_path);
        Storage::disk('private')->assertMissing('cvs/test-cv.pdf');
    }

    public function test_student_can_delete_profile(): void
    {
        $student = $this->studentUser();
        $profile = StudentProfile::factory()->create(['user_id' => $student->id]);
        Sanctum::actingAs($student);

        $response = $this->deleteJson('/api/student/profile');
        $response->assertOk()
            ->assertJson(['success' => true, 'message' => 'Profile deleted successfully.']);

        $this->assertDatabaseMissing('student_profiles', ['id' => $profile->id]);
    }
}
