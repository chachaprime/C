<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LoyaltyTransaction;
use App\Models\User;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminLoyaltyController extends Controller
{
    public function index(LoyaltyService $loyalty): JsonResponse
    {
        $settings = $loyalty->settings();
        return response()->json(['settings' => $settings, 'recent_transactions' => LoyaltyTransaction::query()->with(['user:id,name,email','order:id,order_number'])->latest()->limit(50)->get()]);
    }

    public function update(Request $request, LoyaltyService $loyalty): JsonResponse
    {
        $data = $request->validate([
            'points_per_currency_unit' => ['required','integer','min:0','max:10000'],
            'points_value_per_currency_unit' => ['required','integer','min:1','max:100000'],
            'maximum_redemption_percent' => ['required','integer','min:1','max:100'],
            'is_active' => ['required','boolean'],
        ]);
        $settings = $loyalty->settings();
        $settings->update($data);
        return response()->json(['message' => 'Loyalty rules updated.', 'settings' => $settings->fresh()]);
    }

    public function adjust(Request $request): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required','integer','exists:users,id'], 'points' => ['required','integer','between:-100000,100000','not_in:0'], 'description' => ['required','string','max:255']]);
        $balance = (int) LoyaltyTransaction::query()->where('user_id', $data['user_id'])->sum('points');
        if ($balance + $data['points'] < 0) {
            return response()->json(['message' => 'Adjustment cannot make the customer points balance negative.'], 422);
        }
        $entry = DB::transaction(fn () => LoyaltyTransaction::query()->create([
            'user_id' => $data['user_id'],
            'entry_type' => 'adjustment',
            'points' => $data['points'],
            'description' => $data['description'],
            'created_by' => $request->user()->id,
        ]));
        return response()->json(['message' => 'Loyalty points adjusted.', 'transaction' => $entry], 201);
    }
}
