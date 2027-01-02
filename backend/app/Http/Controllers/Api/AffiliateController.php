<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AffiliateController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $links = DB::table('affiliate_links')->where('user_id', $userId)->orderByDesc('id')->get();
        $commissions = DB::table('affiliate_commissions')->where('affiliate_user_id', $userId);
        $payouts = DB::table('affiliate_payout_requests')->where('affiliate_user_id', $userId);

        $approvedByCurrency = (clone $commissions)
            ->where('status', 'approved')
            ->select('currency_code')
            ->selectRaw('COALESCE(SUM(amount_minor), 0) as approved_minor')
            ->groupBy('currency_code')
            ->orderBy('currency_code')
            ->get();
        $reservedByCurrency = (clone $payouts)
            ->whereIn('status', ['pending', 'approved', 'paid'])
            ->select('currency_code')
            ->selectRaw('COALESCE(SUM(amount_minor), 0) as reserved_minor')
            ->groupBy('currency_code')
            ->get()
            ->keyBy('currency_code');
        $balances = $approvedByCurrency->map(function ($row) use ($reservedByCurrency): array {
            $approved = (int) $row->approved_minor;
            $reserved = (int) ($reservedByCurrency->get($row->currency_code)->reserved_minor ?? 0);

            return [
                'currency_code' => $row->currency_code,
                'approved_commission_minor' => $approved,
                'reserved_payout_minor' => $reserved,
                'available_minor' => max(0, $approved - $reserved),
            ];
        })->values();

        return response()->json([
            'balances_by_currency' => $balances,
            'summary' => [
                'links' => $links->count(),
                'clicks' => (int) $links->sum('click_count'),
                'conversions' => DB::table('affiliate_attributions')->where('affiliate_user_id', $userId)->count(),
                'approved_commission_count' => (clone $commissions)->where('status', 'approved')->count(),
                'paid_payout_count' => (clone $payouts)->where('status', 'paid')->count(),
                'pending_commission_minor' => (int) (clone $commissions)->where('status', 'pending')->sum('amount_minor'),
                'approved_commission_minor' => (int) (clone $commissions)->where('status', 'approved')->sum('amount_minor'),
                'paid_commission_minor' => (int) (clone $payouts)->where('status', 'paid')->sum('amount_minor'),
                'pending_payout_minor' => (int) (clone $payouts)->where('status', 'pending')->sum('amount_minor'),
            ],
            'links' => $links,
            'commissions' => (clone $commissions)->latest()->limit(30)->get(),
            'payouts' => (clone $payouts)->latest()->limit(20)->get(),
            'campaigns' => DB::table('affiliate_campaigns')->where('affiliate_user_id', $userId)->latest()->limit(50)->get(),
        ]);
    }

    public function storeLink(Request $request): JsonResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'destination_path' => ['nullable', 'string', 'max:2048', 'regex:/^\/(?!\/)/'],
        ]);

        $link = DB::table('affiliate_links')->insertGetId([
            'user_id' => $request->user()->id,
            'code' => Str::lower(Str::random(12)),
            'label' => $data['label'],
            'destination_path' => $data['destination_path'] ?? '/',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['link' => DB::table('affiliate_links')->find($link)], 201);
    }

    public function campaigns(Request $request): JsonResponse
    {
        return response()->json([
            'data' => DB::table('affiliate_campaigns')
                ->where('affiliate_user_id', $request->user()->id)
                ->latest()->paginate(30),
        ]);
    }

    public function storeCampaign(Request $request): JsonResponse
    {
        $data = $request->validate([
            'campaign_name' => ['required', 'string', 'max:140'],
            'channel_code' => ['required', Rule::in(['social', 'instagram', 'tiktok', 'youtube', 'facebook', 'email', 'website', 'other'])],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'budget_minor' => ['sometimes', 'integer', 'min:0', 'max:999999999999'],
            'currency_code' => ['required', 'string', 'size:3'],
            'target_audience' => ['nullable', 'string', 'max:180'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'tracking_link_id' => ['nullable', 'integer', 'exists:affiliate_links,id'],
        ]);
        if (! empty($data['tracking_link_id'])) {
            abort_unless(DB::table('affiliate_links')->where('id', $data['tracking_link_id'])->where('user_id', $request->user()->id)->exists(), 404);
        }
        $data['currency_code'] = strtoupper($data['currency_code']);
        $id = DB::table('affiliate_campaigns')->insertGetId($data + [
            'affiliate_user_id' => $request->user()->id,
            'budget_minor' => $data['budget_minor'] ?? 0,
            'currency_code' => strtoupper($data['currency_code']),
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return response()->json(['campaign' => DB::table('affiliate_campaigns')->find($id)], 201);
    }

    public function updateCampaign(Request $request, int $campaign): JsonResponse
    {
        $record = DB::table('affiliate_campaigns')->where('id', $campaign)->where('affiliate_user_id', $request->user()->id)->first();
        abort_unless($record, 404);
        $data = $request->validate([
            'campaign_name' => ['sometimes', 'required', 'string', 'max:140'],
            'channel_code' => ['sometimes', 'required', Rule::in(['social', 'instagram', 'tiktok', 'youtube', 'facebook', 'email', 'website', 'other'])],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:start_date'],
            'budget_minor' => ['sometimes', 'integer', 'min:0', 'max:999999999999'],
            'currency_code' => ['sometimes', 'required', 'string', 'size:3'],
            'target_audience' => ['sometimes', 'nullable', 'string', 'max:180'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'tracking_link_id' => ['sometimes', 'nullable', 'integer', 'exists:affiliate_links,id'],
            'status' => ['sometimes', Rule::in(['draft', 'active', 'paused', 'completed'])],
        ]);
        if (array_key_exists('tracking_link_id', $data) && $data['tracking_link_id'] !== null) {
            abort_unless(DB::table('affiliate_links')->where('id', $data['tracking_link_id'])->where('user_id', $request->user()->id)->exists(), 404);
        }
        abort_if($data === [], 422, 'Provide at least one campaign field to update.');
        if (isset($data['currency_code'])) {
            $data['currency_code'] = strtoupper($data['currency_code']);
        }
        DB::table('affiliate_campaigns')->where('id', $campaign)->update($data + ['updated_at' => now()]);
        return response()->json(['campaign' => DB::table('affiliate_campaigns')->find($campaign)]);
    }

    public function updateLink(Request $request, int $link): JsonResponse
    {
        $record = DB::table('affiliate_links')->where('id', $link)->where('user_id', $request->user()->id)->first();
        abort_unless($record, 404);
        $data = $request->validate([
            'label' => ['sometimes', 'required', 'string', 'max:120'],
            'destination_path' => ['sometimes', 'required', 'string', 'max:2048', 'regex:/^\\/(?!\\/)/'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        abort_if($data === [], 422, 'Provide at least one link field to update.');
        DB::table('affiliate_links')->where('id', $link)->update($data + ['updated_at' => now()]);
        return response()->json(['link' => DB::table('affiliate_links')->find($link)]);
    }

    public function track(string $code): JsonResponse
    {
        $link = DB::table('affiliate_links')->where('code', $code)->where('is_active', true)->first();
        abort_unless($link, 404, 'Referral link not found.');

        DB::table('affiliate_links')->where('id', $link->id)->increment('click_count');
        return response()->json([
            'destination_path' => $link->destination_path,
            'affiliate_code' => $link->code,
        ]);
    }

    public function commissions(Request $request): JsonResponse
    {
        return response()->json([
            'data' => DB::table('affiliate_commissions')->where('affiliate_user_id', $request->user()->id)->latest()->paginate(30),
        ]);
    }

    public function requestPayout(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'currency_code' => ['required', 'string', 'size:3'],
            'payment_method' => ['required', Rule::in(['bank_transfer', 'paypal', 'payoneer', 'alipay', 'wechat_pay'])],
            'payment_reference' => ['nullable', 'string', 'max:160'],
        ]);

        $payout = DB::transaction(function () use ($request, $data) {
            $userId = $request->user()->id;
            $currency = strtoupper($data['currency_code']);
            $available = (int) DB::table('affiliate_commissions')->where('affiliate_user_id', $userId)
                ->where('currency_code', $currency)->where('status', 'approved')->lockForUpdate()->sum('amount_minor');
            $reserved = (int) DB::table('affiliate_payout_requests')->where('affiliate_user_id', $userId)
                ->where('currency_code', $currency)->whereIn('status', ['pending', 'approved', 'paid'])->sum('amount_minor');
            abort_if($data['amount_minor'] > $available - $reserved, 422, 'Requested payout exceeds your available approved commission.');

            $id = DB::table('affiliate_payout_requests')->insertGetId([
                'affiliate_user_id' => $userId,
                'amount_minor' => $data['amount_minor'],
                'currency_code' => $currency,
                'payment_method' => $data['payment_method'],
                'payment_reference' => $data['payment_reference'] ?? null,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('affiliate_payout_requests')->find($id);
        });

        return response()->json(['payout' => $payout], 201);
    }

    public function commissionRules(): JsonResponse
    {
        return response()->json([
            'rules' => DB::table('affiliate_commission_rules')
                ->leftJoin('users', 'users.id', '=', 'affiliate_commission_rules.created_by')
                ->orderByDesc('affiliate_commission_rules.effective_from')
                ->orderByDesc('affiliate_commission_rules.id')
                ->get([
                    'affiliate_commission_rules.*',
                    'users.name as created_by_name',
                ]),
        ]);
    }

    public function storeCommissionRule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'commission_rate' => ['required', 'numeric', 'gt:0', 'lte:100', 'decimal:0,2'],
            'effective_from' => ['required', 'date'],
        ]);

        $rule = DB::transaction(function () use ($request, $data) {
            $rules = DB::table('affiliate_commission_rules')
                ->whereNull('effective_to')
                ->orderByDesc('effective_from')
                ->lockForUpdate()
                ->get();
            $effectiveFrom = \Illuminate\Support\Carbon::parse($data['effective_from'])->toDateString();

            foreach ($rules as $existing) {
                if ($effectiveFrom <= $existing->effective_from) {
                    abort(422, 'The new effective date must be after the current open-ended affiliate commission rule.');
                }
                DB::table('affiliate_commission_rules')->where('id', $existing->id)->update([
                    'effective_to' => \Illuminate\Support\Carbon::parse($effectiveFrom)->subDay()->toDateString(),
                    'is_active' => false,
                    'updated_at' => now(),
                ]);
            }

            $id = DB::table('affiliate_commission_rules')->insertGetId([
                'commission_rate' => $data['commission_rate'],
                'effective_from' => $effectiveFrom,
                'effective_to' => null,
                'is_active' => true,
                'created_by' => $request->user()->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('affiliate_commission_rules')->where('id', $id)->first();
        }, attempts: 3);

        return response()->json([
            'message' => 'Affiliate commission rate saved. It applies to eligible orders created on or after its effective date.',
            'rule' => $rule,
        ], 201);
    }

    public function adminSummary(): JsonResponse
    {
        return response()->json([
            'affiliates' => DB::table('affiliate_links')->distinct()->count('user_id'),
            'links' => DB::table('affiliate_links')->count(),
            'clicks' => (int) DB::table('affiliate_links')->sum('click_count'),
            'attributed_orders' => DB::table('affiliate_attributions')->count(),
            'commissions_by_status' => DB::table('affiliate_commissions')
                ->select('currency_code', 'status')
                ->selectRaw('COUNT(*) as entries_count')
                ->selectRaw('COALESCE(SUM(amount_minor), 0) as amount_minor')
                ->groupBy('currency_code', 'status')
                ->orderBy('currency_code')->orderBy('status')->get(),
            'payouts_by_status' => DB::table('affiliate_payout_requests')
                ->select('currency_code', 'status')
                ->selectRaw('COUNT(*) as requests_count')
                ->selectRaw('COALESCE(SUM(amount_minor), 0) as amount_minor')
                ->groupBy('currency_code', 'status')
                ->orderBy('currency_code')->orderBy('status')->get(),
        ]);
    }

    public function adminCampaigns(Request $request): JsonResponse
    {
        $data = DB::table('affiliate_campaigns as c')
            ->join('users as u', 'u.id', '=', 'c.affiliate_user_id')
            ->leftJoin('affiliate_links as l', 'l.id', '=', 'c.tracking_link_id')
            ->when($request->filled('status'), fn ($query) => $query->where('c.status', $request->string('status')->toString()))
            ->orderByDesc('c.updated_at')
            ->paginate(30, [
                'c.*',
                'u.name as affiliate_name',
                'u.email as affiliate_email',
                'l.code as tracking_code',
                'l.label as tracking_label',
            ]);

        return response()->json(['data' => $data]);
    }

    public function reviewCampaign(Request $request, int $campaign): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['active', 'paused', 'completed'])],
            'review_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $record = DB::table('affiliate_campaigns')->where('id', $campaign)->first();
        abort_unless($record, 404);
        abort_if($record->status === 'completed' && $data['status'] !== 'completed', 422, 'A completed campaign cannot be reopened by review.');

        DB::table('affiliate_campaigns')->where('id', $campaign)->update([
            'status' => $data['status'],
            'notes' => isset($data['review_note'])
                ? trim(($record->notes ? $record->notes."\\n" : '').'[Admin review] '.$data['review_note'])
                : $record->notes,
            'updated_at' => now(),
        ]);

        return response()->json(['campaign' => DB::table('affiliate_campaigns')->find($campaign)]);
    }

    public function adminCommissions(): JsonResponse
    {
        return response()->json([
            'data' => DB::table('affiliate_commissions as c')
                ->join('users as u', 'u.id', '=', 'c.affiliate_user_id')
                ->leftJoin('orders as o', 'o.id', '=', 'c.order_id')
                ->orderByDesc('c.id')
                ->limit(300)
                ->get([
                    'c.*',
                    'u.name as affiliate_name',
                    'u.email as affiliate_email',
                    'o.order_number',
                ]),
        ]);
    }

    public function reviewCommission(Request $request, int $commission): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'review_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $record = DB::transaction(function () use ($request, $commission, $data) {
            $item = DB::table('affiliate_commissions')->where('id', $commission)->lockForUpdate()->first();
            abort_unless($item, 404);
            abort_unless($item->status === 'pending', 422, 'Only pending affiliate commissions can be reviewed.');

            DB::table('affiliate_commissions')->where('id', $commission)->update([
                'status' => $data['status'],
                'review_note' => $data['review_note'] ?? null,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'approved_at' => $data['status'] === 'approved' ? now() : null,
                'updated_at' => now(),
            ]);

            return DB::table('affiliate_commissions')->where('id', $commission)->first();
        });

        return response()->json(['commission' => $record]);
    }

    public function adminPayouts(): JsonResponse
    {
        return response()->json([
            'data' => DB::table('affiliate_payout_requests as p')
                ->join('users as u', 'u.id', '=', 'p.affiliate_user_id')
                ->orderByDesc('p.id')
                ->limit(200)
                ->get(['p.*', 'u.name as affiliate_name', 'u.email as affiliate_email']),
        ]);
    }

    public function reviewPayout(Request $request, int $payout): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected', 'paid'])],
            'review_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $record = DB::transaction(function () use ($request, $payout, $data) {
            $item = DB::table('affiliate_payout_requests')->where('id', $payout)->lockForUpdate()->first();
            abort_unless($item, 404);
            abort_unless(($item->status === 'pending' && in_array($data['status'], ['approved', 'rejected'], true)) || ($item->status === 'approved' && $data['status'] === 'paid'), 422, 'This payout cannot be changed from its current status.');
            $now = now();
            DB::table('affiliate_payout_requests')->where('id', $payout)->update([
                'status' => $data['status'],
                'review_note' => $data['review_note'] ?? null,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => $now,
                'paid_at' => $data['status'] === 'paid' ? $now : null,
                'updated_at' => $now,
            ]);
            return DB::table('affiliate_payout_requests')->find($payout);
        });

        return response()->json(['payout' => $record]);
    }
}
