<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\FactoryExportDocument;
use App\Models\FactoryExportDocumentVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FactoryExportDocumentVerificationController extends Controller
{
    private const TYPES = ['commercial_invoice','packing_list','certificate_of_origin','shipping_instruction','customs_declaration','bill_of_lading','insurance_certificate','inspection_certificate','other'];

    public function index(Business $business): JsonResponse
    {
        return response()->json(FactoryExportDocumentVerification::query()
            ->where('business_id',$business->id)->with('exportDocument:id,invoice_number')
            ->latest()->paginate(50));
    }

    public function store(Request $request, Business $business, FactoryExportDocument $document): JsonResponse
    {
        abort_unless((int)$document->business_id===(int)$business->id,404);
        $data=$request->validate([
            'document_type'=>['required',Rule::in(self::TYPES)],
            'document_reference'=>['nullable','string','max:160'],
            'file_name'=>['nullable','string','max:255'],
            'file_name'=>['nullable','string','max:255'],
            'file_name'=>['nullable','string','max:255'],
            'notes'=>['nullable','string','max:4000'],
        ]);
        abort_if(FactoryExportDocumentVerification::query()->where('export_document_id',$document->id)->where('document_type',$data['document_type'])->exists(),422,'This document type is already on the verification checklist.');
        $verification=FactoryExportDocumentVerification::query()->create([
            'business_id'=>$business->id,'export_document_id'=>$document->id,
            'document_type'=>$data['document_type'],'reference_number'=>$data['document_reference'] ?? null,
            'file_name'=>$data['file_name'] ?? null,'notes'=>$data['notes'] ?? null,'status'=>'pending',
        ]);
        return response()->json($verification,201);
    }

    public function updateStatus(Request $request, Business $business, FactoryExportDocumentVerification $verification): JsonResponse
    {
        abort_unless((int)$verification->business_id===(int)$business->id,404);
        $data=$request->validate([
            'status'=>['required',Rule::in(['verified','rejected'])],
            'document_reference'=>['nullable','string','max:160'],
            'file_name'=>['nullable','string','max:255'],
            'notes'=>['nullable','string','max:4000'],
        ]);
        abort_unless($verification->status === 'pending', 422, 'Only pending documents can be reviewed.');
        $verification->fill(collect($data)->only(['notes'])->all());
        if (array_key_exists('document_reference', $data)) $verification->reference_number = $data['document_reference'];
        if (array_key_exists('file_name', $data)) $verification->file_name = $data['file_name'];
        $verification->status = $data['status'];
        $verification->verified_by=$request->user()->id;
        $verification->verified_at=now();
        $verification->save();
        return response()->json($verification->load('verifier:id,name'));
    }
}
