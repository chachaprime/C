<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerStoreCreditTransaction;
use App\Services\CustomerStoreCreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerStoreCreditController extends Controller
{
    public function index(Request $request, CustomerStoreCreditService $credits): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $balances = CustomerStoreCreditTransaction::query()->where('user_id',$userId)->selectRaw('currency_code, SUM(amount_minor) as balance_minor')->groupBy('currency_code')->get();
        return response()->json([
            'balances' => $balances,
            'transactions' => CustomerStoreCreditTransaction::query()->where('user_id',$userId)->with('order:id,order_number')->latest()->paginate(20),
        ]);
    }
}
