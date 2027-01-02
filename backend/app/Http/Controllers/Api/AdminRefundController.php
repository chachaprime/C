<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentRefundRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminRefundController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes','string','in:requested,processing,succeeded,failed'],
            'search' => ['sometimes','string','max:120'],
            'per_page' => ['sometimes','integer','min:1','max:100'],
        ]);
        return response()->json(PaymentRefundRequest::query()
            ->with(['order:id,order_number,user_id,payment_status','requester:id,name,email','paymentAttempt:id,provider_code,status,amount_minor,currency_code'])
            ->when($data['status'] ?? null, fn ($q,$v) => $q->where('status',$v))
            ->when($data['search'] ?? null, function($q,$term){$q->where(function($nested)use($term){$nested->where('refund_number','like',"%{$term}%")->orWhereHas('order',fn($order)=>$order->where('order_number','like',"%{$term}%"));});})
            ->latest('requested_at')->paginate($data['per_page'] ?? 25));
    }
}
