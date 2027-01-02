<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\SellerAdjustmentProposal;
use App\Models\SellerAdjustmentProposalEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminSellerAdjustmentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'business_id' => ['sometimes', 'integer', 'exists:businesses,id'],
            'adjustment_type' => ['sometimes', 'string', Rule::in(['refund', 'chargeback', 'fee', 'reserve', 'reserve_release', 'other'])],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'status' => ['sometimes', 'string', Rule::in(['pending_review', 'approved', 'rejected'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $proposals = SellerAdjustmentProposal::query()
            ->with(['business:id,name,business_type', 'creator:id,name', 'reviewer:id,name', 'events.actor:id,name'])
            ->when($filters['business_id'] ?? null, fn ($query, int $id) => $query->where('business_id', $id))
            ->when($filters['adjustment_type'] ?? null, fn ($query, string $type) => $query->where('adjustment_type', $type))
            ->when($filters['currency_code'] ?? null, fn ($query, string $currency) => $query->where('currency_code', strtoupper($currency)))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->latest('created_at')->latest('id')
            ->paginate($filters['per_page'] ?? 25);

        return response()->json([
            'businesses' => Business::query()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'business_type']),
            'proposals' => $proposals,
            'notice' => 'Approval records a review decision only. Even approved proposals do not change seller balances, commission estimates, order records or payouts.',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'adjustment_type' => ['required', 'string', Rule::in(['refund', 'chargeback', 'fee', 'reserve', 'reserve_release', 'other'])],
            'direction' => ['required', 'string', Rule::in(['debit', 'credit'])],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99'],
            'currency_code' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'reference' => ['nullable', 'string', 'max:120'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $proposal = DB::transaction(function () use ($data, $request): SellerAdjustmentProposal {
            $proposal = SellerAdjustmentProposal::create([
                ...$data,
                'currency_code' => strtoupper($data['currency_code']),
                'status' => 'pending_review',
                'created_by' => $request->user()?->id,
            ]);

            SellerAdjustmentProposalEvent::create([
                'proposal_id' => $proposal->id, 'event_type' => 'submitted',
                'from_status' => null, 'to_status' => 'pending_review',
                'note' => $data['reason'], 'actor_id' => $request->user()?->id,
            ]);

            return $proposal;
        });

        return response()->json([
            'message' => 'Adjustment proposal recorded for review. It has not been approved or applied.',
            'proposal' => $proposal->load('business:id,name,business_type', 'creator:id,name', 'events.actor:id,name'),
        ], 201);
    }

    public function review(Request $request, SellerAdjustmentProposal $sellerAdjustment): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(['approved', 'rejected'])],
            'review_note' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $proposal = DB::transaction(function () use ($data, $request, $sellerAdjustment): SellerAdjustmentProposal {
            $proposal = SellerAdjustmentProposal::query()->lockForUpdate()->findOrFail($sellerAdjustment->id);
            abort_unless($proposal->status === 'pending_review', 409, 'Only pending proposals can be reviewed.');
            abort_if($proposal->created_by !== null && (int) $proposal->created_by === (int) $request->user()->id, 403, 'The proposal creator cannot review their own proposal.');

            $previousStatus = $proposal->status;
            $proposal->forceFill([
                'status' => $data['decision'],
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'review_note' => $data['review_note'],
            ])->save();

            SellerAdjustmentProposalEvent::create([
                'proposal_id' => $proposal->id, 'event_type' => 'reviewed',
                'from_status' => $previousStatus, 'to_status' => $data['decision'],
                'note' => $data['review_note'], 'actor_id' => $request->user()->id,
            ]);

            return $proposal;
        });

        return response()->json([
            'message' => 'Review decision saved. No ledger entry or payout has been created.',
            'proposal' => $proposal->load('business:id,name,business_type', 'creator:id,name', 'reviewer:id,name', 'events.actor:id,name'),
        ]);
    }
}
