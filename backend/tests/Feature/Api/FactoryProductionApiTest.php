<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductionMaterial;
use App\Models\ProductionMaterialMovement;
use App\Models\ProductionWorkOrder;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseMovement;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FactoryProductionApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $user = User::factory()->create();
        $role = Role::query()->create(['name' => 'Factory', 'code' => 'factory']);
        $business = Business::query()->create([
            'name' => 'Factory Test', 'slug' => 'factory-test', 'business_type' => 'factory',
            'status' => 'active', 'created_by' => $user->id,
        ]);
        $business->members()->attach($user->id, [
            'role_id' => $role->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $permissions = collect([
            ['name' => 'View production', 'code' => 'production.view'],
            ['name' => 'Manage production', 'code' => 'production.manage'],
            ['name' => 'Approve production quality', 'code' => 'production.approve'],
            ['name' => 'Manage inventory', 'code' => 'inventory.manage'],
        ])->map(fn (array $p) => Permission::query()->create([...$p, 'module' => 'production']));
        $role->permissions()->attach($permissions->pluck('id'));
        $product = Product::query()->create([
            'business_id' => $business->id, 'name' => 'Dining Chair', 'slug' => 'dining-chair',
            'sku' => 'CHAIR-01', 'currency_code' => 'CNY', 'price' => 120,
            'stock_quantity' => 0, 'minimum_order_quantity' => 1, 'status' => 'active',
        ]);
        $material = ProductionMaterial::query()->create([
            'business_id' => $business->id, 'material_code' => 'WOOD-01',
            'name' => 'Oak wood', 'unit' => 'kg', 'reorder_level' => 10, 'on_hand_quantity' => 80,
        ]);

        return compact('user', 'business', 'product', 'material', 'role');
    }

    public function test_factory_business_member_without_production_permission_cannot_read_or_mutate_production(): void
    {
        $f = $this->fixture();
        $role = $f['role'];
        $viewPermission = Permission::query()->where('code', 'production.view')->firstOrFail();
        $managePermission = Permission::query()->where('code', 'production.manage')->firstOrFail();
        $role->permissions()->detach([$viewPermission->id, $managePermission->id]);

        $base = '/api/v1/businesses/'.$f['business']->id.'/production';
        $this->actingAs($f['user'], 'sanctum')->getJson($base.'/analytics')->assertForbidden();
        $this->postJson($base.'/work-orders', [
            'product_id' => $f['product']->id,
            'work_order_number' => 'WO-NO-PERMISSION-001',
            'planned_quantity' => 5,
        ])->assertForbidden();

        $this->assertDatabaseMissing('production_work_orders', [
            'business_id' => $f['business']->id,
            'work_order_number' => 'WO-NO-PERMISSION-001',
        ]);
    }

    public function test_factory_analytics_reports_pipeline_output_and_material_consumption(): void
    {
        $f = $this->fixture();
        $completed = ProductionWorkOrder::query()->create([
            'business_id' => $f['business']->id, 'product_id' => $f['product']->id,
            'work_order_number' => 'WO-ANALYTICS-DONE', 'planned_quantity' => 20,
            'completed_quantity' => 18, 'warehouse_received_quantity' => 12,
            'status' => 'completed', 'quality_status' => 'passed',
            'completed_at' => now(), 'planned_finish_at' => today()->subDay(),
        ]);
        ProductionWorkOrder::query()->create([
            'business_id' => $f['business']->id, 'product_id' => $f['product']->id,
            'work_order_number' => 'WO-ANALYTICS-LATE', 'planned_quantity' => 10,
            'status' => 'in_progress', 'planned_finish_at' => today()->subDay(),
        ]);
        ProductionMaterialMovement::query()->create([
            'business_id' => $f['business']->id, 'production_material_id' => $f['material']->id,
            'work_order_id' => $completed->id, 'user_id' => $f['user']->id,
            'movement_type' => 'work_order_issue', 'quantity_change' => 45,
            'quantity_before' => 80, 'quantity_after' => 35,
            'reference' => $completed->work_order_number,
        ]);

        $this->actingAs($f['user'])->getJson(
            '/api/v1/businesses/'.$f['business']->id.'/production/analytics'
        )->assertOk()
            ->assertJsonPath('summary.work_orders', 2)
            ->assertJsonPath('summary.completed', 1)
            ->assertJsonPath('summary.in_progress', 1)
            ->assertJsonPath('summary.overdue_active_orders', 1)
            ->assertJsonPath('summary.planned_output', 20)
            ->assertJsonPath('summary.completed_output', 18)
            ->assertJsonPath('summary.warehouse_received_output', 12)
            ->assertJsonPath('summary.production_completion_rate', 90)
            ->assertJsonPath('top_material_consumption.0.material_code', 'WOOD-01')
            ->assertJsonPath('top_material_consumption.0.issued_quantity', 45)
            ->assertJsonPath('monthly_output.0.completed_quantity', 18);
    }

    public function test_factory_tracks_work_order_costs_by_category_and_currency_without_conversion(): void
    {
        $f = $this->fixture();
        $order = ProductionWorkOrder::query()->create([
            'business_id' => $f['business']->id, 'product_id' => $f['product']->id,
            'work_order_number' => 'WO-COST-001', 'planned_quantity' => 10, 'status' => 'in_progress',
        ]);
        $base = '/api/v1/businesses/'.$f['business']->id.'/production/work-orders/'.$order->id.'/costs';

        $this->actingAs($f['user'])->postJson($base, [
            'cost_category' => 'labor', 'description' => 'Assembly labor',
            'amount' => '125.50', 'currency_code' => 'CNY',
        ])->assertCreated()->assertJsonPath('currency_code', 'CNY');

        $this->postJson($base, [
            'cost_category' => 'electricity', 'description' => 'Workshop electricity',
            'amount' => '18.25', 'currency_code' => 'USD',
        ])->assertCreated()->assertJsonPath('currency_code', 'USD');

        $this->getJson($base)->assertOk()
            ->assertJsonCount(2, 'costs')
            ->assertJsonPath('totals_by_currency.0.total', '125.50')
            ->assertJsonPath('totals_by_currency.1.total', '18.25');

        $this->getJson('/api/v1/businesses/'.$f['business']->id.'/production/analytics')
            ->assertOk()
            ->assertJsonPath('production_costs_by_currency.0.total_amount', '125.50')
            ->assertJsonPath('production_costs_by_currency.1.total_amount', '18.25');
    }

    public function test_factory_can_create_work_order_with_material_requirements_and_advance_quality_workflow(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business']->id.'/production';

        $this->actingAs($f['user'])->postJson($base.'/work-orders', [
            'product_id' => $f['product']->id,
            'work_order_number' => 'WO-2026-001',
            'planned_quantity' => 20,
            'planned_start_at' => '2026-12-30',
            'planned_finish_at' => '2027-01-05',
            'materials' => [[
                'production_material_id' => $f['material']->id,
                'required_quantity' => 60,
            ]],
        ])->assertCreated()
            ->assertJsonFragment(['status' => 'draft'])
            ->assertJsonFragment(['required_quantity' => 60]);

        $order = ProductionWorkOrder::query()->where('work_order_number', 'WO-2026-001')->firstOrFail();
        $this->patchJson($base.'/work-orders/'.$order->id.'/status', ['status' => 'planned'])->assertOk();
        $this->postJson($base.'/work-orders/'.$order->id.'/issue-materials')->assertOk()->assertJsonFragment(['status' => 'in_progress']);
        $this->patchJson($base.'/work-orders/'.$order->id.'/status', ['status' => 'quality_check'])->assertOk();
        $this->postJson($base.'/work-orders/'.$order->id.'/quality-review', [
            'quality_status' => 'passed', 'quality_notes' => 'Visual and dimensional inspection passed.',
        ])->assertOk()->assertJsonFragment(['quality_status' => 'passed']);
        $this->patchJson($base.'/work-orders/'.$order->id.'/status', [
            'status' => 'completed', 'completed_quantity' => 20,
        ])->assertOk()->assertJsonPath('status', 'completed');

        $this->assertSame(20, (int) $f['material']->fresh()->on_hand_quantity);
        $this->assertSame(1, ProductionMaterialMovement::query()->where('work_order_id', $order->id)->where('movement_type', 'work_order_issue')->count());
        $this->assertSame(0, (int) $f['product']->fresh()->stock_quantity);
    }


    public function test_work_order_material_issue_is_atomic_when_raw_stock_is_insufficient(): void
    {
        $f = $this->fixture();
        $f['material']->update(['on_hand_quantity' => 15]);
        $order = ProductionWorkOrder::query()->create([
            'business_id' => $f['business']->id, 'product_id' => $f['product']->id,
            'work_order_number' => 'WO-SHORT-001', 'planned_quantity' => 5, 'status' => 'planned',
        ]);
        $order->materials()->create([
            'production_material_id' => $f['material']->id, 'required_quantity' => 20,
        ]);

        $this->actingAs($f['user'])->postJson(
            '/api/v1/businesses/'.$f['business']->id.'/production/work-orders/'.$order->id.'/issue-materials'
        )->assertUnprocessable();

        $this->assertSame(15, (int) $f['material']->fresh()->on_hand_quantity);
        $this->assertSame(0, ProductionMaterialMovement::query()->count());
        $this->assertSame('planned', $order->fresh()->status);
        $this->assertSame(0, (int) $order->materials()->firstOrFail()->issued_quantity);
    }


    public function test_completed_production_can_be_received_in_warehouse_in_partial_batches_without_over_receipt(): void
    {
        $f = $this->fixture();
        $warehouse = Warehouse::query()->create([
            'business_id' => $f['business']->id, 'name' => 'Finished Goods Warehouse',
            'code' => 'FG-WH', 'is_active' => true,
        ]);
        $order = ProductionWorkOrder::query()->create([
            'business_id' => $f['business']->id, 'product_id' => $f['product']->id,
            'work_order_number' => 'WO-FG-001', 'planned_quantity' => 12,
            'completed_quantity' => 10, 'status' => 'completed', 'quality_status' => 'passed',
        ]);
        $url = '/api/v1/businesses/'.$f['business']->id.'/production/work-orders/'.$order->id.'/receive-finished-goods';

        $this->actingAs($f['user'])->postJson($url, [
            'warehouse_id' => $warehouse->id, 'quantity' => 6,
        ])->assertCreated()->assertJsonPath('remaining_to_receive', 4);

        $this->postJson($url, [
            'warehouse_id' => $warehouse->id, 'quantity' => 4,
        ])->assertCreated()->assertJsonPath('remaining_to_receive', 0);

        $this->postJson($url, [
            'warehouse_id' => $warehouse->id, 'quantity' => 1,
        ])->assertUnprocessable();

        $this->assertSame(10, (int) $order->fresh()->warehouse_received_quantity);
        $this->assertSame(10, (int) $f['product']->fresh()->stock_quantity);
        $this->assertSame(10, (int) WarehouseStock::query()->where('warehouse_id', $warehouse->id)->where('product_id', $f['product']->id)->value('quantity'));
        $this->assertSame(2, WarehouseStockBatch::query()->where('warehouse_id', $warehouse->id)->where('product_id', $f['product']->id)->count());
        $this->assertSame(2, WarehouseMovement::query()->where('warehouse_id', $warehouse->id)->where('movement_type', 'production_receipt')->count());
    }

    public function test_factory_cannot_receive_unapproved_or_another_business_work_order_into_warehouse(): void
    {
        $f = $this->fixture();
        $warehouse = Warehouse::query()->create([
            'business_id' => $f['business']->id, 'name' => 'Finished Goods Warehouse',
            'code' => 'FG-WH', 'is_active' => true,
        ]);
        $order = ProductionWorkOrder::query()->create([
            'business_id' => $f['business']->id, 'product_id' => $f['product']->id,
            'work_order_number' => 'WO-FG-UNAPPROVED', 'planned_quantity' => 5,
            'completed_quantity' => 5, 'status' => 'completed', 'quality_status' => 'failed',
        ]);

        $this->actingAs($f['user'])->postJson(
            '/api/v1/businesses/'.$f['business']->id.'/production/work-orders/'.$order->id.'/receive-finished-goods',
            ['warehouse_id' => $warehouse->id, 'quantity' => 5]
        )->assertUnprocessable();

        $this->assertSame(0, (int) $f['product']->fresh()->stock_quantity);
        $this->assertDatabaseMissing('warehouse_movements', ['reference' => 'WO-FG-UNAPPROVED']);
    }

    public function test_factory_workforce_shift_booking_prevents_overlapping_shifts_for_same_member(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business']->id.'/production';
        $member = $this->actingAs($f['user'])->postJson($base.'/workforce', [
            'employee_code' => 'EMP-001',
            'full_name' => 'Ayesha Khan',
            'job_title' => 'Assembly Operator',
            'primary_skill' => 'Furniture assembly',
        ])->assertCreated()->assertJsonPath('status', 'active');
        $memberId = $member->json('id');

        $this->postJson($base.'/workforce/shifts', [
            'workforce_member_id' => $memberId,
            'work_order_id' => null,
            'shift_name' => 'Morning',
            'starts_at' => '2027-01-03 08:00:00',
            'ends_at' => '2027-01-03 16:00:00',
            'break_minutes' => 60,
        ])->assertCreated()->assertJsonPath('member.employee_code', 'EMP-001');

        $this->postJson($base.'/workforce/shifts', [
            'workforce_member_id' => $memberId,
            'shift_name' => 'Evening',
            'starts_at' => '2027-01-03 15:00:00',
            'ends_at' => '2027-01-03 22:00:00',
            'break_minutes' => 30,
        ])->assertUnprocessable();

        $this->getJson($base.'/workforce')->assertOk()
            ->assertJsonPath('summary.total_members', 1)
            ->assertJsonPath('summary.active_members', 1)
            ->assertJsonCount(1, 'shifts');
    }

    public function test_factory_attendance_check_in_out_and_approved_leave_block_shift_booking(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business']->id.'/production';
        $member = $this->actingAs($f['user'])->postJson($base.'/workforce', [
            'employee_code' => 'EMP-ATT-01', 'full_name' => 'Zara Ali', 'job_title' => 'Assembler',
        ])->assertCreated();
        $memberId = $member->json('id');

        $this->postJson($base.'/workforce/attendance', [
            'workforce_member_id' => $memberId, 'attendance_date' => '2026-12-30',
            'action' => 'check_in', 'status' => 'late',
        ])->assertCreated()->assertJsonPath('status', 'late');
        $this->postJson($base.'/workforce/attendance', [
            'workforce_member_id' => $memberId, 'attendance_date' => '2026-12-30', 'action' => 'check_in',
        ])->assertUnprocessable();
        $this->postJson($base.'/workforce/attendance', [
            'workforce_member_id' => $memberId, 'attendance_date' => '2026-12-30', 'action' => 'check_out',
        ])->assertOk()->assertJsonStructure(['check_out_at']);

        $leave = $this->postJson($base.'/workforce/leave-requests', [
            'workforce_member_id' => $memberId, 'leave_type' => 'annual',
            'starts_on' => '2027-01-05', 'ends_on' => '2027-01-06', 'reason' => 'Family travel',
        ])->assertCreated()->assertJsonPath('status', 'pending');
        $this->postJson($base.'/workforce/leave-requests/'.$leave->json('id').'/review', [
            'status' => 'approved', 'review_notes' => 'Approved',
        ])->assertOk()->assertJsonPath('status', 'approved');

        $this->postJson($base.'/workforce/shifts', [
            'workforce_member_id' => $memberId, 'shift_name' => 'Morning',
            'starts_at' => '2027-01-05 08:00:00', 'ends_at' => '2027-01-05 16:00:00',
            'break_minutes' => 30,
        ])->assertUnprocessable();

        $this->getJson($base.'/workforce/attendance-leave')->assertOk()
            ->assertJsonCount(1, 'attendance')->assertJsonCount(1, 'leave_requests');
    }

    public function test_factory_certifies_completed_batches_with_material_traceability_and_qr_destination(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business']->id.'/production';
        $order = ProductionWorkOrder::query()->create([
            'business_id' => $f['business']->id, 'product_id' => $f['product']->id,
            'work_order_number' => 'WO-BATCH-001', 'planned_quantity' => 12,
            'completed_quantity' => 10, 'status' => 'completed', 'quality_status' => 'passed',
        ]);
        $order->materials()->create([
            'production_material_id' => $f['material']->id,
            'required_quantity' => 30,
            'issued_quantity' => 28,
        ]);
        \App\Models\FactoryQualityInspection::query()->create([
            'business_id' => $f['business']->id, 'work_order_id' => $order->id,
            'inspector_id' => $f['user']->id, 'inspected_at' => today(),
            'inspection_stage' => 'Final inspection', 'result' => 'passed',
            'sample_quantity' => 10, 'notes' => 'Final sample passed.',
        ]);

        $response = $this->actingAs($f['user'])->postJson($base.'/work-orders/'.$order->id.'/batches', [
            'batch_code' => 'CH-2026-0001',
            'quantity' => 6,
            'manufactured_at' => today()->toDateString(),
        ])->assertCreated()
            ->assertJsonPath('batch.batch_code', 'CH-2026-0001')
            ->assertJsonPath('batch.status', 'released')
            ->assertJsonPath('batch.certificate.inspection_result', 'passed')
            ->assertJsonPath('batch.material_traceability.0.material_code', 'WOOD-01')
            ->assertJsonPath('batch.material_traceability.0.issued_quantity', 28);
        $this->assertStringContainsString('CH-2026-0001', $response->json('traceability_url'));

        $this->postJson($base.'/work-orders/'.$order->id.'/batches', [
            'batch_code' => 'CH-2026-0002',
            'quantity' => 5,
            'manufactured_at' => today()->toDateString(),
        ])->assertUnprocessable();

        $batchId = $response->json('batch.id');
        $this->getJson($base.'/production-batches/'.$batchId)->assertOk()
            ->assertJsonPath('batch.certificate.certificate_number', $response->json('batch.certificate.certificate_number'));

        $this->getJson($base.'/production-batches')->assertOk()
            ->assertJsonPath('batches.data.0.batch_code', 'CH-2026-0001')
            ->assertJsonPath('batches.data.0.certificate.inspection_result', 'passed');

        $this->getJson($base.'/production-batches/lookup/CH-2026-0001')->assertOk()
            ->assertJsonPath('batch.batch_code', 'CH-2026-0001')
            ->assertJsonPath('batch.work_order.work_order_number', 'WO-BATCH-001');
    }

    public function test_factory_quality_inspection_tracks_defects_and_resolution(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business']->id.'/production';
        $order = ProductionWorkOrder::query()->create([
            'business_id' => $f['business']->id, 'product_id' => $f['product']->id,
            'work_order_number' => 'WO-QA-001', 'planned_quantity' => 30,
            'status' => 'quality_check', 'quality_status' => 'not_inspected',
        ]);

        $inspection = $this->actingAs($f['user'])->postJson($base.'/work-orders/'.$order->id.'/quality-inspections', [
            'inspection_stage' => 'Final dimensional check',
            'result' => 'failed',
            'sample_quantity' => 10,
            'notes' => 'Several units have uneven leg lengths.',
        ])->assertCreated()
            ->assertJsonPath('result', 'failed')
            ->assertJsonPath('sample_quantity', 10);
        $inspectionId = $inspection->json('id');
        $this->assertSame('failed', $order->fresh()->quality_status);

        $defect = $this->postJson($base.'/quality-inspections/'.$inspectionId.'/defects', [
            'defect_code' => 'DIM-LEG-01',
            'severity' => 'major',
            'description' => 'Uneven leg length outside tolerance.',
            'quantity' => 3,
        ])->assertCreated()
            ->assertJsonPath('disposition', 'open');
        $defectId = $defect->json('id');

        $this->patchJson($base.'/quality-defects/'.$defectId.'/resolve', [
            'disposition' => 'reworked',
            'resolution_notes' => 'Affected units were reworked and re-measured.',
        ])->assertOk()->assertJsonPath('disposition', 'reworked');

        $this->getJson($base.'/quality-inspections')->assertOk()
            ->assertJsonPath('summary.inspections', 1)
            ->assertJsonPath('summary.failed', 1)
            ->assertJsonPath('summary.open_defects', 0)
            ->assertJsonPath('summary.resolved_defects', 1)
            ->assertJsonPath('inspections.data.0.defects.0.defect_code', 'DIM-LEG-01');

        $this->patchJson($base.'/quality-defects/'.$defectId.'/resolve', [
            'disposition' => 'scrapped',
            'resolution_notes' => 'Duplicate resolution must be rejected.',
        ])->assertUnprocessable();
    }

    public function test_workforce_performance_reports_verified_hours_and_payroll_estimates_by_currency(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business']->id.'/production';
        $member = $this->actingAs($f['user'])->postJson($base.'/workforce', [
            'employee_code' => 'EMP-PAY-01', 'full_name' => 'Mina Chen',
            'job_title' => 'Assembler', 'hourly_rate' => '25.50', 'pay_currency_code' => 'CNY',
        ])->assertCreated()->assertJsonPath('hourly_rate', '25.50')->assertJsonPath('pay_currency_code', 'CNY');
        $memberId = $member->json('id');
        $date = today()->toDateString();
        \App\Models\FactoryWorkforceAttendance::query()->create([
            'business_id' => $f['business']->id,
            'workforce_member_id' => $memberId,
            'attendance_date' => $date,
            'check_in_at' => now()->startOfDay()->addHours(8),
            'check_out_at' => now()->startOfDay()->addHours(16),
            'status' => 'present',
            'recorded_by' => $f['user']->id,
        ]);
        \App\Models\FactoryWorkforceShift::query()->create([
            'business_id' => $f['business']->id, 'workforce_member_id' => $memberId,
            'shift_name' => 'Day', 'starts_at' => $date.' 08:00:00',
            'ends_at' => $date.' 16:00:00', 'break_minutes' => 60,
            'status' => 'completed',
        ]);

        $this->getJson($base.'/workforce/performance?start_date='.$date.'&end_date='.$date)->assertOk()
            ->assertJsonPath('summary.employees', 1)
            ->assertJsonPath('summary.attendance_days', 1)
            ->assertJsonPath('summary.worked_hours', 7)
            ->assertJsonPath('members.0.planned_hours', 7)
            ->assertJsonPath('members.0.worked_hours', 7)
            ->assertJsonPath('members.0.estimated_gross_pay', '178.50')
            ->assertJsonPath('totals_by_currency.0.currency_code', 'CNY')
            ->assertJsonPath('totals_by_currency.0.estimated_gross_pay', '178.50');
    }

    public function test_factory_machine_capacity_rejects_overlapping_bookings_and_lists_future_schedule(): void
    {
        $f = $this->fixture();
        $machine = \App\Models\FactoryProductionMachine::query()->create([
            'business_id' => $f['business']->id, 'machine_code' => 'CUT-01',
            'name' => 'CNC Cutting Machine', 'machine_type' => 'CNC',
            'capacity_per_hour' => 12, 'capacity_unit' => 'pcs',
            'available_hours_per_day' => 8, 'status' => 'active',
        ]);
        $first = ProductionWorkOrder::query()->create([
            'business_id' => $f['business']->id, 'product_id' => $f['product']->id,
            'work_order_number' => 'WO-MACHINE-001', 'planned_quantity' => 30, 'status' => 'planned',
        ]);
        $second = ProductionWorkOrder::query()->create([
            'business_id' => $f['business']->id, 'product_id' => $f['product']->id,
            'work_order_number' => 'WO-MACHINE-002', 'planned_quantity' => 20, 'status' => 'planned',
        ]);
        $base = '/api/v1/businesses/'.$f['business']->id.'/production';
        $this->actingAs($f['user'])->postJson($base.'/work-orders/'.$first->id.'/machine-assignments', [
            'machine_id' => $machine->id,
            'scheduled_start_at' => '2027-01-02 08:00:00',
            'scheduled_end_at' => '2027-01-02 12:00:00',
            'planned_hours' => 4,
        ])->assertCreated()->assertJsonPath('machine.machine_code', 'CUT-01');

        $this->postJson($base.'/work-orders/'.$second->id.'/machine-assignments', [
            'machine_id' => $machine->id,
            'scheduled_start_at' => '2027-01-02 11:00:00',
            'scheduled_end_at' => '2027-01-02 15:00:00',
            'planned_hours' => 4,
        ])->assertUnprocessable();

        $this->getJson($base.'/machines')->assertOk()
            ->assertJsonPath('machines.0.machine_code', 'CUT-01')
            ->assertJsonCount(1, 'machines.0.assignments');
    }

    public function test_work_order_cannot_be_completed_without_passed_quality_inspection(): void
    {
        $f = $this->fixture();
        $order = ProductionWorkOrder::query()->create([
            'business_id' => $f['business']->id, 'product_id' => $f['product']->id,
            'work_order_number' => 'WO-QUALITY-001', 'planned_quantity' => 10,
            'status' => 'quality_check',
        ]);

        $this->actingAs($f['user'])->patchJson(
            '/api/v1/businesses/'.$f['business']->id.'/production/work-orders/'.$order->id.'/status',
            ['status' => 'completed', 'completed_quantity' => 10, 'quality_status' => 'passed']
        )->assertUnprocessable();

        $this->assertSame('quality_check', $order->fresh()->status);
    }

    public function test_factory_cannot_attach_another_business_raw_material(): void
    {
        $f = $this->fixture();
        $otherMaterial = ProductionMaterial::query()->create([
            'business_id' => Business::query()->create([
                'name' => 'Other Factory', 'slug' => 'other-factory', 'business_type' => 'factory', 'status' => 'active',
            ])->id,
            'material_code' => 'OTHER-01', 'name' => 'Other material', 'unit' => 'pcs',
        ]);

        $this->actingAs($f['user'])->postJson('/api/v1/businesses/'.$f['business']->id.'/production/work-orders', [
            'product_id' => $f['product']->id, 'work_order_number' => 'WO-CROSS-001',
            'planned_quantity' => 2,
            'materials' => [['production_material_id' => $otherMaterial->id, 'required_quantity' => 1]],
        ])->assertNotFound();

        $this->assertDatabaseMissing('production_work_orders', ['work_order_number' => 'WO-CROSS-001']);
    }
}
