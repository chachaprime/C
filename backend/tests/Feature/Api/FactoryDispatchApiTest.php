<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\FactoryDispatch;
use App\Models\FactoryProductionBatch;
use App\Models\FactoryQualityCertificate;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductionWorkOrder;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseMovement;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FactoryDispatchApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_dispatch_allocates_stock_and_tracks_delivery_in_order(): void
    {
        $user = User::factory()->create();
        $role = Role::query()->create(['name' => 'Factory dispatch', 'code' => 'factory-dispatch']);
        $business = Business::query()->create([
            'name' => 'Dispatch Factory', 'slug' => 'dispatch-factory', 'business_type' => 'factory',
            'status' => 'active', 'created_by' => $user->id,
        ]);
        $business->members()->attach($user->id, ['role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);
        $permissions = collect([
            ['name' => 'View inventory', 'code' => 'inventory.view'],
            ['name' => 'Manage inventory', 'code' => 'inventory.manage'],
        ])->map(fn (array $p) => Permission::query()->create([...$p, 'module' => 'inventory']));
        $role->permissions()->attach($permissions->pluck('id'));

        $product = Product::query()->create([
            'business_id' => $business->id, 'name' => 'Dining Chair', 'slug' => 'dispatch-chair',
            'sku' => 'CHAIR-DSP', 'currency_code' => 'CNY', 'price' => 120,
            'stock_quantity' => 10, 'minimum_order_quantity' => 1, 'status' => 'active',
        ]);
        $order = ProductionWorkOrder::query()->create([
            'business_id' => $business->id, 'product_id' => $product->id,
            'work_order_number' => 'WO-DSP-001', 'planned_quantity' => 10,
            'completed_quantity' => 10, 'status' => 'completed', 'quality_status' => 'passed',
        ]);
        $batch = FactoryProductionBatch::query()->create([
            'business_id' => $business->id, 'work_order_id' => $order->id,
            'batch_code' => 'BATCH-DSP-001', 'quantity' => 10,
            'manufactured_at' => today(), 'status' => 'released',
            'material_traceability' => [], 'created_by' => $user->id,
        ]);
        FactoryQualityCertificate::query()->create([
            'business_id' => $business->id, 'batch_id' => $batch->id,
            'certificate_number' => 'QC-DSP-001', 'issued_by' => $user->id,
            'issued_at' => today(), 'inspection_result' => 'passed', 'inspection_summary' => [],
        ]);
        $warehouse = Warehouse::query()->create([
            'business_id' => $business->id, 'name' => 'Finished Goods', 'code' => 'FG-DSP', 'is_active' => true,
        ]);
        WarehouseStock::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity' => 10]);
        WarehouseStockBatch::query()->create([
            'business_id' => $business->id, 'warehouse_id' => $warehouse->id, 'product_id' => $product->id,
            'batch_number' => 'PROD-DSP-001', 'quantity_received' => 10,
            'quantity_remaining' => 10, 'received_at' => now(),
        ]);

        $base = '/api/v1/businesses/'.$business->id.'/production/dispatches';
        $this->actingAs($user)->postJson($base, [
            'batch_id' => $batch->id, 'warehouse_id' => $warehouse->id,
            'dispatch_number' => 'DSP-0001', 'quantity' => 6,
            'carrier' => 'CHACHA Logistics', 'tracking_number' => 'TRK-0001',
            'destination_name' => 'Retail Partner', 'destination_address' => 'No. 88, Yiwu',
            'destination_country' => 'China',
        ])->assertCreated()->assertJsonPath('status', 'packed');

        $dispatch = FactoryDispatch::query()->firstOrFail();
        $this->assertSame(4, (int) $product->fresh()->stock_quantity);
        $this->assertSame(4, (int) WarehouseStock::query()->where('warehouse_id', $warehouse->id)->value('quantity'));
        $this->assertSame(4, (int) WarehouseStockBatch::query()->value('quantity_remaining'));
        $this->assertSame(1, WarehouseMovement::query()->where('reference', 'DSP-0001')->count());

        $this->patchJson($base.'/'.$dispatch->id.'/status', ['status' => 'in_transit'])->assertUnprocessable();
        $this->patchJson($base.'/'.$dispatch->id.'/status', ['status' => 'shipped', 'location' => 'Yiwu warehouse'])->assertOk()->assertJsonPath('status', 'shipped');
        $this->patchJson($base.'/'.$dispatch->id.'/status', ['status' => 'in_transit', 'location' => 'Transit hub'])->assertOk()->assertJsonPath('status', 'in_transit');
        $this->patchJson($base.'/'.$dispatch->id.'/status', ['status' => 'delivered', 'location' => 'Buyer warehouse'])->assertOk()->assertJsonPath('status', 'delivered');

        $this->assertNotEmpty($dispatch->fresh()->public_tracking_code);
        $this->getJson('/api/v1/public/shipments/'.$dispatch->fresh()->public_tracking_code)->assertOk()
            ->assertJsonPath('dispatch_number', 'DSP-0001')
            ->assertJsonPath('status', 'delivered')
            ->assertJsonPath('events.3.status', 'delivered')
            ->assertJsonPath('events.3.location', 'Buyer warehouse')
            ->assertJsonMissingPath('destination_address')
            ->assertJsonMissingPath('destination_name');

        $this->assertSame(4, (int) $product->fresh()->stock_quantity);
        $this->assertSame(4, (int) WarehouseStock::query()->where('warehouse_id', $warehouse->id)->value('quantity'));
        $this->assertSame(6, (int) FactoryDispatch::query()->where('batch_id', $batch->id)->sum('quantity'));
        $this->assertDatabaseCount('factory_dispatch_events', 4);
        $this->getJson($base)->assertOk()
            ->assertJsonPath('summary.delivered', 1)
            ->assertJsonPath('dispatches.data.0.tracking_number', 'TRK-0001');

        $this->getJson($base.'/'.$dispatch->id)->assertOk()
            ->assertJsonPath('dispatch_number', 'DSP-0001')
            ->assertJsonPath('batch.certificate.certificate_number', 'QC-DSP-001');
        $exportBase = '/api/v1/businesses/'.$business->id.'/production/export-documents';
        $invoice = [
            'dispatch_id' => $dispatch->id, 'invoice_number' => 'CI-0001', 'invoice_date' => today()->toDateString(),
            'seller_name' => 'Dispatch Factory Ltd', 'seller_address' => 'Yiwu, Zhejiang, China',
            'buyer_name' => 'Retail Partner', 'buyer_address' => 'No. 88, Yiwu',
            'origin_country' => 'China', 'destination_country' => 'China', 'incoterm' => 'FOB',
            'currency_code' => 'USD', 'hs_code' => '9403.20', 'country_of_origin' => 'China',
            'unit_of_measure' => 'pcs', 'quantity' => 6, 'unit_value' => 25,
            'freight_amount' => 30, 'insurance_amount' => 5, 'other_charges' => 2,
        ];
        $this->postJson($exportBase, [...$invoice, 'quantity' => 7])->assertUnprocessable();
        $this->postJson($exportBase, $invoice)->assertCreated()
            ->assertJsonPath('invoice_number', 'CI-0001')
            ->assertJsonPath('subtotal', '150.00')
            ->assertJsonPath('grand_total', '187.00')
            ->assertJsonPath('item.hs_code', '9403.20');
        $this->postJson($exportBase, $invoice)->assertUnprocessable();
        $this->getJson($exportBase)->assertOk()
            ->assertJsonPath('data.0.invoice_number', 'CI-0001');
        $this->getJson($exportBase.'/1')->assertOk()
            ->assertJsonPath('item.product_name', 'Dining Chair')
            ->assertJsonPath('item.hs_code', '9403.20');

        $originBase = $exportBase.'/1/certificate-of-origin';
        $origin = [
            'certificate_reference' => 'COO-001', 'declaration_date' => today()->toDateString(),
            'exporter_name' => 'Dispatch Factory Ltd', 'exporter_address' => 'Yiwu, Zhejiang, China',
            'consignee_name' => 'Retail Partner', 'consignee_address' => 'No. 88, Yiwu',
            'origin_country' => 'China', 'destination_country' => 'China',
            'origin_criterion' => 'Manufactured in China', 'issuing_authority' => 'Local Chamber',
        ];
        $this->postJson($originBase, $origin)->assertCreated()
            ->assertJsonPath('status', 'prepared')
            ->assertJsonPath('certificate_reference', 'COO-001');
        $this->postJson($originBase, $origin)->assertUnprocessable();
        $this->getJson($exportBase.'/1')->assertOk()
            ->assertJsonPath('certificate_of_origin.status', 'prepared')
            ->assertJsonPath('certificate_of_origin.certificate_reference', 'COO-001');

        $clearanceBase = '/api/v1/businesses/'.$business->id.'/production/export-clearance';
        $clearance = $this->postJson($clearanceBase, [
            'export_document_id' => 1,
            'customs_office' => 'Ningbo Customs',
            'broker_name' => 'CHACHA Customs Agent',
            'inspection_required' => true,
            'inspection_date' => today()->addDay()->toDateString(),
        ])->assertCreated()->assertJsonPath('status', 'draft')->json();
        $this->postJson($clearanceBase, ['export_document_id' => 1])->assertUnprocessable();
        $this->patchJson($clearanceBase.'/'.$clearance['id'].'/status', [
            'status' => 'submitted',
        ])->assertUnprocessable();
        $this->patchJson($clearanceBase.'/'.$clearance['id'].'/status', [
            'status' => 'submitted',
            'declaration_number' => 'CN-DECL-2026-001',
            'submission_date' => today()->toDateString(),
            'location' => 'Ningbo',
        ])->assertOk()->assertJsonPath('status', 'submitted');
        $this->patchJson($clearanceBase.'/'.$clearance['id'].'/status', [
            'status' => 'under_review', 'location' => 'Ningbo Customs',
        ])->assertOk()->assertJsonPath('status', 'under_review');
        $this->patchJson($clearanceBase.'/'.$clearance['id'].'/status', [
            'status' => 'cleared', 'location' => 'Ningbo Customs',
        ])->assertOk()->assertJsonPath('status', 'cleared');
        $this->assertDatabaseHas('factory_export_clearance_records', [
            'id' => $clearance['id'], 'status' => 'cleared',
            'declaration_number' => 'CN-DECL-2026-001',
        ]);
        $this->assertDatabaseCount('factory_export_clearance_events', 4);
        $this->getJson($clearanceBase)->assertOk()
            ->assertJsonPath('data.0.status', 'cleared')
            ->assertJsonPath('data.0.export_document.invoice_number', 'CI-0001');

        $shippingBase = '/api/v1/businesses/'.$business->id.'/production/shipping-instructions';
        $shippingPayload = [
            'dispatch_id' => $dispatch->id, 'export_document_id' => 1,
            'booking_reference' => 'BOOK-001', 'shipping_line' => 'CHACHA Ocean',
            'vessel_name' => 'Ocean Star', 'voyage_number' => 'OS-26',
            'port_of_loading' => 'Ningbo', 'port_of_discharge' => 'Jebel Ali',
            'container_number' => 'MSCU1234567', 'container_type' => '40HC',
            'seal_number' => 'SEAL-001', 'package_count' => 6,
            'gross_weight_kg' => 620, 'net_weight_kg' => 580, 'measurement_cbm' => 12.5,
            'cargo_description' => 'Dining chairs', 'shipping_marks' => 'CHACHA / CI-0001',
            'shipper_name' => 'Dispatch Factory Ltd', 'shipper_address' => 'Yiwu, China',
            'consignee_name' => 'Retail Partner', 'consignee_address' => 'Dubai, UAE',
            'notify_party' => 'Retail Partner Logistics',
            'cargo_ready_date' => today()->toDateString(), 'etd' => today()->addDays(2)->toDateString(),
            'eta' => today()->addDays(15)->toDateString(), 'special_handling' => 'Keep dry',
        ];
        $this->postJson($shippingBase, [...$shippingPayload, 'net_weight_kg' => 700])->assertUnprocessable();
        $this->postJson($shippingBase, $shippingPayload)->assertCreated()
            ->assertJsonPath('booking_reference', 'BOOK-001')
            ->assertJsonPath('port_of_discharge', 'Jebel Ali');
        $this->postJson($shippingBase, $shippingPayload)->assertUnprocessable();
        $this->getJson($shippingBase)->assertOk()
            ->assertJsonPath('data.0.booking_reference', 'BOOK-001');
        $this->getJson('/api/v1/businesses/'.$business->id.'/production/export-operations')->assertOk()
            ->assertJsonPath('clearance_records.data.0.status', 'cleared')
            ->assertJsonPath('shipping_instructions.data.0.booking_reference', 'BOOK-001');

        $verificationBase = '/api/v1/businesses/'.$business->id.'/production/export-document-verifications';
        $verification = $this->postJson($verificationBase, [
            'export_document_id' => 1,
            'document_type' => 'bill_of_lading',
            'reference_number' => 'BL-2026-001',
            'notes' => 'Carrier copy received for internal review.',
        ])->assertCreated()->assertJsonPath('status', 'pending')->json();
        $this->postJson($verificationBase, [
            'export_document_id' => 1,
            'document_type' => 'bill_of_lading',
        ])->assertUnprocessable();
        $this->patchJson($verificationBase.'/'.$verification['id'].'/status', [
            'status' => 'verified',
            'notes' => 'Invoice, consignee and shipment details cross-checked.',
        ])->assertOk()->assertJsonPath('status', 'verified');
        $this->getJson('/api/v1/businesses/'.$business->id.'/production/export-operations')->assertOk()
            ->assertJsonPath('document_verifications.data.0.document_type', 'bill_of_lading')
            ->assertJsonPath('document_verifications.data.0.status', 'verified');
        $this->assertDatabaseHas('factory_export_document_verifications', [
            'id' => $verification['id'],
            'export_document_id' => 1,
            'document_type' => 'bill_of_lading',
            'status' => 'verified',
        ]);

        $freightBase = '/api/v1/businesses/'.$business->id.'/production/freight-costs';
        $freight = $this->postJson($freightBase, [
            'dispatch_id' => $dispatch->id,
            'export_document_id' => 1,
            'charge_type' => 'ocean_freight',
            'vendor_name' => 'CHACHA Ocean Carrier',
            'reference_number' => 'FRT-INV-001',
            'invoice_date' => today()->toDateString(),
            'due_date' => today()->addDays(14)->toDateString(),
            'currency_code' => 'USD',
            'amount' => 1250,
            'paid_amount' => 250,
            'notes' => 'Ocean freight for dispatch.',
        ])->assertCreated()->assertJsonPath('payment_status', 'partially_paid')->json();
        $this->postJson($freightBase, [
            'dispatch_id' => $dispatch->id,
            'charge_type' => 'customs_clearance',
            'reference_number' => 'FRT-INV-001',
            'currency_code' => 'USD',
            'amount' => 100,
        ])->assertUnprocessable();
        $this->patchJson($freightBase.'/'.$freight['id'].'/payment', [
            'paid_amount' => 1300,
        ])->assertUnprocessable();
        $this->patchJson($freightBase.'/'.$freight['id'].'/payment', [
            'paid_amount' => 750,
        ])->assertOk()->assertJsonPath('payment_status', 'partially_paid');
        $this->patchJson($freightBase.'/'.$freight['id'].'/payment', [
            'paid_amount' => 1250,
        ])->assertOk()->assertJsonPath('payment_status', 'paid');
        $this->patchJson($freightBase.'/'.$freight['id'].'/payment', [
            'paid_amount' => 1000,
        ])->assertUnprocessable();
        $this->postJson($freightBase, [
            'dispatch_id' => $dispatch->id,
            'charge_type' => 'destination_handling',
            'currency_code' => 'CNY',
            'amount' => 500,
        ])->assertCreated()->assertJsonPath('payment_status', 'unpaid');
        $this->getJson($freightBase)->assertOk()
            ->assertJsonPath('totals_by_currency.0.currency_code', 'CNY')
            ->assertJsonPath('totals_by_currency.1.currency_code', 'USD')
            ->assertJsonPath('totals_by_currency.1.total_amount', '1250.00')
            ->assertJsonPath('totals_by_currency.1.total_paid', '1250.00')
            ->assertJsonPath('totals_by_currency.1.outstanding', '0.00');

        $this->getJson($base.'/analytics')->assertOk()
            ->assertJsonPath('summary.dispatches', 1)
            ->assertJsonPath('summary.units_dispatched', 6)
            ->assertJsonPath('summary.delivery_completion_rate', 100)
            ->assertJsonPath('carriers.0.carrier', 'CHACHA Logistics')
            ->assertJsonPath('destination_countries.0.country', 'China');
    }
}