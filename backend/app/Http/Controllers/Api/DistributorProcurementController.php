<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DistributorProcurementController extends Controller
{
    public function suppliers(Request $request, Business $business): JsonResponse
    {
        $request->merge(['business_id' => $business->id]);
        return app(AdminSupplierPurchaseController::class)->suppliers($request);
    }

    public function purchaseOrders(Request $request, Business $business): JsonResponse
    {
        $request->merge(['business_id' => $business->id]);
        return app(AdminSupplierPurchaseController::class)->purchaseOrders($request);
    }

    public function storeSupplier(Request $request, Business $business): JsonResponse
    {
        $request->merge(['business_id' => $business->id]);
        return app(AdminSupplierPurchaseController::class)->storeSupplier($request);
    }

    public function storePurchaseOrder(Request $request, Business $business): JsonResponse
    {
        $request->merge(['business_id' => $business->id]);
        return app(AdminSupplierPurchaseController::class)->storePurchaseOrder($request);
    }

    public function approvePurchaseOrder(Request $request, Business $business, PurchaseOrder $purchaseOrder): JsonResponse
    {
        abort_unless((int) $purchaseOrder->business_id === (int) $business->id, 404);
        return app(AdminSupplierPurchaseController::class)->approvePurchaseOrder($request, $purchaseOrder);
    }

    public function receiveGoods(Request $request, Business $business, PurchaseOrder $purchaseOrder): JsonResponse
    {
        abort_unless((int) $purchaseOrder->business_id === (int) $business->id, 404);
        return app(AdminSupplierPurchaseController::class)->receiveGoods($request, $purchaseOrder);
    }
}
