<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseMovement;
use App\Models\WarehouseStock;
use App\Models\WarehouseVariantStock;
use App\Models\WarehouseStockBatch;
use App\Models\WarehouseTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class WarehouseTransferApiTest extends TestCase
{
    use RefreshDatabase;

    private function transferFixture(int $sourceQuantity, int $transferQuantity): array
    {
        $user = User::factory()->create();
        $role = Role::query()->create(['name' => 'Seller', 'code' => 'seller']);
        $business = Business::query()->create([
            'name' => 'Test Business',
            'slug' => 'test-business',
            'business_type' => 'seller',
            'status' => 'active',
            'created_by' => $user->id,
        ]);
        $business->members()->attach($user->id, [
            'role_id' => $role->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $permissions = collect([
            ['name' => 'View inventory', 'code' => 'inventory.view'],
            ['name' => 'Manage inventory', 'code' => 'inventory.manage'],
            ['name' => 'Approve inventory transfers', 'code' => 'inventory.approve'],
        ])->map(fn (array $permission): Permission => Permission::query()->create([
            ...$permission,
            'module' => 'inventory',
        ]));
        $role->permissions()->attach($permissions->pluck('id')->all());
        $product = Product::query()->create([
            'business_id' => $business->id,
            'name' => 'Test Product',
            'slug' => 'test-product',
            'currency_code' => 'USD',
            'price' => 10,
            'stock_quantity' => $sourceQuantity,
            'status' => 'active',
        ]);
        $source = Warehouse::query()->create([
            'business_id' => $business->id,
            'name' => 'Source',
            'code' => 'SRC',
            'is_active' => true,
        ]);
        $destination = Warehouse::query()->create([
            'business_id' => $business->id,
            'name' => 'Destination',
            'code' => 'DST',
            'is_active' => true,
        ]);
        WarehouseStock::query()->create([
            'warehouse_id' => $source->id,
            'product_id' => $product->id,
            'quantity' => $sourceQuantity,
        ]);
        $transfer = WarehouseTransfer::query()->create([
            'business_id' => $business->id,
            'from_warehouse_id' => $source->id,
            'to_warehouse_id' => $destination->id,
            'product_id' => $product->id,
            'requested_by' => $user->id,
            'quantity' => $transferQuantity,
            'status' => 'pending',
        ]);

        return compact('user', 'role', 'business', 'product', 'source', 'destination', 'transfer');
    }

    public function test_warehouse_manager_can_resolve_receipt_discrepancy_without_silent_stock_adjustment(): void
    {
        $fixture = $this->transferFixture(10, 4);
        $fixture['transfer']->update([
            'status' => 'approved',
            'logistics_status' => 'discrepancy',
            'received_quantity' => 3,
            'discrepancy_note' => 'One unit missing at destination.',
            'received_at' => now(),
        ]);

        $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/transfers/'.$fixture['transfer']->id.'/resolve-discrepancy', [
                'resolution_note' => 'Destination manager checked the cartons and filed a carrier claim.',
            ])
            ->assertOk()
            ->assertJsonPath('transfer.logistics_status', 'discrepancy')
            ->assertJsonPath('transfer.received_quantity', 3)
            ->assertJsonPath('message', 'Receipt discrepancy review recorded. Warehouse stock was not adjusted by this action.');

        $this->assertDatabaseHas('warehouse_transfers', [
            'id' => $fixture['transfer']->id,
            'discrepancy_resolved_by' => $fixture['user']->id,
            'received_quantity' => 3,
        ]);
        $this->assertDatabaseHas('warehouse_transfer_events', [
            'warehouse_transfer_id' => $fixture['transfer']->id,
            'event_type' => 'discrepancy_resolved',
        ]);
        $this->assertSame(10, (int) WarehouseStock::query()
            ->where('warehouse_id', $fixture['source']->id)
            ->where('product_id', $fixture['product']->id)
            ->value('quantity'));
        $this->assertSame(0, (int) WarehouseStock::query()
            ->where('warehouse_id', $fixture['destination']->id)
            ->where('product_id', $fixture['product']->id)
            ->value('quantity'));

        $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/transfers/'.$fixture['transfer']->id.'/resolve-discrepancy', [
                'resolution_note' => 'Duplicate resolution attempt should be rejected.',
            ])->assertUnprocessable();
    }

    public function test_business_member_receives_404_when_requesting_another_business_warehouse(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $otherUser = User::factory()->create();

        $this->actingAs($otherUser)
            ->getJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses')
            ->assertNotFound();
    }

    public function test_business_member_without_inventory_permission_receives_403(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $viewer = User::factory()->create();
        $viewerRole = Role::query()->create(['name' => 'Business Viewer', 'code' => 'business-viewer']);
        $fixture['business']->members()->attach($viewer->id, [
            'role_id' => $viewerRole->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $this->actingAs($viewer)
            ->getJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses')
            ->assertForbidden();
    }

    public function test_warehouse_read_endpoints_require_inventory_view_permission(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $viewPermission = Permission::query()->where('code', 'inventory.view')->firstOrFail();
        $fixture['role']->permissions()->detach($viewPermission->id);
        $base = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses';

        $this->actingAs($fixture['user'])
            ->getJson($base)
            ->assertForbidden();

        $this->getJson($base.'/locations')
            ->assertForbidden();

        $this->getJson($base.'/movements')
            ->assertForbidden();
    }

    public function test_return_inspection_list_requires_inventory_view_permission(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $fixture['role']->permissions()->detach(
            Permission::query()->where('code', 'inventory.view')->firstOrFail()->id
        );

        $this->actingAs($fixture['user'])
            ->getJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/'.$fixture['source']->id.'/return-inspections')
            ->assertForbidden();
    }

    public function test_return_inspection_creation_requires_inventory_manage_permission(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $dispatch = WarehouseMovement::query()->create([
            'business_id' => $fixture['business']->id,
            'warehouse_id' => $fixture['source']->id,
            'product_id' => $fixture['product']->id,
            'user_id' => $fixture['user']->id,
            'movement_type' => 'dispatch',
            'quantity_change' => -4,
            'quantity_before' => 10,
            'quantity_after' => 6,
            'reference' => 'DISPATCH-RETURN-01',
        ]);
        $fixture['role']->permissions()->detach(
            Permission::query()->where('code', 'inventory.manage')->firstOrFail()->id
        );

        $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/'.$fixture['source']->id.'/return-inspections', [
                'original_dispatch_movement_id' => $dispatch->id,
                'quantity' => 1,
                'return_reference' => 'RETURN-LOCKED-01',
                'reason' => 'Customer returned unopened goods.',
            ])
            ->assertForbidden();

        $this->assertSame(0, DB::table('warehouse_return_inspections')->count());
    }

    public function test_return_inspection_review_requires_inventory_approve_permission(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $dispatch = WarehouseMovement::query()->create([
            'business_id' => $fixture['business']->id,
            'warehouse_id' => $fixture['source']->id,
            'product_id' => $fixture['product']->id,
            'user_id' => $fixture['user']->id,
            'movement_type' => 'dispatch',
            'quantity_change' => -2,
            'quantity_before' => 10,
            'quantity_after' => 8,
            'reference' => 'DISPATCH-REVIEW-LOCKED',
        ]);
        $inspectionId = DB::table('warehouse_return_inspections')->insertGetId([
            'business_id' => $fixture['business']->id,
            'warehouse_id' => $fixture['source']->id,
            'original_dispatch_movement_id' => $dispatch->id,
            'return_reference' => 'RETURN-REVIEW-LOCKED',
            'quantity' => 1,
            'reason' => 'Customer return awaiting inspection.',
            'status' => 'pending',
            'received_by' => $fixture['user']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $fixture['role']->permissions()->detach(
            Permission::query()->where('code', 'inventory.approve')->firstOrFail()->id
        );

        $this->actingAs($fixture['user'])
            ->patchJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/'.$fixture['source']->id.'/return-inspections/'.$inspectionId.'/review', [
                'decision' => 'reject',
                'condition' => 'damaged',
                'review_notes' => 'Approval permission is required.',
            ])
            ->assertForbidden();

        $this->assertSame('pending', DB::table('warehouse_return_inspections')->where('id', $inspectionId)->value('status'));
    }

    public function test_stock_audit_creation_requires_inventory_manage_permission(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $fixture['role']->permissions()->detach(
            Permission::query()->where('code', 'inventory.manage')->firstOrFail()->id
        );
        $base = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses';

        $this->actingAs($fixture['user'])
            ->postJson($base.'/audits', ['warehouse_id' => $fixture['source']->id])
            ->assertForbidden();

        $this->assertSame(0, DB::table('warehouse_stock_audits')
            ->where('business_id', $fixture['business']->id)->count());
    }

    public function test_stock_audit_count_updates_require_inventory_manage_permission(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $base = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses';
        $audit = $this->actingAs($fixture['user'])->postJson($base.'/audits', [
            'warehouse_id' => $fixture['source']->id,
        ])->assertCreated();
        $itemId = $audit->json('items.0.id');
        $fixture['role']->permissions()->detach(
            Permission::query()->where('code', 'inventory.manage')->firstOrFail()->id
        );

        $this->patchJson($base.'/audits/'.$audit->json('id').'/items/'.$itemId, [
            'counted_quantity' => 7,
        ])->assertForbidden();

        $this->assertNull(DB::table('warehouse_stock_audit_items')->where('id', $itemId)->value('counted_quantity'));
        $this->assertSame('in_progress', DB::table('warehouse_stock_audits')
            ->where('id', $audit->json('id'))->value('status'));
    }

    public function test_warehouse_creation_requires_inventory_manage_permission(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $managePermission = Permission::query()->where('code', 'inventory.manage')->firstOrFail();
        $fixture['role']->permissions()->detach($managePermission->id);

        $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses', [
                'name' => 'Restricted Warehouse',
                'code' => 'RESTRICTED-01',
            ])
            ->assertForbidden();

        $this->assertSame(2, Warehouse::query()->where('business_id', $fixture['business']->id)->count());
        $this->assertDatabaseMissing('warehouses', [
            'business_id' => $fixture['business']->id,
            'code' => 'RESTRICTED-01',
        ]);
    }

    public function test_warehouse_transfer_creation_requires_inventory_manage_permission(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $managePermission = Permission::query()->where('code', 'inventory.manage')->firstOrFail();
        $fixture['role']->permissions()->detach($managePermission->id);

        $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/transfers', [
                'from_warehouse_id' => $fixture['source']->id,
                'to_warehouse_id' => $fixture['destination']->id,
                'product_id' => $fixture['product']->id,
                'quantity' => 1,
            ])
            ->assertForbidden();

        $this->assertSame(1, WarehouseTransfer::query()->where('business_id', $fixture['business']->id)->count());
    }

    public function test_warehouse_transfer_approval_requires_inventory_approve_permission(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $approvePermission = Permission::query()->where('code', 'inventory.approve')->firstOrFail();
        $fixture['role']->permissions()->detach($approvePermission->id);

        $this->actingAs($fixture['user'])
            ->patchJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/transfers/'.$fixture['transfer']->id.'/review', [
                'decision' => 'approve',
            ])
            ->assertForbidden();

        $this->assertSame('pending', $fixture['transfer']->fresh()->status);
        $this->assertSame(10, (int) WarehouseStock::query()
            ->where('warehouse_id', $fixture['source']->id)->value('quantity'));
        $this->assertSame(0, WarehouseMovement::query()->count());
    }

    public function test_transfer_cannot_be_approved_when_source_stock_is_insufficient(): void
    {
        $fixture = $this->transferFixture(3, 5);

        $this->actingAs($fixture['user'])
            ->patchJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/transfers/'.$fixture['transfer']->id.'/review', [
                'decision' => 'approve',
            ])
            ->assertUnprocessable();

        $this->assertSame('pending', $fixture['transfer']->fresh()->status);
        $this->assertSame(3, (int) WarehouseStock::query()
            ->where('warehouse_id', $fixture['source']->id)->value('quantity'));
        $this->assertSame(0, WarehouseStock::query()
            ->where('warehouse_id', $fixture['destination']->id)->count());
        $this->assertSame(0, WarehouseMovement::query()->count());
    }

    public function test_approved_transfer_moves_stock_once_and_cannot_be_approved_again(): void
    {
        $fixture = $this->transferFixture(10, 4);
        WarehouseStockBatch::query()->create([
            'business_id' => $fixture['business']->id,
            'warehouse_id' => $fixture['source']->id,
            'product_id' => $fixture['product']->id,
            'batch_number' => 'PRODUCT-TRANSFER-LOT',
            'expiry_date' => '2027-09-30',
            'quantity_received' => 10,
            'quantity_remaining' => 10,
            'received_at' => now(),
        ]);
        $url = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses/transfers/'.$fixture['transfer']->id.'/review';

        $this->actingAs($fixture['user'])
            ->patchJson($url, ['decision' => 'approve'])
            ->assertOk()
            ->assertJsonPath('transfer.status', 'approved');
        $this->assertDatabaseHas('warehouse_transfer_events', [
            'warehouse_transfer_id' => $fixture['transfer']->id,
            'actor_id' => $fixture['user']->id,
            'event_type' => 'approved',
            'from_status' => 'pending',
            'to_status' => 'approved',
        ]);

        $this->assertSame(6, (int) WarehouseStock::query()
            ->where('warehouse_id', $fixture['source']->id)->value('quantity'));
        $this->assertSame(4, (int) WarehouseStock::query()
            ->where('warehouse_id', $fixture['destination']->id)->value('quantity'));
        $this->assertSame(6, (int) WarehouseStockBatch::query()
            ->where('warehouse_id', $fixture['source']->id)->where('batch_number', 'PRODUCT-TRANSFER-LOT')->value('quantity_remaining'));
        $this->assertSame(4, (int) WarehouseStockBatch::query()
            ->where('warehouse_id', $fixture['destination']->id)->where('batch_number', 'PRODUCT-TRANSFER-LOT')->value('quantity_remaining'));
        $this->assertSame(2, WarehouseMovement::query()->count());
        $this->assertSame(10, (int) $fixture['product']->fresh()->stock_quantity);

        $this->patchJson($url, ['decision' => 'approve'])->assertUnprocessable();

        $this->assertSame(6, (int) WarehouseStock::query()
            ->where('warehouse_id', $fixture['source']->id)->value('quantity'));
        $this->assertSame(4, (int) WarehouseStock::query()
            ->where('warehouse_id', $fixture['destination']->id)->value('quantity'));
        $this->assertSame(2, WarehouseMovement::query()->count());
    }
    public function test_approved_transfer_can_be_dispatched_and_received_with_photo_proof(): void
    {
        Storage::fake('public');
        $fixture = $this->transferFixture(10, 4);
        $base = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses/transfers/'.$fixture['transfer']->id;

        $this->actingAs($fixture['user'])->patchJson($base.'/review', [
            'decision' => 'approve',
        ])->assertOk()->assertJsonPath('transfer.status', 'approved');

        $this->actingAs($fixture['user'])->postJson($base.'/dispatch', [
            'dispatch_reference' => 'WAYBILL-CH-1001',
            'note' => 'Loaded and sent to destination warehouse.',
        ])->assertOk()->assertJsonPath('transfer.logistics_status', 'in_transit')
            ->assertJsonPath('transfer.dispatch_reference', 'WAYBILL-CH-1001');

        $this->actingAs($fixture['user'])->post($base.'/receive', [
            'proof_photo' => UploadedFile::fake()->image('warehouse-receipt.jpg'),
            'recipient_name' => 'Receiving Clerk',
            'received_quantity' => 4,
            'note' => 'All cartons received and counted.',
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('transfer.logistics_status', 'received')
            ->assertJsonPath('transfer.received_quantity', 4)
            ->assertJsonPath('transfer.recipient_name', 'Receiving Clerk');

        $transfer = $fixture['transfer']->fresh();
        $this->assertNotNull($transfer->proof_photo_path);
        Storage::disk('public')->assertExists($transfer->proof_photo_path);
        $this->assertDatabaseHas('warehouse_transfer_events', [
            'warehouse_transfer_id' => $transfer->id,
            'event_type' => 'dispatched',
            'to_status' => 'in_transit',
        ]);
        $this->assertDatabaseHas('warehouse_transfer_events', [
            'warehouse_transfer_id' => $transfer->id,
            'event_type' => 'received',
            'to_status' => 'received',
        ]);
        $this->postJson($base.'/dispatch')->assertUnprocessable();
    }

    public function test_warehouse_receipt_records_quantity_discrepancy_instead_of_silently_accepting_shortage(): void
    {
        Storage::fake('public');
        $fixture = $this->transferFixture(10, 4);
        $base = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses/transfers/'.$fixture['transfer']->id;
        $this->actingAs($fixture['user'])->patchJson($base.'/review', ['decision' => 'approve'])->assertOk();
        $this->actingAs($fixture['user'])->postJson($base.'/dispatch', [])->assertOk();
        $this->actingAs($fixture['user'])->post($base.'/receive', [
            'proof_photo' => UploadedFile::fake()->image('short-delivery.jpg'),
            'recipient_name' => 'Receiving Clerk',
            'received_quantity' => 3,
        ], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->actingAs($fixture['user'])->post($base.'/receive', [
            'proof_photo' => UploadedFile::fake()->image('short-delivery.jpg'),
            'recipient_name' => 'Receiving Clerk',
            'received_quantity' => 3,
            'discrepancy_note' => 'One unit missing from the sealed carton.',
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('transfer.logistics_status', 'discrepancy')
            ->assertJsonPath('transfer.received_quantity', 3);
    }

    public function test_stock_audit_completion_requires_inventory_approval_permission(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $noApprovalRole = Role::query()->create(['name' => 'Stock Counter', 'code' => 'stock-counter']);
        $noApprovalRole->permissions()->attach(
            Permission::query()->whereIn('code', ['inventory.view', 'inventory.manage'])->pluck('id')
        );
        DB::table('business_members')->where('business_id', $fixture['business']->id)
            ->where('user_id', $fixture['user']->id)->update(['role_id' => $noApprovalRole->id]);
        $base = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses';
        $audit = $this->actingAs($fixture['user'])->postJson($base.'/audits', [
            'warehouse_id' => $fixture['source']->id,
        ])->assertCreated();
        $auditId = $audit->json('id');
        $itemId = $audit->json('items.0.id');
        $this->patchJson($base.'/audits/'.$auditId.'/items/'.$itemId, [
            'counted_quantity' => 10,
        ])->assertOk();

        $this->postJson($base.'/audits/'.$auditId.'/complete')->assertForbidden();
        $this->assertSame('in_progress', $audit->json('status') ?? 'in_progress');
        $this->assertSame(10, (int) WarehouseStock::query()
            ->where('warehouse_id', $fixture['source']->id)->value('quantity'));
        $this->assertSame(0, WarehouseMovement::query()->count());
    }

    public function test_warehouse_movements_pause_during_an_active_stock_audit(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $base = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses';
        $audit = $this->actingAs($fixture['user'])->postJson($base.'/audits', [
            'warehouse_id' => $fixture['source']->id,
        ])->assertCreated();

        $this->postJson($base.'/audits', [
            'warehouse_id' => $fixture['source']->id,
        ])->assertUnprocessable();

        $this->postJson($base.'/'.$fixture['source']->id.'/products/'.$fixture['product']->id.'/movement', [
            'movement_type' => 'receive',
            'quantity' => 2,
            'batch_number' => 'PAUSE-LOT-01',
        ])->assertUnprocessable();

        $this->assertSame(10, (int) WarehouseStock::query()
            ->where('warehouse_id', $fixture['source']->id)->value('quantity'));
        $this->assertSame(0, WarehouseStockBatch::query()->where('batch_number', 'PAUSE-LOT-01')->count());
        $this->assertSame('in_progress', $audit->json('status'));
    }

    public function test_stock_audit_reconciles_count_and_records_adjustment(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $zeroStockProduct = Product::query()->create([
            'business_id' => $fixture['business']->id,
            'name' => 'Zero Stock Product',
            'slug' => 'zero-stock-product',
            'currency_code' => 'USD',
            'price' => 5,
            'stock_quantity' => 0,
            'status' => 'active',
        ]);
        $base = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses';
        $response = $this->actingAs($fixture['user'])->postJson($base.'/audits', [
            'warehouse_id' => $fixture['source']->id,
            'reference' => 'COUNT-01',
        ])->assertCreated()->assertJsonPath('status', 'in_progress');

        $auditId = $response->json('id');
        $this->assertCount(2, $response->json('items'));
        $this->assertSame(0, (int) collect($response->json('items'))
            ->firstWhere('product_id', $zeroStockProduct->id)['system_quantity']);
        $itemId = collect($response->json('items'))->firstWhere('product_id', $fixture['product']->id)['id'];
        $zeroStockItemId = collect($response->json('items'))->firstWhere('product_id', $zeroStockProduct->id)['id'];
        $this->patchJson($base.'/audits/'.$auditId.'/items/'.$itemId, [
            'counted_quantity' => 7,
        ])->assertOk()->assertJsonPath('item.counted_quantity', 7);
        $this->patchJson($base.'/audits/'.$auditId.'/items/'.$zeroStockItemId, [
            'counted_quantity' => 0,
        ])->assertOk()->assertJsonPath('item.counted_quantity', 0);

        $this->postJson($base.'/audits/'.$auditId.'/complete')
            ->assertOk()->assertJsonPath('audit.status', 'completed');

        $this->assertSame(7, (int) WarehouseStock::query()
            ->where('warehouse_id', $fixture['source']->id)->value('quantity'));
        $this->assertSame(7, (int) $fixture['product']->fresh()->stock_quantity);
        $this->assertDatabaseHas('warehouse_movements', [
            'warehouse_id' => $fixture['source']->id,
            'product_id' => $fixture['product']->id,
            'movement_type' => 'audit_adjustment',
            'quantity_change' => -3,
            'quantity_before' => 10,
            'quantity_after' => 7,
        ]);
    }

    public function test_warehouse_receiving_tracks_batches_and_dispatches_by_earliest_expiry(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $base = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses/'.$fixture['source']->id.'/products/'.$fixture['product']->id.'/movement';
        $this->actingAs($fixture['user'])->postJson($base, [
            'movement_type' => 'receive',
            'quantity' => 3,
            'batch_number' => 'LOT-LATE',
            'expiry_date' => '2027-12-31',
        ])->assertOk();
        $this->postJson($base, [
            'movement_type' => 'receive',
            'quantity' => 4,
            'batch_number' => 'LOT-EARLY',
            'expiry_date' => '2027-06-30',
        ])->assertOk();
        $this->postJson($base, [
            'movement_type' => 'dispatch',
            'quantity' => 5,
        ])->assertOk()->assertJsonPath('batch_allocations.0.batch_number', 'LOT-EARLY')
            ->assertJsonPath('batch_allocations.0.quantity', 4)
            ->assertJsonPath('batch_allocations.1.batch_number', 'LOT-LATE')
            ->assertJsonPath('batch_allocations.1.quantity', 1);

        $this->assertSame(2, (int) WarehouseStockBatch::query()->where('batch_number', 'LOT-LATE')->value('quantity_remaining'));
        $this->assertSame(0, (int) WarehouseStockBatch::query()->where('batch_number', 'LOT-EARLY')->value('quantity_remaining'));
        $this->assertSame(12, (int) WarehouseStock::query()
            ->where('warehouse_id', $fixture['source']->id)->value('quantity'));
    }

    public function test_variant_warehouse_receiving_and_dispatch_update_variant_and_product_totals(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $variant = $fixture['product']->variants()->create([
            'name' => 'Blue / Large',
            'sku' => 'WAREHOUSE-BLUE-L',
            'attributes' => ['Color' => 'Blue', 'Size' => 'L'],
            'stock_quantity' => 5,
            'is_active' => true,
        ]);
        $fixture['product']->update(['stock_quantity' => 5]);
        $url = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses/'.$fixture['source']->id
            .'/products/'.$fixture['product']->id.'/variants/'.$variant->id.'/movement';

        $this->actingAs($fixture['user'])->postJson($url, [
            'movement_type' => 'receive',
            'quantity' => 3,
            'batch_number' => 'VAR-PO-01',
            'expiry_date' => '2027-12-31',
            'reference' => 'PO-VAR-01',
        ])->assertOk()
            ->assertJsonPath('warehouse_variant_stock.quantity', 3)
            ->assertJsonPath('variant.stock_quantity', 8)
            ->assertJsonPath('product.stock_quantity', 8);

        $this->postJson($url, [
            'movement_type' => 'dispatch',
            'quantity' => 2,
            'reference' => 'SO-VAR-01',
        ])->assertOk()
            ->assertJsonPath('warehouse_variant_stock.quantity', 1)
            ->assertJsonPath('variant.stock_quantity', 6)
            ->assertJsonPath('product.stock_quantity', 6);

        $this->assertDatabaseHas('warehouse_movements', [
            'product_id' => $fixture['product']->id,
            'product_variant_id' => $variant->id,
            'movement_type' => 'dispatch',
            'quantity_change' => -2,
        ]);
    }

    public function test_variant_warehouse_transfer_moves_variant_stock_without_changing_total_stock(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $variant = $fixture['product']->variants()->create([
            'name' => 'Black / Medium',
            'sku' => 'WAREHOUSE-BLACK-M',
            'attributes' => ['Color' => 'Black', 'Size' => 'M'],
            'stock_quantity' => 8,
            'is_active' => true,
        ]);
        $fixture['product']->update(['stock_quantity' => 8]);
        WarehouseVariantStock::query()->create([
            'warehouse_id' => $fixture['source']->id,
            'product_id' => $fixture['product']->id,
            'product_variant_id' => $variant->id,
            'quantity' => 8,
        ]);
        WarehouseStockBatch::query()->create([
            'business_id' => $fixture['business']->id,
            'warehouse_id' => $fixture['source']->id,
            'product_id' => $fixture['product']->id,
            'product_variant_id' => $variant->id,
            'batch_number' => 'VAR-TRANSFER-LOT',
            'expiry_date' => '2027-11-30',
            'quantity_received' => 8,
            'quantity_remaining' => 8,
            'received_at' => now(),
        ]);
        $base = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses';
        $created = $this->actingAs($fixture['user'])->postJson($base.'/transfers', [
            'from_warehouse_id' => $fixture['source']->id,
            'to_warehouse_id' => $fixture['destination']->id,
            'product_id' => $fixture['product']->id,
            'product_variant_id' => $variant->id,
            'quantity' => 3,
            'reference' => 'VAR-TRANSFER-01',
        ])->assertCreated()->assertJsonPath('product_variant_id', $variant->id);

        $this->patchJson($base.'/transfers/'.$created->json('id').'/review', [
            'decision' => 'approve',
        ])->assertOk()->assertJsonPath('transfer.status', 'approved');

        $this->assertSame(5, (int) WarehouseVariantStock::query()
            ->where('warehouse_id', $fixture['source']->id)
            ->where('product_variant_id', $variant->id)->value('quantity'));
        $this->assertSame(3, (int) WarehouseVariantStock::query()
            ->where('warehouse_id', $fixture['destination']->id)
            ->where('product_variant_id', $variant->id)->value('quantity'));
        $this->assertSame(5, (int) WarehouseStockBatch::query()
            ->where('warehouse_id', $fixture['source']->id)->where('batch_number', 'VAR-TRANSFER-LOT')->value('quantity_remaining'));
        $this->assertSame(3, (int) WarehouseStockBatch::query()
            ->where('warehouse_id', $fixture['destination']->id)->where('batch_number', 'VAR-TRANSFER-LOT')->value('quantity_remaining'));
        $this->assertSame(8, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(8, (int) $fixture['product']->fresh()->stock_quantity);
        $this->assertSame(2, WarehouseMovement::query()->where('product_variant_id', $variant->id)->count());
    }

    public function test_variant_batches_dispatch_by_earliest_expiry_first(): void
    {
        $fixture = $this->transferFixture(4, 1);
        $variant = $fixture['product']->variants()->create([
            'name' => 'Green / Small',
            'sku' => 'BATCH-GREEN-S',
            'attributes' => ['Color' => 'Green', 'Size' => 'S'],
            'stock_quantity' => 4,
            'is_active' => true,
        ]);
        $fixture['product']->update(['stock_quantity' => 4]);
        WarehouseVariantStock::query()->create([
            'warehouse_id' => $fixture['source']->id,
            'product_id' => $fixture['product']->id,
            'product_variant_id' => $variant->id,
            'quantity' => 4,
        ]);
        $url = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses/'.$fixture['source']->id
            .'/products/'.$fixture['product']->id.'/variants/'.$variant->id.'/movement';

        $this->actingAs($fixture['user'])->postJson($url, [
            'movement_type' => 'receive',
            'quantity' => 2,
            'batch_number' => 'VAR-LOT-LATE',
            'expiry_date' => '2027-12-31',
        ])->assertOk()->assertJsonPath('batches.0.batch_number', 'VAR-LOT-LATE');

        $this->postJson($url, [
            'movement_type' => 'receive',
            'quantity' => 3,
            'batch_number' => 'VAR-LOT-EARLY',
            'expiry_date' => '2027-06-30',
        ])->assertOk();

        $this->postJson($url, [
            'movement_type' => 'dispatch',
            'quantity' => 4,
        ])->assertOk()
            ->assertJsonPath('batch_allocations.0.batch_number', 'VAR-LOT-EARLY')
            ->assertJsonPath('batch_allocations.0.quantity', 3)
            ->assertJsonPath('batch_allocations.1.batch_number', 'VAR-LOT-LATE')
            ->assertJsonPath('batch_allocations.1.quantity', 1);

        $this->assertSame(1, (int) WarehouseStockBatch::query()->where('batch_number', 'VAR-LOT-LATE')->value('quantity_remaining'));
        $this->assertSame(0, (int) WarehouseStockBatch::query()->where('batch_number', 'VAR-LOT-EARLY')->value('quantity_remaining'));
        $this->assertSame(5, (int) WarehouseVariantStock::query()
            ->where('warehouse_id', $fixture['source']->id)->where('product_variant_id', $variant->id)->value('quantity'));
        $this->assertSame(5, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(5, (int) $fixture['product']->fresh()->stock_quantity);
    }

    public function test_stock_audit_counts_and_reconciles_variant_inventory(): void
    {
        $fixture = $this->transferFixture(8, 1);
        $variant = $fixture['product']->variants()->create([
            'name' => 'White / XL',
            'sku' => 'AUDIT-WHITE-XL',
            'attributes' => ['Color' => 'White', 'Size' => 'XL'],
            'stock_quantity' => 8,
            'is_active' => true,
        ]);
        $fixture['product']->update(['stock_quantity' => 8]);
        WarehouseVariantStock::query()->create([
            'warehouse_id' => $fixture['source']->id,
            'product_id' => $fixture['product']->id,
            'product_variant_id' => $variant->id,
            'quantity' => 8,
        ]);
        $base = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses';
        $audit = $this->actingAs($fixture['user'])->postJson($base.'/audits', [
            'warehouse_id' => $fixture['source']->id,
            'reference' => 'VAR-COUNT-01',
        ])->assertCreated()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.product_variant_id', $variant->id)
            ->assertJsonPath('items.0.variant.name', 'White / XL')
            ->assertJsonPath('items.0.system_quantity', 8);

        $this->patchJson($base.'/audits/'.$audit->json('id').'/items/'.$audit->json('items.0.id'), [
            'counted_quantity' => 6,
        ])->assertOk()->assertJsonPath('item.counted_quantity', 6);

        $this->postJson($base.'/audits/'.$audit->json('id').'/complete')
            ->assertOk()->assertJsonPath('audit.status', 'completed');

        $this->assertSame(6, (int) WarehouseVariantStock::query()
            ->where('warehouse_id', $fixture['source']->id)->where('product_variant_id', $variant->id)->value('quantity'));
        $this->assertSame(6, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(6, (int) $fixture['product']->fresh()->stock_quantity);
        $this->assertDatabaseHas('warehouse_movements', [
            'product_id' => $fixture['product']->id,
            'product_variant_id' => $variant->id,
            'movement_type' => 'audit_adjustment',
            'quantity_change' => -2,
            'quantity_before' => 8,
            'quantity_after' => 6,
        ]);
    }

    public function test_movement_report_filters_by_warehouse_and_type_with_pagination(): void
    {
        $fixture = $this->transferFixture(10, 2);
        WarehouseMovement::query()->create([
            'business_id' => $fixture['business']->id,
            'warehouse_id' => $fixture['source']->id,
            'product_id' => $fixture['product']->id,
            'user_id' => $fixture['user']->id,
            'movement_type' => 'receive',
            'quantity_change' => 10,
            'quantity_before' => 0,
            'quantity_after' => 10,
            'reference' => 'PO-100',
        ]);
        WarehouseMovement::query()->create([
            'business_id' => $fixture['business']->id,
            'warehouse_id' => $fixture['source']->id,
            'product_id' => $fixture['product']->id,
            'user_id' => $fixture['user']->id,
            'movement_type' => 'dispatch',
            'quantity_change' => -1,
            'quantity_before' => 10,
            'quantity_after' => 9,
            'reference' => 'SO-200',
        ]);

        $this->actingAs($fixture['user'])
            ->getJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/movements?movement_type=receive&warehouse_id='.$fixture['source']->id.'&per_page=1')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.movement_type', 'receive')
            ->assertJsonPath('data.0.reference', 'PO-100');
    }

    public function test_variant_warehouse_movement_requires_inventory_manage_permission(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $variant = $fixture['product']->variants()->create([
            'name' => 'Restricted / Blue',
            'sku' => 'RESTRICTED-WAREHOUSE-BLUE',
            'attributes' => ['Color' => 'Blue'],
            'stock_quantity' => 4,
            'is_active' => true,
        ]);
        $fixture['role']->permissions()->detach(
            Permission::query()->where('code', 'inventory.manage')->firstOrFail()->id
        );
        $url = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses/'.$fixture['source']->id
            .'/products/'.$fixture['product']->id.'/variants/'.$variant->id.'/movement';

        $this->actingAs($fixture['user'])->postJson($url, [
            'movement_type' => 'receive',
            'quantity' => 2,
            'batch_number' => 'RESTRICTED-VARIANT-LOT',
        ])->assertForbidden();

        $this->assertSame(4, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(0, WarehouseVariantStock::query()
            ->where('product_variant_id', $variant->id)->count());
        $this->assertSame(0, WarehouseMovement::query()->count());
        $this->assertSame(0, WarehouseStockBatch::query()
            ->where('batch_number', 'RESTRICTED-VARIANT-LOT')->count());
    }

    public function test_product_warehouse_movement_requires_inventory_manage_permission(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $fixture['role']->permissions()->detach(
            Permission::query()->where('code', 'inventory.manage')->firstOrFail()->id
        );
        $url = '/api/v1/businesses/'.$fixture['business']->id.'/warehouses/'.$fixture['source']->id
            .'/products/'.$fixture['product']->id.'/movement';

        $this->actingAs($fixture['user'])->postJson($url, [
            'movement_type' => 'receive',
            'quantity' => 3,
            'batch_number' => 'RESTRICTED-MOVEMENT-01',
        ])->assertForbidden();

        $this->assertSame(10, (int) WarehouseStock::query()
            ->where('warehouse_id', $fixture['source']->id)
            ->where('product_id', $fixture['product']->id)
            ->value('quantity'));
        $this->assertSame(0, WarehouseMovement::query()->count());
        $this->assertSame(0, WarehouseStockBatch::query()
            ->where('batch_number', 'RESTRICTED-MOVEMENT-01')->count());
    }

    public function test_batch_putaway_requires_inventory_manage_permission(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $batch = WarehouseStockBatch::query()->create([
            'business_id' => $fixture['business']->id,
            'warehouse_id' => $fixture['source']->id,
            'product_id' => $fixture['product']->id,
            'batch_number' => 'PUTAWAY-PERMISSION-01',
            'quantity_received' => 5,
            'quantity_remaining' => 5,
            'received_at' => now(),
        ]);
        $locationResponse = $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/locations', [
                'warehouse_id' => $fixture['source']->id,
                'code' => 'PERMISSION-BIN-01',
                'capacity_units' => 10,
            ])->assertCreated();
        $locationId = (int) $locationResponse->json('location.id');
        $fixture['role']->permissions()->detach(
            Permission::query()->where('code', 'inventory.manage')->firstOrFail()->id
        );

        $this->postJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/'.$fixture['source']->id.'/batches/'.$batch->id.'/putaway', [
            'warehouse_location_id' => $locationId,
        ])->assertForbidden();

        $this->assertNull($batch->fresh()->warehouse_location_id);
    }

    public function test_warehouse_manager_can_create_bin_and_put_away_received_batch_with_capacity_guard(): void
    {
        $fixture = $this->transferFixture(10, 2);
        $batch = WarehouseStockBatch::query()->create([
            'business_id' => $fixture['business']->id,
            'warehouse_id' => $fixture['source']->id,
            'product_id' => $fixture['product']->id,
            'batch_number' => 'PUTAWAY-LOT-01',
            'quantity_received' => 10,
            'quantity_remaining' => 8,
            'received_at' => now(),
        ]);

        $locationResponse = $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/locations', [
                'warehouse_id' => $fixture['source']->id,
                'code' => 'A-01-R1-B01',
                'zone' => 'A',
                'aisle' => '01',
                'rack' => 'R1',
                'bin' => 'B01',
                'capacity_units' => 5,
            ])->assertCreated();
        $locationId = (int) $locationResponse->json('location.id');

        $this->postJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/'.$fixture['source']->id.'/batches/'.$batch->id.'/putaway', [
            'warehouse_location_id' => $locationId,
        ])->assertUnprocessable();

        $this->assertNull($batch->fresh()->warehouse_location_id);

        $locationResponse = $this->postJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/locations', [
            'warehouse_id' => $fixture['source']->id,
            'code' => 'A-01-R1-B02',
            'capacity_units' => 12,
        ])->assertCreated();
        $secondLocationId = (int) $locationResponse->json('location.id');

        $this->postJson('/api/v1/businesses/'.$fixture['business']->id.'/warehouses/'.$fixture['source']->id.'/batches/'.$batch->id.'/putaway', [
            'warehouse_location_id' => $secondLocationId,
        ])->assertOk()->assertJsonPath('batch.warehouse_location_id', $secondLocationId);

        $this->assertDatabaseHas('warehouse_stock_batches', [
            'id' => $batch->id,
            'warehouse_location_id' => $secondLocationId,
            'quantity_remaining' => 8,
        ]);
        $this->assertSame(10, (int) $fixture['product']->fresh()->stock_quantity);
        $this->assertSame(10, (int) WarehouseStock::query()->where('warehouse_id', $fixture['source']->id)->value('quantity'));
    }

}
