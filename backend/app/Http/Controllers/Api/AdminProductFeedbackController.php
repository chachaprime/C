<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProductReport;
use App\Models\ProductReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminProductFeedbackController extends Controller
{
    public function reviews(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', 'in:pending,approved,rejected'], 'search' => ['sometimes', 'string', 'max:120'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:50']]);
        $items = ProductReview::query()->with(['product:id,name,slug', 'user:id,name,email', 'orderItem:id,order_id,product_id'])
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($data['search'] ?? null, fn ($q, $v) => $q->whereHas('product', fn ($p) => $p->where('name', 'like', "%{$v}%")))
            ->latest()->paginate($data['per_page'] ?? 20);
        return response()->json($items);
    }

    public function moderateReview(Request $request, ProductReview $review): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['sometimes', 'nullable', 'string', 'max:2000']]);
        $review->forceFill(['status' => $data['decision'] === 'approve' ? 'approved' : 'rejected', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'moderation_note' => $data['note'] ?? null])->save();
        DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'catalog.product_review_'.$data['decision'], 'subject_type' => ProductReview::class, 'subject_id' => (string) $review->id, 'metadata' => json_encode(['note' => $data['note'] ?? null], JSON_THROW_ON_ERROR), 'ip_address' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 2000), 'created_at' => now()]);
        return response()->json(['message' => 'Product review '.$data['decision'].'d.', 'review' => $review->fresh()]);
    }

    public function reports(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', 'in:open,under_review,resolved,dismissed'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:50']]);
        return response()->json(ProductReport::query()->with(['product:id,name,slug', 'user:id,name,email'])
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->latest()->paginate($data['per_page'] ?? 20));
    }

    public function resolveReport(Request $request, ProductReport $report): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:under_review,resolve,dismiss'], 'note' => ['sometimes', 'nullable', 'string', 'max:2000']]);
        $status = match ($data['decision']) { 'under_review' => 'under_review', 'resolve' => 'resolved', default => 'dismissed' };
        $report->forceFill(['status' => $status, 'resolved_by' => $request->user()->id, 'resolved_at' => in_array($status, ['resolved', 'dismissed'], true) ? now() : null, 'resolution_note' => $data['note'] ?? null])->save();
        DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'catalog.product_report_'.$status, 'subject_type' => ProductReport::class, 'subject_id' => (string) $report->id, 'metadata' => json_encode(['note' => $data['note'] ?? null], JSON_THROW_ON_ERROR), 'ip_address' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 2000), 'created_at' => now()]);
        return response()->json(['message' => 'Product report status updated.', 'report' => $report->fresh()]);
    }
}
