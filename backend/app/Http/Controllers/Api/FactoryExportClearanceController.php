<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\FactoryExportClearanceEvent;
use App\Models\FactoryExportClearanceRecord;
use App\Models\FactoryExportDocument;
use App\Models\FactoryDispatch;
use App\Models\FactoryShippingInstruction;
use App\Models\FactoryExportDocumentVerification;
use App\Models\FactoryFreightCost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FactoryExportClearanceController extends Controller
{
    public function index(Business $business): JsonResponse
    {
        $records = FactoryExportClearanceRecord::query()
            ->where('business_id', $business->id)
            ->with(['exportDocument:id,invoice_number,dispatch_id,destination_country', 'events'])
            ->latest()->paginate(30);

        return response()->json($records);
    }

    public function store(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'export_document_id' => ['required', 'integer', Rule::exists('factory_export_documents', 'id')->where('business_id', $business->id)],
            'declaration_number' => ['nullable', 'string', 'max:120'],
            'customs_office' => ['required', 'string', 'max:180'],
            'broker_name' => ['nullable', 'string', 'max:180'],
            'submission_date' => ['nullable', 'date'],
            'inspection_required' => ['sometimes', 'boolean'],
            'inspection_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $record = DB::transaction(function () use ($request, $business, $data): FactoryExportClearanceRecord {
            $document = FactoryExportDocument::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($data['export_document_id']);
            abort_if(FactoryExportClearanceRecord::query()->where('export_document_id', $document->id)->exists(), 422, 'A customs clearance record already exists for this export invoice.');

            $record = FactoryExportClearanceRecord::query()->create([
                ...$data,
                'business_id' => $business->id,
                'status' => 'draft',
                'created_by' => $request->user()->id,
            ]);

            FactoryExportClearanceEvent::query()->create([
                'clearance_record_id' => $record->id,
                'business_id' => $business->id,
                'recorded_by' => $request->user()->id,
                'to_status' => 'draft',
                'notes' => 'Clearance record created.',
                'occurred_at' => now(),
            ]);

            return $record->load('events');
        }, attempts: 3);

        return response()->json($record, 201);
    }

    public function updateStatus(Request $request, Business $business, FactoryExportClearanceRecord $record): JsonResponse
    {
        abort_unless((int) $record->business_id === (int) $business->id, 404);

        $data = $request->validate([
            'status' => ['required', Rule::in(['submitted', 'under_review', 'held', 'cleared', 'rejected'])],
            'declaration_number' => ['nullable', 'string', 'max:120'],
            'customs_office' => ['nullable', 'string', 'max:180'],
            'broker_name' => ['nullable', 'string', 'max:180'],
            'submission_date' => ['nullable', 'date'],
            'customs_location' => ['nullable', 'string', 'max:180'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $record = DB::transaction(function () use ($request, $business, $record, $data): FactoryExportClearanceRecord {
            $locked = FactoryExportClearanceRecord::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($record->id);
            $allowed = [
                'draft' => ['submitted'],
                'submitted' => ['under_review', 'held', 'cleared', 'rejected'],
                'under_review' => ['held', 'cleared', 'rejected'],
                'held' => ['under_review', 'cleared', 'rejected'],
                'cleared' => [],
                'rejected' => [],
            ];
            $next = $data['status'];
            abort_unless(in_array($next, $allowed[$locked->status] ?? [], true), 422, 'This customs clearance status transition is not allowed.');
            if ($next === 'submitted') {
                abort_if(empty($data['declaration_number'] ?? $locked->declaration_number), 422, 'A customs declaration number is required before submission.');
                abort_if(empty($data['submission_date'] ?? $locked->submission_date), 422, 'A submission date is required before submission.');
            }
            if ($next === 'cleared') {
                abort_if(empty($data['declaration_number'] ?? $locked->declaration_number), 422, 'A customs declaration number is required before clearance.');
            }

            $previous = $locked->status;
            $locked->fill(collect($data)->only(['declaration_number', 'customs_office', 'broker_name', 'submission_date'])->all());
            $locked->status = $next;
            $locked->cleared_at = $next === 'cleared' ? now() : null;
            $locked->save();

            FactoryExportClearanceEvent::query()->create([
                'clearance_record_id' => $locked->id,
                'business_id' => $business->id,
                'recorded_by' => $request->user()->id,
                'from_status' => $previous,
                'to_status' => $next,
                'customs_location' => $data['customs_location'] ?? null,
                'notes' => $data['notes'] ?? null,
                'occurred_at' => now(),
            ]);

            return $locked->load('events');
        }, attempts: 3);

        return response()->json($record);
    }

    public function exportOperations(Business $business): JsonResponse
    {
        return response()->json([
            'clearance_records' => FactoryExportClearanceRecord::query()
                ->where('business_id', $business->id)
                ->with(['exportDocument:id,invoice_number,dispatch_id', 'events'])
                ->latest()->paginate(30),
            'document_verifications' => FactoryExportDocumentVerification::query()
                ->where('business_id', $business->id)->with('exportDocument:id,invoice_number')
                ->latest()->paginate(50),
            'shipping_instructions' => FactoryShippingInstruction::query()
                ->where('business_id', $business->id)
                ->with(['dispatch:id,dispatch_number,status', 'exportDocument:id,invoice_number'])
                ->latest()->paginate(30),
        ]);
    }

    public function shippingInstructions(Business $business): JsonResponse
    {
        return response()->json(
            FactoryShippingInstruction::query()->where('business_id', $business->id)
                ->with(['dispatch:id,dispatch_number,status', 'exportDocument:id,invoice_number'])
                ->latest()->paginate(30)
        );
    }

    public function storeShippingInstruction(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'dispatch_id' => ['required', 'integer', Rule::exists('factory_dispatches', 'id')->where('business_id', $business->id)],
            'export_document_id' => ['nullable', 'integer', Rule::exists('factory_export_documents', 'id')->where('business_id', $business->id)],
            'booking_reference' => ['nullable', 'string', 'max:120'],
            'shipping_line' => ['nullable', 'string', 'max:180'],
            'vessel_name' => ['nullable', 'string', 'max:180'],
            'voyage_number' => ['nullable', 'string', 'max:100'],
            'port_of_loading' => ['required', 'string', 'max:180'],
            'port_of_discharge' => ['required', 'string', 'max:180'],
            'container_number' => ['nullable', 'string', 'max:40'],
            'container_type' => ['nullable', 'string', 'max:80'],
            'seal_number' => ['nullable', 'string', 'max:80'],
            'package_count' => ['required', 'integer', 'min:1', 'max:1000000'],
            'gross_weight_kg' => ['nullable', 'numeric', 'min:0'],
            'net_weight_kg' => ['nullable', 'numeric', 'min:0'],
            'measurement_cbm' => ['nullable', 'numeric', 'min:0'],
            'cargo_description' => ['required', 'string', 'max:4000'],
            'shipping_marks' => ['nullable', 'string', 'max:500'],
            'shipper_name' => ['required', 'string', 'max:180'],
            'shipper_address' => ['required', 'string', 'max:4000'],
            'consignee_name' => ['required', 'string', 'max:180'],
            'consignee_address' => ['required', 'string', 'max:4000'],
            'notify_party' => ['nullable', 'string', 'max:180'],
            'cargo_ready_date' => ['nullable', 'date'],
            'etd' => ['nullable', 'date'],
            'eta' => ['nullable', 'date', 'after_or_equal:etd'],
            'special_handling' => ['nullable', 'string', 'max:4000'],
        ]);

        $instruction = DB::transaction(function () use ($request, $business, $data): FactoryShippingInstruction {
            $dispatch = FactoryDispatch::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($data['dispatch_id']);
            abort_if(FactoryShippingInstruction::query()->where('dispatch_id', $dispatch->id)->exists(), 422, 'Shipping instructions already exist for this dispatch.');
            if (!empty($data['export_document_id'])) {
                $document = FactoryExportDocument::query()->where('business_id', $business->id)->findOrFail($data['export_document_id']);
                abort_unless((int) $document->dispatch_id === (int) $dispatch->id, 422, 'The export invoice must belong to the selected dispatch.');
            }
            if (isset($data['gross_weight_kg'], $data['net_weight_kg'])) {
                abort_if((float) $data['net_weight_kg'] > (float) $data['gross_weight_kg'], 422, 'Net weight cannot exceed gross weight.');
            }

            return FactoryShippingInstruction::query()->create([
                ...$data,
                'business_id' => $business->id,
                'created_by' => $request->user()->id,
            ])->load(['dispatch:id,dispatch_number,status', 'exportDocument:id,invoice_number']);
        }, attempts: 3);

        return response()->json($instruction, 201);
    }

    public function storeDocumentVerification(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'export_document_id' => ['required', 'integer', Rule::exists('factory_export_documents', 'id')->where('business_id', $business->id)],
            'document_type' => ['required', Rule::in(['commercial_invoice', 'packing_list', 'certificate_of_origin', 'shipping_instruction', 'customs_declaration', 'bill_of_lading', 'insurance_certificate', 'inspection_certificate', 'other'])],
            'reference_number' => ['nullable', 'string', 'max:140'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $verification = DB::transaction(function () use ($request, $business, $data): FactoryExportDocumentVerification {
            abort_if(FactoryExportDocumentVerification::query()
                ->where('export_document_id', $data['export_document_id'])
                ->where('document_type', $data['document_type'])->exists(), 422, 'This document type is already on the verification checklist.');
            return FactoryExportDocumentVerification::query()->create([
                ...$data, 'business_id' => $business->id, 'status' => 'pending',
            ]);
        });

        return response()->json($verification, 201);
    }

    public function updateDocumentVerification(Request $request, Business $business, FactoryExportDocumentVerification $verification): JsonResponse
    {
        abort_unless((int) $verification->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'status' => ['required', Rule::in(['verified', 'rejected'])],
            'reference_number' => ['nullable', 'string', 'max:140'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        abort_unless($verification->status === 'pending', 422, 'Only pending documents can be reviewed.');
        $verification->fill(collect($data)->only(['reference_number', 'notes'])->all());
        $verification->status = $data['status'];
        $verification->verified_by = $request->user()->id;
        $verification->verified_at = now();
        $verification->save();

        return response()->json($verification->load('verifier:id,name'));
    }

    public function freightCosts(Business $business): JsonResponse
    {
        $query = FactoryFreightCost::query()->where('business_id', $business->id);
        $totals = (clone $query)->selectRaw('currency_code, SUM(amount) as total_amount, SUM(paid_amount) as total_paid')
            ->groupBy('currency_code')->orderBy('currency_code')->get()->map(fn ($row) => [
                'currency_code' => $row->currency_code,
                'total_amount' => number_format((float) $row->total_amount, 2, '.', ''),
                'total_paid' => number_format((float) $row->total_paid, 2, '.', ''),
                'outstanding' => number_format((float) $row->total_amount - (float) $row->total_paid, 2, '.', ''),
            ])->values();

        return response()->json([
            'charges' => (clone $query)->with(['dispatch:id,dispatch_number,status', 'exportDocument:id,invoice_number'])
                ->latest()->paginate(50),
            'totals_by_currency' => $totals,
        ]);
    }

    public function storeFreightCost(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'dispatch_id' => ['required', 'integer', Rule::exists('factory_dispatches', 'id')->where('business_id', $business->id)],
            'export_document_id' => ['nullable', 'integer', Rule::exists('factory_export_documents', 'id')->where('business_id', $business->id)],
            'charge_type' => ['required', Rule::in(['ocean_freight', 'air_freight', 'origin_handling', 'customs_clearance', 'insurance', 'destination_handling', 'duties_tax', 'storage', 'inland_transport', 'other'])],
            'vendor_name' => ['nullable', 'string', 'max:180'],
            'reference_number' => ['nullable', 'string', 'max:140', Rule::unique('factory_freight_costs', 'reference_number')->where('business_id', $business->id)],
            'invoice_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:invoice_date'],
            'currency_code' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99'],
            'paid_amount' => ['sometimes', 'numeric', 'min:0', 'lte:amount'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $charge = DB::transaction(function () use ($request, $business, $data): FactoryFreightCost {
            $dispatch = FactoryDispatch::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($data['dispatch_id']);
            if (!empty($data['export_document_id'])) {
                $document = FactoryExportDocument::query()->where('business_id', $business->id)->findOrFail($data['export_document_id']);
                abort_unless((int) $document->dispatch_id === (int) $dispatch->id, 422, 'The invoice must belong to the selected dispatch.');
            }
            $paid = (float) ($data['paid_amount'] ?? 0);
            $amount = (float) $data['amount'];

            return FactoryFreightCost::query()->create([
                ...$data,
                'business_id' => $business->id,
                'paid_amount' => $paid,
                'payment_status' => $paid <= 0 ? 'unpaid' : ($paid >= $amount ? 'paid' : 'partially_paid'),
                'created_by' => $request->user()->id,
            ])->load(['dispatch:id,dispatch_number,status', 'exportDocument:id,invoice_number']);
        }, attempts: 3);

        return response()->json($charge, 201);
    }

    public function updateFreightPayment(Request $request, Business $business, FactoryFreightCost $charge): JsonResponse
    {
        abort_unless((int) $charge->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'paid_amount' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $charge = DB::transaction(function () use ($charge, $business, $data): FactoryFreightCost {
            $locked = FactoryFreightCost::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($charge->id);
            abort_if((float) $data['paid_amount'] < (float) $locked->paid_amount, 422, 'Paid amount cannot be reduced. Add a separate adjustment record for a refund or correction.');
            abort_if((float) $data['paid_amount'] > (float) $locked->amount, 422, 'Paid amount cannot exceed the charge amount.');
            $locked->paid_amount = $data['paid_amount'];
            $locked->payment_status = (float) $data['paid_amount'] <= 0 ? 'unpaid' : ((float) $data['paid_amount'] >= (float) $locked->amount ? 'paid' : 'partially_paid');
            if (array_key_exists('notes', $data)) {
                $locked->notes = $data['notes'];
            }
            $locked->save();

            return $locked->load(['dispatch:id,dispatch_number,status', 'exportDocument:id,invoice_number']);
        }, attempts: 3);

        return response()->json($charge);
    }

}
