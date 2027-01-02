<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminBusinessController extends Controller
{
    public function createOfficialStore(Request $request): JsonResponse
    {
        $sellerRole = Role::query()->where('code', 'seller')->firstOrFail();

        [$business, $created] = DB::transaction(function () use ($request, $sellerRole): array {
            $business = Business::query()
                ->where('official_store_code', 'chacha')
                ->lockForUpdate()
                ->first();
            $created = false;

            if (! $business) {
                $business = Business::query()->create([
                    'name' => 'CHACHA Official Store',
                    'slug' => 'chacha-official-store',
                    'business_type' => 'official_store',
                    'official_store_code' => 'chacha',
                    'status' => 'active',
                    'created_by' => $request->user()->id,
                ]);
                $created = true;
            }

            $membership = DB::table('business_members')
                ->where('business_id', $business->id)
                ->where('user_id', $request->user()->id)
                ->exists();

            if ($membership) {
                DB::table('business_members')
                    ->where('business_id', $business->id)
                    ->where('user_id', $request->user()->id)
                    ->update(['role_id' => $sellerRole->id, 'status' => 'active']);
            } else {
                DB::table('business_members')->insert([
                    'business_id' => $business->id,
                    'user_id' => $request->user()->id,
                    'role_id' => $sellerRole->id,
                    'status' => 'active',
                    'joined_at' => now(),
                ]);
            }

            return [$business, $created];
        });

        return response()->json([
            'message' => $created
                ? 'CHACHA Official Store created successfully.'
                : 'CHACHA Official Store is already set up.',
            'data' => $business->fresh()->loadCount(['members', 'products']),
        ], $created ? 201 : 200);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', 'string', 'max:40'],
            'business_type' => ['sometimes', 'string', 'max:60'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $businesses = Business::query()
            ->withCount('members')
            ->withCount('products')
            ->withCount([
                'products as active_products_count' => fn ($query) => $query->where('status', 'active'),
                'products as draft_products_count' => fn ($query) => $query->where('status', 'draft'),
            ])
            ->when($data['search'] ?? null, function ($query, string $term): void {
                $query->where(function ($nested) use ($term): void {
                    $nested->where('name', 'like', "%{$term}%")
                        ->orWhere('slug', 'like', "%{$term}%");
                });
            })
            ->when($data['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($data['business_type'] ?? null, fn ($query, string $type) => $query->where('business_type', $type))
            ->orderByDesc('created_at')
            ->paginate($data['per_page'] ?? 20);

        return response()->json($businesses);
    }
}
