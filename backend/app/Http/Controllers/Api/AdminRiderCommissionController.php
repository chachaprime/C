<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderCommissionRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminRiderCommissionController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'rules' => RiderCommissionRule::query()->with('creator:id,name')
                ->orderBy('delivery_type')->orderBy('currency_code')->get(),
            'delivery_types' => [
                ['value' => 'marketplace', 'label' => 'Marketplace orders'],
                ['value' => 'distributor', 'label' => 'Distributor wholesale orders'],
            ],
            'notice' => 'Rates apply to future successful deliveries only. Existing earning entries retain their original amounts.',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'delivery_type' => ['required', Rule::in(['marketplace', 'distributor'])],
            'currency_code' => ['required', 'string', 'size:3', 'alpha'],
            'commission_amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $data['currency_code'] = strtoupper($data['currency_code']);
        $data['is_active'] = $data['is_active'] ?? true;
        $data['created_by'] = $request->user()->id;

        $rule = RiderCommissionRule::query()->create($data);

        return response()->json([
            'message' => 'Rider commission rule created. It applies to future completed deliveries.',
            'rule' => $rule->load('creator:id,name'),
        ], 201);
    }

    public function update(Request $request, RiderCommissionRule $rule): JsonResponse
    {
        $data = $request->validate([
            'commission_amount_minor' => ['sometimes', 'required', 'integer', 'min:1', 'max:100000000000'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ]);
        if ($data === []) {
            abort(422, 'Provide a commission amount or active status to update.');
        }
        $rule->update($data);

        return response()->json([
            'message' => 'Rider commission rule updated. Historical ledger entries are unchanged.',
            'rule' => $rule->fresh()->load('creator:id,name'),
        ]);
    }
}
