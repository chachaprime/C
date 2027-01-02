<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminProductController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', 'string', 'in:draft,active,archived'],
            'approval_status' => ['sometimes', 'in:pending,approved,rejected'],
            'business_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $products = Product::query()
            ->with([
                'business:id,name,slug',
                'category:id,name,slug',
                'images:id,product_id,path,alt_text,is_primary',
            ])
            ->when($data['search'] ?? null, function ($query, string $term): void {
                $query->where(function ($nested) use ($term): void {
                    $nested->where('name', 'like', "%{$term}%")
                        ->orWhere('sku', 'like', "%{$term}%")
                        ->orWhereHas('business', fn ($business) => $business->where('name', 'like', "%{$term}%"));
                });
            })
            ->when($data['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($data['approval_status'] ?? null, fn ($query, string $status) => $query->where('approval_status', $status))
            ->when($data['business_id'] ?? null, fn ($query, int $businessId) => $query->where('business_id', $businessId))
            ->orderByDesc('created_at')
            ->paginate($data['per_page'] ?? 20);

        return response()->json($products);
    }
    public function review(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'reason' => ['required_if:decision,reject', 'nullable', 'string', 'max:2000'],
        ]);

        if ($data['decision'] === 'approve') {
            $product->forceFill([
                'approval_status' => 'approved',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'rejection_reason' => null,
            ])->save();
        } else {
            $product->forceFill([
                'approval_status' => 'rejected',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'rejection_reason' => $data['reason'],
            ])->save();
        }

        \Illuminate\Support\Facades\DB::table('audit_logs')->insert([
            'user_id' => $request->user()->id,
            'action' => 'catalog.product_'.($data['decision'] === 'approve' ? 'approved' : 'rejected'),
            'subject_type' => Product::class,
            'subject_id' => (string) $product->id,
            'metadata' => json_encode(['reason' => $data['reason'] ?? null], JSON_THROW_ON_ERROR),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 2000),
            'created_at' => now(),
        ]);

        return response()->json([
            'message' => $data['decision'] === 'approve' ? 'Product approved and eligible for storefront publication.' : 'Product rejected.',
            'product' => $product->fresh()->load(['business:id,name,slug', 'category:id,name,slug']),
        ]);
    }

}
