<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CompanyProfileTest extends TestCase
{
    use RefreshDatabase;

    private function companyUser(): User
    {
        return User::factory()->company()->create();
    }

    public function test_unauthenticated_user_cannot_access_company_profile(): void
    {
        $this->getJson('/api/company/profile')->assertUnauthorized();
    }

    public function test_student_user_cannot_access_company_profile(): void
    {
        $studentUser = User::factory()->student()->create();
        Sanctum::actingAs($studentUser);

        $this->getJson('/api/company/profile')->assertForbidden();
    }

    public function test_returns_404_when_company_profile_does_not_exist(): void
    {
        $company = $this->companyUser();
        Sanctum::actingAs($company);

        $this->getJson('/api/company/profile')
            ->assertNotFound()
            ->assertJson(['success' => false, 'message' => 'Profile not found.']);
    }

    public function test_company_can_create_and_view_profile(): void
    {
        $company = $this->companyUser();
        Sanctum::actingAs($company);

        $payload = [
            'company_name' => 'Acme Technologies',
            'company_email' => 'contact@acme.com',
            'phone' => '012345678',
            'website' => 'https://acme.com',
            'description' => 'A technology company.',
            'industry' => 'Technology',
            'location' => 'Phnom Penh',
        ];

        $postResponse = $this->postJson('/api/company/profile', $payload);
        $postResponse->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Profile saved successfully.',
                'data' => [
                    'company_name' => 'Acme Technologies',
                    'industry' => 'Technology',
                ],
            ]);

        $this->assertDatabaseHas('company_profiles', [
            'user_id' => $company->id,
            'company_name' => 'Acme Technologies',
        ]);

        $getResponse = $this->getJson('/api/company/profile');
        $getResponse->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'company_name' => 'Acme Technologies',
                ],
            ]);
    }

    public function test_company_can_upload_logo(): void
    {
        Storage::fake('public');

        $company = $this->companyUser();
        Sanctum::actingAs($company);

        $logo = UploadedFile::fake()->image('logo.png');

        $response = $this->postJson('/api/company/profile', [
            'company_name' => 'Acme Corp',
            'logo' => $logo,
        ]);

        $response->assertOk();
        $logoPath = $response->json('data.logo');
        $this->assertNotNull($logoPath);
        Storage::disk('public')->assertExists($logoPath);
    }

    public function test_company_can_delete_profile(): void
    {
        Storage::fake('public');

        $company = $this->companyUser();
        $profile = CompanyProfile::factory()->create([
            'user_id' => $company->id,
            'logo' => 'logos/logo.png',
        ]);
        Storage::disk('public')->put('logos/logo.png', 'fake image content');

        Sanctum::actingAs($company);

        $response = $this->deleteJson('/api/company/profile');
        $response->assertOk()
            ->assertJson(['success' => true, 'message' => 'Profile deleted successfully.']);

        $this->assertDatabaseMissing('company_profiles', ['id' => $profile->id]);
        Storage::disk('public')->assertMissing('logos/logo.png');
    }
}
