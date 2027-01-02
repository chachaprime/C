<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SellerPayoutRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminPayoutReconciliationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'business_id' => ['sometimes', 'integer', 'exists:businesses,id'],
            'status' => ['sometimes', 'in:requested,approved,processing,paid,rejected,failed,cancelled'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $base = SellerPayoutRequest::query()
            ->with('business:id,name')
            ->when($filters['business_id'] ?? null, fn ($query, int $id) => $query->where('business_id', $id))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($filters['currency_code'] ?? null, fn ($query, string $currency) => $query->where('currency_code', strtoupper($currency)))
            ->latest('requested_at');

        $payouts = $base->paginate($filters['per_page'] ?? 25);

        $rows = $payouts->getCollection()->map(function (SellerPayoutRequest $payout): array {
            $events = DB::table('seller_payout_webhook_events')
                ->where('payout_number', $payout->payout_number)
                ->orderByDesc('received_at')
                ->get();

            $journal = DB::table('payment_ledger_journals')
                ->where('source_type', 'seller_payout')
                ->where('source_id', $payout->id)
                ->first();

            $postings = $journal
                ? DB::table('payment_ledger_postings')->where('journal_id', $journal->id)->get()
                : collect();

            $debits = (int) $postings->where('direction', 'debit')->sum('amount_minor');
            $credits = (int) $postings->where('direction', 'credit')->sum('amount_minor');
            $balanced = $journal !== null
                && $journal->status === 'posted'
                && $journal->currency_code === $payout->currency_code
                && $debits === $credits
                && $debits === (int) $payout->amount_minor
                && $postings->count() === 2;

            $latestEvent = $events->first();
            $issues = [];
            if ($events->contains(fn ($event) => $event->processing_state === 'needs_review' || $event->processing_state === 'conflict')) {
                $issues[] = 'webhook_needs_review';
            }
            if ($payout->status === 'paid' && ! $balanced) {
                $issues[] = $journal === null ? 'paid_without_ledger_journal' : 'ledger_not_balanced';
            }
            if ($payout->status !== 'paid' && $journal !== null) {
                $issues[] = 'ledger_exists_before_paid_status';
            }
            if ($payout->status === 'processing' && $events->isEmpty()) {
                $issues[] = 'awaiting_provider_event';
            }
            if ($events->contains(fn ($event) => $event->processing_state === 'processed')
                && ! in_array($payout->status, ['paid', 'failed'], true)) {
                $issues[] = 'processed_event_without_final_payout';
            }

            return [
                'payout_id' => $payout->id,
                'payout_number' => $payout->payout_number,
                'business_id' => $payout->business_id,
                'business_name' => $payout->business?->name,
                'status' => $payout->status,
                'amount_minor' => (int) $payout->amount_minor,
                'currency_code' => $payout->currency_code,
                'provider_code' => $payout->provider_code,
                'provider_reference' => $payout->provider_reference,
                'webhook_event_count' => $events->count(),
                'latest_webhook_state' => $latestEvent?->processing_state,
                'ledger_journal_id' => $journal?->id,
                'ledger_debit_minor' => $debits,
                'ledger_credit_minor' => $credits,
                'ledger_balanced' => $balanced,
                'issues' => $issues,
                'reconciliation_status' => $issues === [] ? 'matched' : 'review_required',
            ];
        });

        $summary = [
            'matched' => $rows->where('reconciliation_status', 'matched')->count(),
            'review_required' => $rows->where('reconciliation_status', 'review_required')->count(),
            'paid_without_ledger' => $rows->filter(fn ($row) => in_array('paid_without_ledger_journal', $row['issues'], true))->count(),
            'webhook_conflicts' => $rows->filter(fn ($row) => in_array('webhook_needs_review', $row['issues'], true))->count(),
        ];

        return response()->json([
            'data' => $rows->values(),
            'meta' => [
                'current_page' => $payouts->currentPage(),
                'last_page' => $payouts->lastPage(),
                'per_page' => $payouts->perPage(),
                'total' => $payouts->total(),
            ],
            'summary' => $summary,
            'notice' => 'Read-only reconciliation. It never changes payout status, wallet balances or ledger postings. Counts and summary cover the current page only.',
        ]);
    }
}
