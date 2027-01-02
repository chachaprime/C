<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\FactoryDispatch;
use App\Models\FactoryExportDocument;
use App\Models\FactoryExportDocumentItem;
use App\Models\FactoryCertificateOfOrigin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FactoryExportDocumentController extends Controller
{
    public function index(Business $business): JsonResponse
    {
        $documents = FactoryExportDocument::query()->where('business_id', $business->id)
            ->with(['dispatch:id,dispatch_number,quantity,status,destination_country', 'item', 'certificateOfOrigin'])
            ->latest('invoice_date')->paginate(30);

        return response()->json($documents);
    }

    public function show(Business $business, FactoryExportDocument $document): JsonResponse
    {
        abort_unless((int) $document->business_id === (int) $business->id, 404);
        return response()->json($document->load([
            'dispatch.batch.workOrder.product:id,name,sku',
            'dispatch.warehouse:id,name,address,city',
            'dispatch.events',
            'item',
            'creator:id,name',
            'certificateOfOrigin',
        ]));
    }


    public function storeCertificateOfOrigin(Request $request, Business $business, FactoryExportDocument $document): JsonResponse
    {
        abort_unless((int) $document->business_id === (int) $business->id, 404);

        $data = $request->validate([
            'certificate_reference' => ['nullable', 'string', 'max:100', Rule::unique('factory_certificates_of_origin', 'certificate_reference')->where('business_id', $business->id)],
            'declaration_date' => ['required', 'date'],
            'exporter_name' => ['required', 'string', 'max:180'],
            'exporter_address' => ['required', 'string', 'max:4000'],
            'consignee_name' => ['required', 'string', 'max:180'],
            'consignee_address' => ['required', 'string', 'max:4000'],
            'origin_country' => ['required', 'string', 'max:100'],
            'destination_country' => ['required', 'string', 'max:100'],
            'origin_criterion' => ['required', 'string', 'max:80'],
            'issuing_authority' => ['nullable', 'string', 'max:180'],
            'remarks' => ['nullable', 'string', 'max:4000'],
        ]);

        abort_if($document->certificateOfOrigin()->exists(), 422, 'A certificate of origin record already exists for this invoice.');

        $certificate = FactoryCertificateOfOrigin::query()->create([
            ...$data,
            'business_id' => $business->id,
            'export_document_id' => $document->id,
            'status' => 'prepared',
            'prepared_by' => $request->user()->id,
        ]);

        return response()->json($certificate, 201);
    }

    public function store(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'dispatch_id' => ['required', 'integer', Rule::exists('factory_dispatches', 'id')->where('business_id', $business->id)],
            'invoice_number' => ['required', 'string', 'max:80', Rule::unique('factory_export_documents', 'invoice_number')->where('business_id', $business->id)],
            'invoice_date' => ['required', 'date'],
            'seller_name' => ['required', 'string', 'max:180'],
            'seller_address' => ['required', 'string', 'max:4000'],
            'buyer_name' => ['required', 'string', 'max:180'],
            'buyer_address' => ['required', 'string', 'max:4000'],
            'origin_country' => ['required', 'string', 'max:100'],
            'destination_country' => ['required', 'string', 'max:100'],
            'incoterm' => ['required', Rule::in(['EXW', 'FCA', 'CPT', 'CIP', 'DAP', 'DPU', 'DDP', 'FOB', 'CFR', 'CIF', 'FAS'])],
            'currency_code' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'hs_code' => ['required', 'string', 'regex:/^[0-9.\-]{6,20}$/'],
            'country_of_origin' => ['required', 'string', 'max:100'],
            'unit_of_measure' => ['required', 'string', 'max:24'],
            'quantity' => ['required', 'integer', 'min:1'],
            'unit_value' => ['required', 'numeric', 'min:0.01', 'max:999999999999.99'],
            'freight_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'insurance_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'other_charges' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'declaration_notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $document = DB::transaction(function () use ($request, $business, $data): FactoryExportDocument {
            $dispatch = FactoryDispatch::query()->where('business_id', $business->id)
                ->with('batch.workOrder.product')->lockForUpdate()->findOrFail($data['dispatch_id']);
            abort_if($dispatch->status === 'packed', 422, 'Shipment must be marked shipped before export documents can be issued.');
            abort_if(FactoryExportDocument::query()->where('dispatch_id', $dispatch->id)->exists(), 422, 'A commercial invoice already exists for this dispatch.');
            abort_if((int) $data['quantity'] > (int) $dispatch->quantity, 422, 'Invoice quantity cannot exceed the dispatch quantity.');

            $unitValue = round((float) $data['unit_value'], 2);
            $subtotal = round($unitValue * (int) $data['quantity'], 2);
            $freight = round((float) ($data['freight_amount'] ?? 0), 2);
            $insurance = round((float) ($data['insurance_amount'] ?? 0), 2);
            $other = round((float) ($data['other_charges'] ?? 0), 2);

            $document = FactoryExportDocument::query()->create([
                'business_id' => $business->id,
                'dispatch_id' => $dispatch->id,
                'invoice_number' => $data['invoice_number'],
                'invoice_date' => $data['invoice_date'],
                'seller_name' => $data['seller_name'],
                'seller_address' => $data['seller_address'],
                'buyer_name' => $data['buyer_name'],
                'buyer_address' => $data['buyer_address'],
                'origin_country' => $data['origin_country'],
                'destination_country' => $data['destination_country'],
                'incoterm' => $data['incoterm'],
                'currency_code' => $data['currency_code'],
                'freight_amount' => $freight,
                'insurance_amount' => $insurance,
                'other_charges' => $other,
                'subtotal' => $subtotal,
                'grand_total' => round($subtotal + $freight + $insurance + $other, 2),
                'declaration_notes' => $data['declaration_notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            FactoryExportDocumentItem::query()->create([
                'export_document_id' => $document->id,
                'product_id' => $dispatch->batch->workOrder->product_id,
                'product_name' => $dispatch->batch->workOrder->product->name,
                'sku' => $dispatch->batch->workOrder->product->sku,
                'hs_code' => $data['hs_code'],
                'country_of_origin' => $data['country_of_origin'],
                'unit_of_measure' => $data['unit_of_measure'],
                'quantity' => (int) $data['quantity'],
                'unit_value' => $unitValue,
                'line_total' => $subtotal,
            ]);

            return $document->load(['dispatch.batch.workOrder.product:id,name,sku', 'dispatch.warehouse:id,name,code', 'item']);
        }, attempts: 3);

        return response()->json($document, 201);
    }
}