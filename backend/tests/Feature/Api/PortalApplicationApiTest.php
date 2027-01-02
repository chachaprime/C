<?php

namespace Tests\Feature\Api;

use App\Models\City;
use App\Models\Country;
use App\Models\PortalApplication;
use App\Models\Role;
use App\Models\User;
use App\Notifications\PortalApplicationStatusNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PortalApplicationApiTest extends TestCase
{
    use RefreshDatabase;

    private function location(): array
    {
        $country = Country::query()->create([
            'code' => 'PK',
            'name' => 'Pakistan',
            'currency_code' => 'PKR',
            'is_active' => true,
        ]);
        $city = City::query()->create([
            'country_id' => $country->id,
            'name' => 'Lahore',
            'slug' => 'lahore',
            'is_active' => true,
        ]);

        return [$country, $city];
    }


    public function test_public_seller_application_is_not_available_for_the_single_vendor_store(): void
    {
        [$country, $city] = $this->location();
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/portal-applications', [
            'portal_role' => 'seller',
            'legal_name' => 'External Seller',
            'business_name' => 'External Store',
            'phone' => '+923001234567',
            'country_id' => $country->id,
            'city_id' => $city->id,
            'address' => 'Lahore',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('portal_applications', 0);
        $this->assertDatabaseCount('businesses', 0);
    }

    public function test_portal_application_requires_a_matching_active_country_and_city(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        [$country] = $this->location();
        $otherCountry = Country::query()->create([
            'code' => 'CN',
            'name' => 'China',
            'currency_code' => 'CNY',
            'is_active' => true,
        ]);
        $city = City::query()->create([
            'country_id' => $otherCountry->id,
            'name' => 'Yiwu',
            'slug' => 'yiwu',
            'is_active' => true,
        ]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/portal-applications', [
            'portal_role' => 'supplier',
            'legal_name' => 'Example Trading Ltd',
            'business_name' => 'Example Store',
            'phone' => '+923001234567',
            'country_id' => $country->id,
            'city_id' => $city->id,
            'address' => 'Main market, Lahore',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('portal_applications', 0);
    }

    public function test_supplier_application_stays_pending_until_required_documents_are_approved(): void
    {
        Storage::fake('local');
        Notification::fake();
        [$country, $city] = $this->location();
        $user = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/portal-applications', [
            'portal_role' => 'supplier',
            'legal_name' => 'Example Trading Ltd',
            'business_name' => 'Example Store',
            'registration_number' => 'REG-1001',
            'phone' => '+923001234567',
            'country_id' => $country->id,
            'city_id' => $city->id,
            'address' => 'Main market, Lahore',
            'profile_data' => ['portal_details' => ['product_categories' => 'Electronics']],
        ])->assertCreated()
            ->assertJsonPath('application.status', 'documents_pending')
            ->assertJsonCount(3, 'required_documents');

        $applicationId = $response->json('application.id');
        $this->assertDatabaseHas('portal_applications', ['id' => $applicationId]);
        $this->assertSame('Electronics', PortalApplication::query()->findOrFail($applicationId)->profile_data['portal_details']['product_categories']);
        $documents = [
            'government_id',
            'business_license',
            'address_proof',
        ];

        foreach ($documents as $type) {
            $this->actingAs($user, 'sanctum')->postJson(
                '/api/v1/portal-applications/'.$applicationId.'/documents',
                [
                    'document_type' => $type,
                    'file' => UploadedFile::fake()->create($type.'.jpg', 100, 'image/jpeg'),
                ]
            )->assertCreated();
        }

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/portal-applications/'.$applicationId.'/submit')
            ->assertOk()
            ->assertJsonPath('application.status', 'pending_review');

        $admin = User::factory()->create(['email_verified_at' => now()]);
        $adminRole = Role::query()->create([
            'name' => 'Super Admin',
            'code' => 'super_admin',
            'guard_name' => 'web',
            'is_system' => true,
        ]);
        $supplierRole = Role::query()->create([
            'name' => 'Supplier',
            'code' => 'supplier',
            'guard_name' => 'web',
            'is_system' => true,
        ]);
        $admin->roles()->attach($adminRole->id, ['assigned_at' => now()]);

        $application = PortalApplication::query()->findOrFail($applicationId);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/portal-applications')
            ->assertOk()
            ->assertJsonPath('applications.data.0.profile_data.portal_details.product_categories', 'Electronics')
            ->assertJsonPath('applications.data.0.required_documents.0', 'government_id');
        $this->actingAs($admin, 'sanctum')->postJson(
            '/api/v1/admin/portal-applications/'.$applicationId.'/review',
            ['decision' => 'approved', 'review_note' => 'All submitted documents verified.']
        )->assertUnprocessable();

        foreach ($application->documents as $document) {
            $this->actingAs($admin, 'sanctum')->postJson(
                '/api/v1/admin/portal-applications/documents/'.$document->id.'/review',
                ['decision' => 'approved', 'review_note' => 'Verified.']
            )->assertOk();
        }

        $this->actingAs($admin, 'sanctum')->postJson(
            '/api/v1/admin/portal-applications/'.$applicationId.'/review',
            ['decision' => 'approved', 'review_note' => 'All submitted documents verified.']
        )->assertOk()->assertJsonPath('application.status', 'approved');

        $this->assertDatabaseHas('user_roles', [
            'user_id' => $user->id,
            'role_id' => $supplierRole->id,
        ]);
        $this->assertDatabaseHas('businesses', [
            'created_by' => $user->id,
            'business_type' => 'supplier',
            'status' => 'active',
        ]);
        Notification::assertSentTo($user, PortalApplicationStatusNotification::class);
    }

    public function test_approved_rider_application_creates_a_pending_rider_profile_and_city_coverage(): void
    {
        Storage::fake('local');
        Notification::fake();
        [$country, $city] = $this->location();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $application = $this->actingAs($user, 'sanctum')->postJson('/api/v1/portal-applications', [
            'portal_role' => 'rider',
            'legal_name' => 'Rider Applicant',
            'phone' => '+923001234567',
            'country_id' => $country->id,
            'city_id' => $city->id,
            'address' => 'Lahore',
            'profile_data' => ['vehicle_type' => 'Motorcycle'],
        ])->assertCreated()->json('application');

        foreach (['government_id', 'driving_license', 'vehicle_registration'] as $type) {
            $this->actingAs($user, 'sanctum')->postJson('/api/v1/portal-applications/'.$application['id'].'/documents', [
                'document_type' => $type,
                'file' => UploadedFile::fake()->create($type.'.pdf', 100, 'application/pdf'),
            ])->assertCreated();
        }
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/portal-applications/'.$application['id'].'/submit')->assertOk();

        $admin = User::factory()->create(['email_verified_at' => now()]);
        $adminRole = Role::query()->create(['name' => 'Super Admin', 'code' => 'super_admin', 'guard_name' => 'web', 'is_system' => true]);
        $riderRole = Role::query()->create(['name' => 'Rider', 'code' => 'rider', 'guard_name' => 'web', 'is_system' => true]);
        $admin->roles()->attach($adminRole->id, ['assigned_at' => now()]);
        $record = PortalApplication::query()->findOrFail($application['id']);

        foreach ($record->documents as $document) {
            $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/portal-applications/documents/'.$document->id.'/review', [
                'decision' => 'approved',
            ])->assertOk();
        }
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/portal-applications/'.$application['id'].'/review', [
            'decision' => 'approved',
            'review_note' => 'Identity and rider documents verified.',
        ])->assertOk();

        $this->assertDatabaseHas('rider_profiles', [
            'user_id' => $user->id,
            'approval_status' => 'pending',
            'availability_status' => 'offline',
            'vehicle_type' => 'Motorcycle',
        ]);
        $this->assertDatabaseHas('rider_city_coverage', [
            'rider_profile_id' => $user->riderProfile()->value('id'),
            'city_id' => $city->id,
        ]);
        $this->assertDatabaseHas('user_roles', ['user_id' => $user->id, 'role_id' => $riderRole->id]);
    }

    public function test_rejected_document_returns_application_to_needs_information_and_notifies_applicant(): void
    {
        Storage::fake('local');
        Notification::fake();
        [$country, $city] = $this->location();
        $user = User::factory()->create(['email_verified_at' => now()]);

        $application = $this->actingAs($user, 'sanctum')->postJson('/api/v1/portal-applications', [
            'portal_role' => 'supplier',
            'legal_name' => 'Document Review Applicant',
            'business_name' => 'Document Review Store',
            'phone' => '+923001234567',
            'country_id' => $country->id,
            'city_id' => $city->id,
            'address' => 'Lahore',
        ])->assertCreated()->json('application');

        $documentIds = [];
        foreach (['government_id', 'business_license', 'address_proof'] as $type) {
            $documentIds[] = $this->actingAs($user, 'sanctum')->postJson(
                '/api/v1/portal-applications/'.$application['id'].'/documents',
                ['document_type' => $type, 'file' => UploadedFile::fake()->create($type.'.pdf', 100, 'application/pdf')]
            )->assertCreated()->json('document.id');
        }
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/portal-applications/'.$application['id'].'/submit')->assertOk();

        $admin = User::factory()->create(['email_verified_at' => now()]);
        $adminRole = Role::query()->create(['name' => 'Super Admin', 'code' => 'super_admin', 'guard_name' => 'web', 'is_system' => true]);
        $admin->roles()->attach($adminRole->id, ['assigned_at' => now()]);

        $this->actingAs($admin, 'sanctum')->postJson(
            '/api/v1/admin/portal-applications/documents/'.$documentIds[0].'/review',
            ['decision' => 'rejected', 'review_note' => 'Please upload a clearer identity document.']
        )->assertOk()->assertJsonPath('document.status', 'rejected');

        $this->assertDatabaseHas('portal_applications', [
            'id' => $application['id'],
            'status' => 'needs_information',
        ]);
        Notification::assertSentTo($user, PortalApplicationStatusNotification::class);
    }

    public function test_non_admin_cannot_read_the_admin_portal_application_queue(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/portal-applications')
            ->assertForbidden();
    }
}
