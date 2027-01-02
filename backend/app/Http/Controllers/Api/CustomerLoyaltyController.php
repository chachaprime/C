<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LoyaltyTransaction;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerLoyaltyController extends Controller
{
    public function index(Request $request, LoyaltyService $loyalty): JsonResponse
    {
        $user = $request->user();
        return response()->json([
            'balance' => $loyalty->balance((int) $user->id),
            'transactions' => LoyaltyTransaction::query()->where('user_id', $user->id)->with('order:id,order_number')->latest()->paginate(20),
        ]);
    }
}
