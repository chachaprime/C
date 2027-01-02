<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminFinanceAuditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'business_id' => ['sometimes', 'integer', 'exists:businesses,id'],
            'event_type' => ['sometimes', 'string', 'max:60'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $adjustments = DB::table('seller_adjustment_proposal_events as events')
            ->join('seller_adjustment_proposals as proposals', 'proposals.id', '=', 'events.proposal_id')
            ->join('businesses', 'businesses.id', '=', 'proposals.business_id')
            ->leftJoin('users', 'users.id', '=', 'events.actor_id')
            ->selectRaw("'adjustment' as source_type")
            ->addSelect([
                'events.id', 'events.event_type', 'events.from_status', 'events.to_status',
                'events.note', 'events.created_at', 'businesses.id as business_id',
                'businesses.name as business_name', 'users.name as actor_name',
                'proposals.id as reference_id', 'proposals.currency_code',
            ])
            ->when($filters['business_id'] ?? null, fn ($q, int $id) => $q->where('proposals.business_id', $id))
            ->when($filters['from'] ?? null, fn ($q, string $date) => $q->whereDate('events.created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($q, string $date) => $q->whereDate('events.created_at', '<=', $date));

        $commissions = DB::table('commission_rule_events as events')
            ->join('commission_rules as rules', 'rules.id', '=', 'events.commission_rule_id')
            ->join('businesses', 'businesses.id', '=', 'rules.business_id')
            ->leftJoin('users', 'users.id', '=', 'events.actor_id')
            ->selectRaw("'commission_rule' as source_type")
            ->addSelect([
                'events.id', 'events.event_type',
                DB::raw('NULL as from_status'),
                DB::raw('NULL as to_status'),
                'events.note', 'events.created_at', 'businesses.id as business_id',
                'businesses.name as business_name', 'users.name as actor_name',
                'rules.id as reference_id',
                DB::raw("'—' as currency_code"),
            ])
            ->when($filters['business_id'] ?? null, fn ($q, int $id) => $q->where('rules.business_id', $id))
            ->when($filters['from'] ?? null, fn ($q, string $date) => $q->whereDate('events.created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($q, string $date) => $q->whereDate('events.created_at', '<=', $date));

        $payouts = DB::table('seller_payout_request_events as events')
            ->join('seller_payout_requests as payouts', 'payouts.id', '=', 'events.payout_request_id')
            ->join('businesses', 'businesses.id', '=', 'payouts.business_id')
            ->leftJoin('users', 'users.id', '=', 'events.actor_id')
            ->selectRaw("'seller_payout' as source_type")
            ->addSelect([
                'events.id', 'events.event_type', 'events.from_status', 'events.to_status',
                'events.note', 'events.created_at', 'businesses.id as business_id',
                'businesses.name as business_name', 'users.name as actor_name',
                'payouts.id as reference_id', 'payouts.currency_code',
            ])
            ->when($filters['business_id'] ?? null, fn ($q, int $id) => $q->where('payouts.business_id', $id))
            ->when($filters['from'] ?? null, fn ($q, string $date) => $q->whereDate('events.created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($q, string $date) => $q->whereDate('events.created_at', '<=', $date));

        $query = $adjustments->unionAll($commissions)->unionAll($payouts);
        if (!empty($filters['event_type'])) {
            $query = DB::query()->fromSub($query, 'audit_events')->where('event_type', $filters['event_type']);
        } else {
            $query = DB::query()->fromSub($query, 'audit_events');
        }

        $events = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25);

        return response()->json([
            'businesses' => DB::table('businesses')->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'events' => $events,
            'notice' => 'Audit history records administrative actions only. It does not create or represent seller balance changes, accounting postings or payouts. Commission events begin from this audit feature; earlier commission rule changes are not reconstructed.',
        ]);
    }
}
