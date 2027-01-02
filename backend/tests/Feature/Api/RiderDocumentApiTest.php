<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class RiderDocumentApiTest extends TestCase
{
    use RefreshDatabase;

    private function rider(): User
    {
        $rider = User::factory()->create();
        $role = Role::query()->firstOrCreate(['code'=>'rider'], ['name'=>'Rider','guard_name'=>'web','is_system'=>true]);
        $rider->roles()->attach($role->id, ['assigned_at'=>now()]);
        $rider->riderProfile()->create(['approval_status'=>'approved','availability_status'=>'available']);
        return $rider;
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $role = Role::query()->firstOrCreate(['code'=>'super_admin'], ['name'=>'Super Admin','guard_name'=>'web','is_system'=>true]);
        $admin->roles()->attach($role->id, ['assigned_at'=>now()]);
        return $admin;
    }

    public function test_rider_can_submit_driving_license_and_vehicle_registration_for_admin_review(): void
    {
        $rider = $this->rider();
        $this->actingAs($rider, 'sanctum')->withHeaders(['Accept' => 'application/json'])->post('/api/v1/rider/compliance/documents', [
            'document_type'=>'driving_license',
            'document_number'=>'DL-TEST-001',
            'issued_on'=>today()->subYear()->toDateString(),
            'expires_on'=>today()->addYear()->toDateString(),
            'issuing_authority'=>'Transport Authority',
            'file'=>UploadedFile::fake()->create('licence.pdf', 200, 'application/pdf'),
        ])->assertCreated()->assertJsonPath('document.status','pending');

        $this->actingAs($rider, 'sanctum')->postJson('/api/v1/rider/compliance/documents', [
            'document_type'=>'vehicle_registration',
            'document_number'=>'REG-TEST-001',
            'expires_on'=>today()->addDays(20)->toDateString(),
            'file'=>UploadedFile::fake()->image('registration.png'),
        ])->assertCreated();

        $this->actingAs($this->admin(), 'sanctum')->getJson('/api/v1/admin/access/rider-compliance')->assertOk()
            ->assertJsonPath('documents.total',2)
            ->assertJsonPath('compliance_summary.pending_documents',2)
            ->assertJsonPath('compliance_summary.documents_expiring_30_days',1);
    }

    public function test_admin_can_verify_document_but_rider_cannot_review_it(): void
    {
        $rider = $this->rider();
        $response = $this->actingAs($rider, 'sanctum')->postJson('/api/v1/rider/compliance/documents', [
            'document_type'=>'driving_license','document_number'=>'DL-TEST-002',
            'file'=>UploadedFile::fake()->create('licence.pdf', 200, 'application/pdf'),
        ])->assertCreated();
        $id = $response->json('document.id');

        $this->actingAs($rider, 'sanctum')->postJson("/api/v1/admin/access/rider-compliance/documents/{$id}/review", [
            'status'=>'verified',
        ])->assertForbidden();

        $this->actingAs($this->admin(), 'sanctum')->postJson("/api/v1/admin/access/rider-compliance/documents/{$id}/review", [
            'status'=>'verified','review_note'=>'Details checked.',
        ])->assertOk()->assertJsonPath('document.status','verified');
    }
}
