<?php

use App\Models\Category;
use App\Models\City;
use App\Models\Country;
use App\Models\Product;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PortalApplicationController;
use App\Http\Controllers\Api\BusinessWorkspaceController;
use App\Http\Controllers\Api\CustomerAddressController;
use App\Http\Controllers\Api\CustomerOrderController;
use App\Http\Controllers\Api\CustomerPaymentAttemptController;
use App\Http\Controllers\Api\CustomerPaymentAttemptHistoryController;
use App\Http\Controllers\Api\SellerOrderController;
use App\Http\Controllers\Api\SellerProductController;
use App\Http\Controllers\Api\ProductLabelController;
use App\Http\Controllers\Api\SellerProductVariantController;
use App\Http\Controllers\Api\SellerProductPriceTierController;
use App\Http\Controllers\Api\SellerInventoryController;
use App\Http\Controllers\Api\FactoryProductionController;
use App\Http\Controllers\Api\FactoryDispatchController;
use App\Http\Controllers\Api\FactoryExportDocumentController;
use App\Http\Controllers\Api\FactoryExportClearanceController;
use App\Http\Controllers\Api\SellerWalletController;
use App\Http\Controllers\Api\WarehouseController;
use App\Http\Controllers\Api\WarehouseLocationController;
use App\Http\Controllers\Api\WarehouseSerialController;
use App\Http\Controllers\Api\DeliveryAssignmentController;
use App\Http\Controllers\Api\RiderManagementController;
use App\Http\Controllers\Api\DeliveryRateCardController;
use App\Http\Controllers\Api\DashboardMenuController;
use App\Http\Controllers\Api\DashboardNotificationController;
use App\Http\Controllers\Api\PermissionManagementController;
use App\Http\Controllers\Api\AdminBusinessController;
use App\Http\Controllers\Api\AdminActivityAuditController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AdminProductController;
use App\Http\Controllers\Api\AdminProductFeedbackController;
use App\Http\Controllers\Api\CustomerProductFeedbackController;
use App\Http\Controllers\Api\AdminCategoryController;
use App\Http\Controllers\Api\AdminCouponController;
use App\Http\Controllers\Api\AdminLoyaltyController;
use App\Http\Controllers\Api\CustomerLoyaltyController;
use App\Http\Controllers\Api\CustomerRefundController;
use App\Http\Controllers\Api\AdminRefundController;
use App\Http\Controllers\Api\CustomerStoreCreditController;
use App\Http\Controllers\Api\AdminStoreCreditController;
use App\Http\Controllers\Api\AdminOrderController;
use App\Http\Controllers\Api\AdminFinanceController;
use App\Http\Controllers\Api\AdminFinanceDashboardController;
use App\Http\Controllers\Api\AdminLocationController;
use App\Http\Controllers\Api\AdminMarketCoverageController;
use App\Http\Controllers\Api\AdminSellerSalesController;
use App\Http\Controllers\Api\AdminCommissionRuleController;
use App\Http\Controllers\Api\AdminRiderCommissionController;
use App\Http\Controllers\Api\RiderEarningsController;
use App\Http\Controllers\Api\RiderPayoutController;
use App\Http\Controllers\Api\AdminRiderPayoutController;
use App\Http\Controllers\Api\RiderStatementController;
use App\Http\Controllers\Api\RiderPerformanceController;
use App\Http\Controllers\Api\CustomerDeliveryRatingController;
use App\Http\Controllers\Api\AdminRiderDeliveryRatingController;
use App\Http\Controllers\Api\AdminRiderIncentiveController;
use App\Http\Controllers\Api\RiderIncentiveController;
use App\Http\Controllers\Api\RiderAttendanceController;
use App\Http\Controllers\Api\RiderSafetyController;
use App\Http\Controllers\Api\RiderComplianceController;
use App\Http\Controllers\Api\RiderFleetController;
use App\Http\Controllers\Api\AdminRiderStatementController;
use App\Http\Controllers\Api\AdminSellerAdjustmentController;
use App\Http\Controllers\Api\AdminSellerSettlementController;
use App\Http\Controllers\Api\AdminSellerPayoutController;
use App\Http\Controllers\Api\AdminPayoutReconciliationController;
use App\Http\Controllers\Api\AdminFinanceAuditController;
use App\Http\Controllers\Api\AdminPayFastReadinessController;
use App\Http\Controllers\Api\AdminPaymentProviderAccountController;
use App\Http\Controllers\Api\AdminPaymentOperationsController;
use App\Http\Controllers\Api\AdminProviderSettlementController;
use App\Http\Controllers\Api\AdminBankSettlementReconciliationController;
use App\Http\Controllers\Api\AdminGeneralLedgerController;
use App\Http\Controllers\Api\AdminOperatingExpenseController;
use App\Http\Controllers\Api\AdminOperatingProfitLossController;
use App\Http\Controllers\Api\AdminTrialBalanceController;
use App\Http\Controllers\Api\AdminReceivablesPayablesController;
use App\Http\Controllers\Api\AdminSupplierPurchaseController;
use App\Http\Controllers\Api\DistributorProcurementController;
use App\Http\Controllers\Api\DistributorNetworkController;
use App\Http\Controllers\Api\DistributorSalesController;
use App\Http\Controllers\Api\DistributorFinancialController;
use App\Http\Controllers\Api\RetailerWholesaleController;
use App\Http\Controllers\Api\B2bRfqController;
use App\Http\Controllers\Api\DistributorSalesDeliveryController;
use App\Http\Controllers\Api\DistributorSalesTargetController;
use App\Http\Controllers\Api\FranchiseApplicationController;
use App\Http\Controllers\Api\FranchiseManagementController;
use App\Http\Controllers\Api\FranchiseComplianceController;
use App\Http\Controllers\Api\AffiliateController;
use App\Http\Controllers\Api\PickupPointController;
use App\Http\Controllers\Api\InfluencerWorkspaceController;
use App\Http\Controllers\Api\AdminInventoryValuationController;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::middleware('auth:sanctum')->get('/dashboard/menus', [DashboardMenuController::class, 'index']);
    Route::middleware('auth:sanctum')->prefix('dashboard/notifications')->group(function (): void {
        Route::get('/', [DashboardNotificationController::class, 'index']);
        Route::patch('/{notification}/read', [DashboardNotificationController::class, 'markRead']);
        Route::patch('/read-all', [DashboardNotificationController::class, 'markAllRead']);
    });
    Route::middleware('auth:sanctum')->get('/seller/businesses', [BusinessWorkspaceController::class, 'index']);
    Route::middleware(['auth:sanctum', 'role:super_admin'])->prefix('admin/franchise-compliance')->group(function (): void {
        Route::get('/', [FranchiseComplianceController::class, 'adminIndex']);
        Route::post('/territories/{territory}/review', [FranchiseComplianceController::class, 'reviewTerritory']);
        Route::post('/documents/{document}/review', [FranchiseComplianceController::class, 'reviewDocument']);
        Route::get('/documents/{document}/download', [FranchiseComplianceController::class, 'downloadDocument']);
        Route::post('/agreements/{business}', [FranchiseComplianceController::class, 'publishAgreement']);
    });

    Route::middleware(['auth:sanctum', 'role:super_admin'])->prefix('admin/franchise-applications')->group(function (): void {
        Route::get('/', [FranchiseApplicationController::class, 'adminIndex']);
        Route::post('/{application}/review', [FranchiseApplicationController::class, 'review']);
    });

    Route::middleware(['auth:sanctum', 'role:super_admin'])->prefix('admin/portal-applications')->group(function (): void {
        Route::get('/', [PortalApplicationController::class, 'adminIndex']);
        Route::post('/{application}/review', [PortalApplicationController::class, 'review']);
        Route::post('/documents/{document}/review', [PortalApplicationController::class, 'reviewDocument']);
        Route::get('/documents/{document}/download', [PortalApplicationController::class, 'downloadDocument']);
    });

    Route::middleware('auth:sanctum')->prefix('portal-applications')->group(function (): void {
        Route::get('/mine', [PortalApplicationController::class, 'mine']);
        Route::post('/', [PortalApplicationController::class, 'store']);
        Route::post('/{application}/documents', [PortalApplicationController::class, 'uploadDocument']);
        Route::post('/{application}/submit', [PortalApplicationController::class, 'submit']);
        Route::get('/documents/{document}/download', [PortalApplicationController::class, 'downloadDocument']);
    });

    Route::middleware('auth:sanctum')->prefix('franchise-applications')->group(function (): void {
        Route::get('/mine', [FranchiseApplicationController::class, 'mine']);
        Route::post('/', [FranchiseApplicationController::class, 'store']);
    });

    Route::middleware(['auth:sanctum', 'role:super_admin'])->prefix('admin/access')->group(function (): void {
        Route::get('/roles-permissions', [PermissionManagementController::class, 'index']);
        Route::put('/roles/{role}/permissions', [PermissionManagementController::class, 'updateRolePermissions']);
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::get('/activity-audit', [AdminActivityAuditController::class, 'index']);
        Route::get('/businesses', [AdminBusinessController::class, 'index']);
        Route::post('/businesses/official-store', [AdminBusinessController::class, 'createOfficialStore']);
        Route::get('/categories', [AdminCategoryController::class, 'index']);
        Route::post('/categories', [AdminCategoryController::class, 'store']);
        Route::put('/categories/{category}', [AdminCategoryController::class, 'update']);
        Route::get('/products', [AdminProductController::class, 'index']);
        Route::post('/products/{product}/review', [AdminProductController::class, 'review']);
        Route::get('/refunds', [AdminRefundController::class, 'index']);
        Route::get('/store-credit', [AdminStoreCreditController::class, 'index']);
        Route::post('/store-credit/adjustments', [AdminStoreCreditController::class, 'adjust']);
        Route::get('/loyalty', [AdminLoyaltyController::class, 'index']);
        Route::put('/loyalty', [AdminLoyaltyController::class, 'update']);
        Route::post('/loyalty/adjustments', [AdminLoyaltyController::class, 'adjust']);
        Route::get('/coupons', [AdminCouponController::class, 'index']);
        Route::post('/coupons', [AdminCouponController::class, 'store']);
        Route::put('/coupons/{coupon}', [AdminCouponController::class, 'update']);
        Route::get('/product-reviews', [AdminProductFeedbackController::class, 'reviews']);
        Route::post('/product-reviews/{review}/moderate', [AdminProductFeedbackController::class, 'moderateReview']);
        Route::get('/product-reports', [AdminProductFeedbackController::class, 'reports']);
        Route::post('/product-reports/{report}/resolve', [AdminProductFeedbackController::class, 'resolveReport']);
        Route::get('/orders', [AdminOrderController::class, 'index']);
        Route::get('/orders/{order}/batch-traceability', [AdminOrderController::class, 'batchTraceability']);
        Route::get('/finance/summary', [AdminFinanceController::class, 'summary']);
        Route::get('/finance/dashboard', [AdminFinanceDashboardController::class, 'index']);
        Route::get('/locations/countries', [AdminLocationController::class, 'countries']);
        Route::post('/locations/countries', [AdminLocationController::class, 'storeCountry']);
        Route::put('/locations/countries/{country}', [AdminLocationController::class, 'updateCountry']);
        Route::get('/locations/cities', [AdminLocationController::class, 'cities']);
        Route::post('/locations/cities', [AdminLocationController::class, 'storeCity']);
        Route::put('/locations/cities/{city}', [AdminLocationController::class, 'updateCity']);
        Route::get('/market-coverage', [AdminMarketCoverageController::class, 'index']);
        Route::get('/seller-sales', [AdminSellerSalesController::class, 'index']);
        Route::get('/commission-rules', [AdminCommissionRuleController::class, 'index']);
        Route::get('/rider-commission-rules', [AdminRiderCommissionController::class, 'index']);
        Route::post('/rider-commission-rules', [AdminRiderCommissionController::class, 'store']);
        Route::patch('/rider-commission-rules/{rule}', [AdminRiderCommissionController::class, 'update']);
        Route::get('/rider-statements', [AdminRiderStatementController::class, 'index']);
        Route::get('/rider-delivery-ratings', [AdminRiderDeliveryRatingController::class, 'index']);
        Route::get('/rider-incentive-rules', [AdminRiderIncentiveController::class, 'rules']);
        Route::get('/rider-safety', [RiderSafetyController::class, 'adminIndex']);
        Route::post('/rider-safety/incidents/{incident}/acknowledge', [RiderSafetyController::class, 'acknowledge']);
        Route::post('/rider-safety/incidents/{incident}/resolve', [RiderSafetyController::class, 'resolve']);
        Route::get('/rider-compliance', [RiderComplianceController::class, 'adminIndex']);
        Route::get('/rider-fleet', [RiderFleetController::class, 'adminIndex']);
        Route::post('/rider-fleet/vehicles', [RiderFleetController::class, 'storeVehicle']);
        Route::patch('/rider-fleet/vehicles/{vehicle}', [RiderFleetController::class, 'updateVehicle']);
        Route::post('/rider-fleet/maintenance/{maintenance}/review', [RiderFleetController::class, 'reviewMaintenance']);
        Route::post('/rider-fleet/maintenance/{maintenance}/create-expense', [RiderFleetController::class, 'createOperatingExpenseFromMaintenance']);
        Route::post('/rider-fleet/fuel-logs/{fuelLog}/review', [RiderFleetController::class, 'reviewFuelLog']);
        Route::post('/rider-fleet/fuel-logs/{fuelLog}/create-expense', [RiderFleetController::class, 'createOperatingExpenseFromFuel']);
        Route::post('/rider-compliance/documents/{document}/review', [RiderComplianceController::class, 'reviewDocument']);
        Route::get('/rider-compliance/documents/{document}/download', [RiderComplianceController::class, 'downloadDocument']);
        Route::post('/rider-compliance/insurance/{policy}/review', [RiderComplianceController::class, 'reviewInsurance']);
        Route::post('/rider-compliance/claims/{claim}/review', [RiderComplianceController::class, 'reviewClaim']);
        Route::post('/rider-compliance/courses', [RiderComplianceController::class, 'createCourse']);
        Route::post('/rider-compliance/training/{record}/review', [RiderComplianceController::class, 'reviewTraining']);
        Route::post('/rider-compliance/inspections/{inspection}/review', [RiderComplianceController::class, 'reviewInspection']);
        Route::get('/rider-attendance/shifts', [RiderAttendanceController::class, 'adminIndex']);
        Route::get('/rider-attendance/shift-templates', [RiderAttendanceController::class, 'shiftTemplates']);
        Route::post('/rider-attendance/shift-templates', [RiderAttendanceController::class, 'createShiftTemplate']);
        Route::patch('/rider-attendance/shift-templates/{template}', [RiderAttendanceController::class, 'updateShiftTemplate']);
        Route::get('/rider-attendance/exceptions', [RiderAttendanceController::class, 'attendanceExceptions']);
        Route::get('/rider-attendance/payroll-summary', [RiderAttendanceController::class, 'payrollSummary']);
        Route::get('/rider-attendance/payroll-summary/export', [RiderAttendanceController::class, 'exportPayrollSummary']);
        Route::post('/rider-attendance/shifts', [RiderAttendanceController::class, 'createShift']);
        Route::patch('/rider-attendance/shifts/{shift}/cancel', [RiderAttendanceController::class, 'cancelShift']);
        Route::get('/rider-attendance/leave-requests', [RiderAttendanceController::class, 'leaveRequests']);
        Route::post('/rider-attendance/leave-requests/{leave}/review', [RiderAttendanceController::class, 'reviewLeave']);
        Route::get('/rider-attendance/report', [RiderAttendanceController::class, 'attendanceReport']);
        Route::post('/rider-incentive-rules', [AdminRiderIncentiveController::class, 'storeRule']);
        Route::patch('/rider-incentive-rules/{rule}', [AdminRiderIncentiveController::class, 'updateRule']);
        Route::post('/rider-incentive-rules/{rule}/evaluate', [AdminRiderIncentiveController::class, 'evaluate']);
        Route::get('/rider-incentive-awards', [AdminRiderIncentiveController::class, 'awards']);
        Route::post('/rider-incentive-awards/{award}/review', [AdminRiderIncentiveController::class, 'reviewAward']);
        Route::patch('/rider-delivery-ratings/{rating}', [AdminRiderDeliveryRatingController::class, 'moderate']);
        Route::get('/rider-payouts', [AdminRiderPayoutController::class, 'index']);
        Route::get('/rider-payouts/{payout}', [AdminRiderPayoutController::class, 'show']);
        Route::post('/rider-payouts/{payout}/review', [AdminRiderPayoutController::class, 'review']);
        Route::post('/rider-payouts/{payout}/processing', [AdminRiderPayoutController::class, 'processing']);
        Route::post('/rider-payouts/{payout}/paid', [AdminRiderPayoutController::class, 'paid']);
        Route::get('/rider-payout-methods', [AdminRiderPayoutController::class, 'methods']);
        Route::post('/rider-payout-methods/{method}/review', [AdminRiderPayoutController::class, 'reviewMethod']);
        Route::get('/rider-payout-settings', [AdminRiderPayoutController::class, 'settings']);
        Route::put('/rider-payout-settings', [AdminRiderPayoutController::class, 'saveSetting']);
        Route::post('/commission-rules', [AdminCommissionRuleController::class, 'store']);
        Route::put('/commission-rules/{commissionRule}/status', [AdminCommissionRuleController::class, 'updateStatus']);
        Route::get('/commission-preview', [AdminCommissionRuleController::class, 'preview']);
        Route::get('/commission-preview/export', [AdminCommissionRuleController::class, 'exportPreview']);
        Route::get('/seller-adjustments', [AdminSellerAdjustmentController::class, 'index' ]);
        Route::get('/seller-settlement-preview', [AdminSellerSettlementController::class, 'index']);
        Route::get('/seller-payouts', [AdminSellerPayoutController::class, 'index']);
        Route::get('/payout-reconciliation', [AdminPayoutReconciliationController::class, 'index']);
        Route::get('/seller-payouts/{sellerPayoutRequest}', [AdminSellerPayoutController::class, 'show']);
        Route::post('/seller-payouts/{sellerPayoutRequest}/review', [AdminSellerPayoutController::class, 'review']);
        Route::post('/seller-payouts/{sellerPayoutRequest}/processing', [AdminSellerPayoutController::class, 'markProcessing']);
        Route::get('/finance-audit', [AdminFinanceAuditController::class, 'index']);
        Route::get('/payments/payfast/readiness', [AdminPayFastReadinessController::class, 'show']);
        Route::get('/payment-provider-accounts', [AdminPaymentProviderAccountController::class, 'index']);
        Route::post('/payment-provider-accounts', [AdminPaymentProviderAccountController::class, 'store']);
        Route::patch('/payment-provider-accounts/{paymentProviderAccount}', [AdminPaymentProviderAccountController::class, 'update']);
        Route::get('/payment-operations/attempts', [AdminPaymentOperationsController::class, 'attempts']);
        Route::get('/payment-operations/refunds', [AdminPaymentOperationsController::class, 'refunds']);
        Route::get('/provider-settlements', [AdminProviderSettlementController::class, 'index']);
        Route::post('/provider-settlements/import', [AdminProviderSettlementController::class, 'import']);
        Route::get('/provider-settlements/{batch}', [AdminProviderSettlementController::class, 'show']);
        Route::get('/bank-settlements', [AdminBankSettlementReconciliationController::class, 'index']);
        Route::post('/bank-settlements/import', [AdminBankSettlementReconciliationController::class, 'import']);
        Route::get('/bank-settlements/{batch}', [AdminBankSettlementReconciliationController::class, 'show']);
        Route::get('/general-ledger', [AdminGeneralLedgerController::class, 'index']);
        Route::get('/trial-balance', [AdminTrialBalanceController::class, 'index']);
        Route::get('/receivables-payables', [AdminReceivablesPayablesController::class, 'index']);
        Route::get('/stock-batches', [AdminSupplierPurchaseController::class, 'stockBatches']);
        Route::get('/suppliers', [AdminSupplierPurchaseController::class, 'suppliers']);
        Route::post('/suppliers', [AdminSupplierPurchaseController::class, 'storeSupplier']);
        Route::post('/suppliers/{supplier}/review', [AdminSupplierPurchaseController::class, 'reviewSupplier']);
        Route::get('/purchase-orders', [AdminSupplierPurchaseController::class, 'purchaseOrders']);
        Route::post('/purchase-orders', [AdminSupplierPurchaseController::class, 'storePurchaseOrder']);
        Route::post('/purchase-orders/{purchaseOrder}/approve', [AdminSupplierPurchaseController::class, 'approvePurchaseOrder']);
        Route::post('/purchase-orders/{purchaseOrder}/goods-receipts', [AdminSupplierPurchaseController::class, 'receiveGoods']);
        Route::get('/supplier-purchase-returns', [AdminSupplierPurchaseController::class, 'supplierPurchaseReturns']);
        Route::post('/supplier-purchase-returns', [AdminSupplierPurchaseController::class, 'createSupplierPurchaseReturn']);
        Route::post('/supplier-purchase-returns/{supplierReturn}/review', [AdminSupplierPurchaseController::class, 'reviewSupplierPurchaseReturn']);
        Route::get('/supplier-procurement-analytics', [AdminSupplierPurchaseController::class, 'supplierProcurementAnalytics']);
        Route::get('/supplier-performance-scorecard', [AdminSupplierPurchaseController::class, 'supplierPerformanceScorecard']);
        Route::get('/supplier-compliance-risk', [AdminSupplierPurchaseController::class, 'supplierComplianceRisk']);
        Route::get('/supplier-compliance-documents', [AdminSupplierPurchaseController::class, 'supplierComplianceDocuments']);
        Route::post('/supplier-compliance-documents', [AdminSupplierPurchaseController::class, 'uploadSupplierComplianceDocument']);
        Route::post('/supplier-compliance-documents/{document}/review', [AdminSupplierPurchaseController::class, 'reviewSupplierComplianceDocument']);
        Route::get('/supplier-compliance-documents/{document}/download', [AdminSupplierPurchaseController::class, 'downloadSupplierComplianceDocument']);
        Route::get('/supplier-contracts', [AdminSupplierPurchaseController::class, 'supplierContracts']);
        Route::post('/supplier-contracts', [AdminSupplierPurchaseController::class, 'createSupplierContract']);
        Route::post('/supplier-contracts/{contract}/submit', [AdminSupplierPurchaseController::class, 'submitSupplierContract']);
        Route::post('/supplier-contracts/{contract}/review', [AdminSupplierPurchaseController::class, 'reviewSupplierContract']);
        Route::post('/supplier-contracts/{contract}/terminate', [AdminSupplierPurchaseController::class, 'terminateSupplierContract']);
        Route::get('/supplier-quality-claims', [AdminSupplierPurchaseController::class, 'supplierQualityClaims']);
        Route::post('/supplier-quality-claims', [AdminSupplierPurchaseController::class, 'createSupplierQualityClaim']);
        Route::post('/supplier-quality-claims/{claim}/review', [AdminSupplierPurchaseController::class, 'reviewSupplierQualityClaim']);
        Route::post('/supplier-quality-claims/{claim}/resolve', [AdminSupplierPurchaseController::class, 'resolveSupplierQualityClaim']);
        Route::get('/supplier-payment-import-rows', [AdminSupplierPurchaseController::class, 'supplierPaymentImportRows']);
        Route::get('/inventory-valuation', [AdminInventoryValuationController::class, 'index']);
        Route::get('/supplier-invoices', [AdminSupplierPurchaseController::class, 'supplierInvoices']);
        Route::post('/supplier-invoices', [AdminSupplierPurchaseController::class, 'storeSupplierInvoice']);
        Route::post('/supplier-invoices/{supplierInvoice}/review', [AdminSupplierPurchaseController::class, 'reviewSupplierInvoice']);
        Route::post('/supplier-invoices/payments/import', [AdminSupplierPurchaseController::class, 'importSupplierPayments']);
        Route::get('/operating-expenses', [AdminOperatingExpenseController::class, 'index']);
        Route::get('/operating-profit-loss', [AdminOperatingProfitLossController::class, 'index']);
        Route::post('/operating-expenses', [AdminOperatingExpenseController::class, 'store']);
        Route::post('/operating-expenses/bank-payments/import', [AdminOperatingExpenseController::class, 'importBankPayments']);
        Route::post('/operating-expenses/{expense}/review', [AdminOperatingExpenseController::class, 'review']);
        Route::post('/operating-expenses/{expense}/payment-evidence', [AdminOperatingExpenseController::class, 'recordPayment']);
        Route::get('/seller-settlement-preview/export', [AdminSellerSettlementController::class, 'export']);
        Route::post('/seller-adjustments', [AdminSellerAdjustmentController::class, 'store']);
        Route::post('/seller-adjustments/{sellerAdjustment}/review', [AdminSellerAdjustmentController::class, 'review']);
    });

    Route::prefix('auth')->group(function (): void {
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
        Route::post('/verify-email', [AuthController::class, 'verifyEmail'])->middleware('throttle:6,1');
        Route::post('/resend-email-code', [AuthController::class, 'resendEmailCode'])->middleware('throttle:3,1');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

        Route::middleware('auth:sanctum')->group(function (): void {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    Route::get('/public/shipments/{trackingCode}', [FactoryDispatchController::class, 'publicTrack'])->middleware('throttle:30,1');

    Route::middleware('auth:sanctum')->prefix('customer')->group(function (): void {
        Route::get('/refunds', [CustomerRefundController::class, 'index']);
        Route::get('/store-credit', [CustomerStoreCreditController::class, 'index']);
        Route::post('/orders/{order}/refunds', [CustomerRefundController::class, 'store']);
        Route::get('/loyalty', [CustomerLoyaltyController::class, 'index']);
        Route::get('/addresses', [CustomerAddressController::class, 'index']);
        Route::post('/addresses', [CustomerAddressController::class, 'store']);
        Route::put('/addresses/{address}', [CustomerAddressController::class, 'update']);
        Route::delete('/addresses/{address}', [CustomerAddressController::class, 'destroy']);
        Route::get('/orders', [CustomerOrderController::class, 'index']);
        Route::post('/checkout-quote', [CustomerOrderController::class, 'quote'])->middleware('throttle:20,1');
        Route::post('/orders', [CustomerOrderController::class, 'store'])->middleware('throttle:10,1');
        Route::get('/orders/{order}', [CustomerOrderController::class, 'show']);
        Route::post('/orders/{order}/delivery-ratings', [CustomerDeliveryRatingController::class, 'store'])->middleware('throttle:5,1');
        Route::post('/products/{product}/reviews', [CustomerProductFeedbackController::class, 'review'])->middleware('throttle:5,1');
        Route::post('/products/{product}/reports', [CustomerProductFeedbackController::class, 'report'])->middleware('throttle:5,1');
        Route::post('/orders/{order}/payment-attempts', [CustomerPaymentAttemptController::class, 'store'])->middleware('throttle:5,1');
        Route::get('/orders/{order}/payment-attempts', [CustomerPaymentAttemptHistoryController::class, 'index']);
    });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/wallet')
        ->group(function (): void {
            Route::get('/', [SellerWalletController::class, 'index'])->middleware('business.permission:payments.view');
            Route::get('/{wallet}/entries', [SellerWalletController::class, 'entries'])->middleware('business.permission:payments.view');
            Route::get('/payout-requests', [SellerWalletController::class, 'payouts'])->middleware('business.permission:payments.view');
            Route::post('/payout-requests', [SellerWalletController::class, 'requestPayout'])->middleware('business.permission:wallet.withdraw');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/warehouses')
        ->group(function (): void {
            Route::get('/', [WarehouseController::class, 'index'])->middleware('business.permission:inventory.view');
            Route::get('/serials', [WarehouseSerialController::class, 'index'])->middleware('business.permission:inventory.view');
            Route::post('/serials/register-opening-stock', [WarehouseSerialController::class, 'registerOpeningStock'])->middleware('business.permission:inventory.manage');
            Route::get('/movements', [WarehouseController::class, 'movementReport'])->middleware('business.permission:inventory.view');
            Route::get('/locations', [WarehouseLocationController::class, 'index'])->middleware('business.permission:inventory.view');
            Route::post('/locations', [WarehouseLocationController::class, 'store'])->middleware('business.permission:inventory.manage');
            Route::post('/{warehouse}/batches/{batch}/putaway', [WarehouseLocationController::class, 'putaway'])->middleware('business.permission:inventory.manage');
            Route::get('/movements/export', [WarehouseController::class, 'exportMovementReport'])->middleware('business.permission:inventory.view');
            Route::get('/audits', [WarehouseController::class, 'audits'])->middleware('business.permission:inventory.view');
            Route::post('/audits', [WarehouseController::class, 'startAudit'])->middleware('business.permission:inventory.manage');
            Route::get('/audits/{audit}', [WarehouseController::class, 'showAudit'])->middleware('business.permission:inventory.view');
            Route::patch('/audits/{audit}/items/{item}', [WarehouseController::class, 'countAuditItem'])->middleware('business.permission:inventory.manage');
            Route::post('/audits/{audit}/complete', [WarehouseController::class, 'completeAudit'])->middleware('business.permission:inventory.approve');
            Route::post('/', [WarehouseController::class, 'store'])->middleware('business.permission:inventory.manage');
            Route::post('/transfers', [WarehouseController::class, 'requestTransfer'])->middleware('business.permission:inventory.manage');
            Route::patch('/transfers/{transfer}/review', [WarehouseController::class, 'reviewTransfer'])->middleware('business.permission:inventory.approve');
            Route::post('/transfers/{transfer}/dispatch', [WarehouseController::class, 'dispatchTransfer'])->middleware('business.permission:inventory.manage');
            Route::post('/transfers/{transfer}/receive', [WarehouseController::class, 'receiveTransfer'])->middleware('business.permission:inventory.manage');
            Route::post('/transfers/{transfer}/resolve-discrepancy', [WarehouseController::class, 'resolveTransferDiscrepancy'])->middleware('business.permission:inventory.approve');
            Route::post('/{warehouse}/returns', [WarehouseController::class, 'returnDispatch'])->middleware('business.permission:inventory.manage');
            Route::get('/{warehouse}/return-inspections', [WarehouseController::class, 'returnInspections'])->middleware('business.permission:inventory.view');
            Route::post('/{warehouse}/return-inspections', [WarehouseController::class, 'createReturnInspection'])->middleware('business.permission:inventory.manage');
            Route::patch('/{warehouse}/return-inspections/{inspection}/review', [WarehouseController::class, 'reviewReturnInspection'])->middleware('business.permission:inventory.approve');
            Route::post('/{warehouse}/products/{product}/variants/{variant}/movement', [WarehouseController::class, 'moveVariant'])->middleware('business.permission:inventory.manage');
            Route::post('/{warehouse}/products/{product}/movement', [WarehouseController::class, 'move'])->middleware('business.permission:inventory.manage');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/franchise')
        ->group(function (): void {
            Route::get('/', [FranchiseManagementController::class, 'index'])->middleware('business.permission:franchise.branches.view');
            Route::get('/compliance', [FranchiseComplianceController::class, 'index'])->middleware('business.permission:franchise.compliance.view');
            Route::post('/territories', [FranchiseComplianceController::class, 'storeTerritory'])->middleware('business.permission:franchise.territories.manage');
            Route::put('/branches/{branch}/territory', [FranchiseComplianceController::class, 'assignBranchTerritory'])->middleware('business.permission:franchise.territories.manage');
            Route::post('/compliance/documents', [FranchiseComplianceController::class, 'uploadDocument'])->middleware('business.permission:franchise.compliance.manage');
            Route::get('/compliance/documents/{document}/download', [FranchiseComplianceController::class, 'downloadBusinessDocument'])->middleware('business.permission:franchise.compliance.view');
            Route::post('/agreements/{agreement}/accept', [FranchiseComplianceController::class, 'acceptAgreement'])->middleware('business.permission:franchise.agreements.accept');
            Route::post('/branches', [FranchiseManagementController::class, 'storeBranch'])->middleware('business.permission:franchise.branches.manage');
            Route::get('/branches/{branch}/verified-sales', [FranchiseManagementController::class, 'branchVerifiedSalesReport'])->middleware('business.permission:franchise.branches.view');
            Route::get('/branches/{branch}/operations-summary', [FranchiseManagementController::class, 'branchOperationsSummary'])->middleware('business.permission:franchise.branches.view');
            Route::get('/branches/{branch}/inventory', [FranchiseManagementController::class, 'branchInventory'])->middleware('business.permission:franchise.branches.view');
            Route::get('/branches/{branch}/transfers', [FranchiseManagementController::class, 'branchTransfers'])->middleware('business.permission:franchise.branches.view');
            Route::post('/branches/{branch}/transfers/{transfer}/receive', [FranchiseManagementController::class, 'receiveBranchTransfer'])->middleware('business.permission:franchise.inventory.manage');
            Route::get('/branches/{branch}/replenishment-requests', [FranchiseManagementController::class, 'branchReplenishmentRequests'])->middleware('business.permission:franchise.branches.view');
            Route::post('/branches/{branch}/replenishment-requests', [FranchiseManagementController::class, 'createBranchReplenishmentRequest'])->middleware('business.permission:franchise.inventory.manage');
            Route::put('/branches/{branch}/replenishment-requests/{replenishment}/review', [FranchiseManagementController::class, 'reviewBranchReplenishmentRequest'])->middleware('business.permission:franchise.branches.manage');
            Route::patch('/branches/{branch}/inventory/products/{product}/reorder-level', [FranchiseManagementController::class, 'updateBranchProductReorderLevel'])->middleware('business.permission:franchise.inventory.manage');
            Route::patch('/branches/{branch}/inventory/products/{product}/variants/{variant}/reorder-level', [FranchiseManagementController::class, 'updateBranchVariantReorderLevel'])->middleware('business.permission:franchise.inventory.manage');
            Route::get('/branches/{branch}/inventory/audits', [FranchiseManagementController::class, 'branchInventoryAudits'])->middleware('business.permission:franchise.branches.view');
            Route::post('/branches/{branch}/inventory/audits', [FranchiseManagementController::class, 'startBranchInventoryAudit'])->middleware('business.permission:franchise.inventory.manage');
            Route::get('/branches/{branch}/inventory/audits/{audit}', [FranchiseManagementController::class, 'showBranchInventoryAudit'])->middleware('business.permission:franchise.branches.view');
            Route::patch('/branches/{branch}/inventory/audits/{audit}/items/{item}', [FranchiseManagementController::class, 'countBranchInventoryAuditItem'])->middleware('business.permission:franchise.inventory.manage');
            Route::post('/branches/{branch}/inventory/audits/{audit}/complete', [FranchiseManagementController::class, 'completeBranchInventoryAudit'])->middleware('business.permission:franchise.branches.manage');
            Route::post('/branches/{branch}/inventory/products/{product}/movement', [FranchiseManagementController::class, 'moveBranchProduct'])->middleware('business.permission:franchise.inventory.manage');
            Route::post('/branches/{branch}/inventory/products/{product}/variants/{variant}/movement', [FranchiseManagementController::class, 'moveBranchVariant'])->middleware('business.permission:franchise.inventory.manage');
            Route::get('/branches/{branch}/staff', [FranchiseManagementController::class, 'branchStaff'])->middleware('business.permission:franchise.branches.view');
            Route::get('/branches/{branch}/attendance', [FranchiseManagementController::class, 'branchAttendance'])->middleware('business.permission:franchise.branches.view');
            Route::get('/branches/{branch}/attendance-summary', [FranchiseManagementController::class, 'branchAttendanceSummary'])->middleware('business.permission:franchise.branches.view');
            Route::get('/branches/{branch}/attendance-summary/export', [FranchiseManagementController::class, 'exportBranchAttendanceSummary'])->middleware('business.permission:franchise.branches.view');
            Route::get('/branches/{branch}/payroll-runs', [FranchiseManagementController::class, 'branchPayrollRuns'])->middleware('business.permission:franchise.branches.manage');
            Route::post('/branches/{branch}/payroll-runs/prepare', [FranchiseManagementController::class, 'prepareBranchPayroll'])->middleware('business.permission:franchise.branches.manage');
            Route::get('/branches/{branch}/leave-requests', [FranchiseManagementController::class, 'branchLeaveRequests'])->middleware('business.permission:franchise.branches.view');
            Route::post('/branches/{branch}/leave-requests', [FranchiseManagementController::class, 'requestBranchLeave'])->middleware('business.permission:franchise.branches.view');
            Route::put('/branches/{branch}/leave-requests/{leave}/review', [FranchiseManagementController::class, 'reviewBranchLeave'])->middleware('business.permission:franchise.branches.manage');
            Route::get('/branches/{branch}/shifts', [FranchiseManagementController::class, 'branchShifts'])->middleware('business.permission:franchise.branches.view');
            Route::post('/branches/{branch}/shifts', [FranchiseManagementController::class, 'createBranchShift'])->middleware('business.permission:franchise.branches.manage');
            Route::post('/branches/{branch}/shifts/{shift}/check-in', [FranchiseManagementController::class, 'checkInBranchShift'])->middleware('business.permission:franchise.branches.view');
            Route::post('/branches/{branch}/attendance/{attendance}/check-out', [FranchiseManagementController::class, 'checkOutBranchShift'])->middleware('business.permission:franchise.branches.view');
            Route::post('/branches/{branch}/staff', [FranchiseManagementController::class, 'assignBranchStaff'])->middleware('business.permission:franchise.branches.manage');
            Route::put('/branches/{branch}/manager', [FranchiseManagementController::class, 'assignManager'])->middleware('business.permission:franchise.branches.manage');
            Route::put('/royalty-policy', [FranchiseManagementController::class, 'updateRoyaltyPolicy'])->middleware('business.permission:franchise.royalties.manage');
            Route::post('/royalty-declarations', [FranchiseManagementController::class, 'storeRoyaltyDeclaration'])->middleware('business.permission:franchise.royalties.submit');
            Route::post('/royalty-declarations/{declaration}/review', [FranchiseManagementController::class, 'reviewRoyaltyDeclaration'])->middleware('business.permission:franchise.royalties.manage');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/sales-targets')
        ->group(function (): void {
            Route::get('/', [DistributorSalesTargetController::class, 'index'])->middleware('business.permission:sales_targets.view');
            Route::get('/territory-report', [DistributorSalesTargetController::class, 'territoryReport'])->middleware('business.permission:sales_targets.view');
            Route::post('/', [DistributorSalesTargetController::class, 'store'])->middleware('business.permission:sales_targets.manage');
            Route::patch('/{target}/status', [DistributorSalesTargetController::class, 'updateStatus'])->middleware('business.permission:sales_targets.manage');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/distributor-deliveries')
        ->group(function (): void {
            Route::get('/', [DistributorSalesDeliveryController::class, 'index'])->middleware('business.permission:shipments.view');
            Route::post('/orders/{order}/assign', [DistributorSalesDeliveryController::class, 'assign'])->middleware('business.permission:shipments.manage');
        });
    Route::middleware('auth:sanctum')->get('/rider/distributor-deliveries', [DistributorSalesDeliveryController::class, 'myDeliveries']);
    Route::middleware('auth:sanctum')->patch('/rider/distributor-deliveries/{delivery}/status', [DistributorSalesDeliveryController::class, 'updateStatus']);
    Route::middleware('auth:sanctum')->post('/rider/distributor-deliveries/{delivery}/proof', [DistributorSalesDeliveryController::class, 'submitProof']);


    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/distributor-finance')
        ->group(function (): void {
            Route::get('/expenses', [DistributorFinancialController::class, 'expenses'])->middleware('business.permission:expenses.view');
            Route::post('/expenses', [DistributorFinancialController::class, 'store'])->middleware('business.permission:expenses.manage');
            Route::post('/expenses/{expense}/review', [DistributorFinancialController::class, 'review'])->middleware('business.permission:expenses.manage');
            Route::get('/supplier-payables', [DistributorFinancialController::class, 'supplierPayables'])->middleware('business.permission:expenses.view');
            Route::get('/bank-cash-outflows', [DistributorFinancialController::class, 'bankCashOutflows'])->middleware('business.permission:expenses.view');
            Route::get('/monthly-statements', [DistributorFinancialController::class, 'monthlyStatements'])->middleware('business.permission:expenses.view');
            Route::get('/inventory-valuation', [DistributorFinancialController::class, 'inventoryValuation'])->middleware('business.permission:inventory.view');
            Route::get('/profit-loss', [DistributorFinancialController::class, 'profitLoss'])->middleware('business.permission:expenses.view');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/distributor-sales')
        ->group(function (): void {
            Route::get('/orders', [DistributorSalesController::class, 'index'])->middleware('business.permission:orders.view');
            Route::get('/financial-summary', [DistributorSalesController::class, 'financialSummary'])->middleware('business.permission:orders.view');
            Route::get('/retailer-performance', [DistributorSalesController::class, 'retailerPerformance'])->middleware('business.permission:orders.view');
            Route::get('/credit-risk', [DistributorSalesController::class, 'creditRisk'])->middleware('business.permission:orders.view');
            Route::get('/payment-receipts', [DistributorSalesController::class, 'retailerPaymentHistory'])->middleware('business.permission:orders.view');
            Route::get('/payment-reconciliation', [DistributorSalesController::class, 'retailerPaymentReconciliationQueue'])->middleware('business.permission:orders.view');
            Route::get('/recovery-activities', [DistributorSalesController::class, 'retailerRecoveryActivities'])->middleware('business.permission:orders.view');
            Route::post('/retailers/{retailer}/recovery-activities', [DistributorSalesController::class, 'storeRetailerRecoveryActivity'])->middleware('business.permission:orders.manage');
            Route::post('/recovery-activities/{activity}/close', [DistributorSalesController::class, 'closeRetailerRecoveryActivity'])->middleware('business.permission:orders.manage');
            Route::post('/payment-receipts/{receipt}/reconcile', [DistributorSalesController::class, 'reconcileRetailerPayment'])->middleware('business.permission:orders.manage');
            Route::post('/retailers/{retailer}/payments', [DistributorSalesController::class, 'collectRetailerPayment'])->middleware('business.permission:orders.manage');
            Route::post('/orders', [DistributorSalesController::class, 'store'])->middleware('business.permission:orders.manage');
            Route::post('/orders/{order}/approve', [DistributorSalesController::class, 'approve'])->middleware('business.permission:orders.manage');
            Route::post('/orders/{order}/confirm-prepayment', [DistributorSalesController::class, 'confirmPrepayment'])->middleware('business.permission:orders.manage');
            Route::post('/orders/{order}/dispatch', [DistributorSalesController::class, 'dispatch'])->middleware('business.permission:orders.manage');
            Route::post('/orders/{order}/cancel', [DistributorSalesController::class, 'cancel'])->middleware('business.permission:orders.manage');
            Route::put('/retailers/{retailer}/credit-facility', [DistributorSalesController::class, 'updateCredit'])->middleware('business.permission:retailers.manage');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/b2b-rfqs')
        ->group(function (): void {
            Route::get('/', [B2bRfqController::class, 'index'])->middleware('business.permission:orders.view');
            Route::post('/', [B2bRfqController::class, 'store'])->middleware('business.permission:orders.manage');
            Route::get('/{rfq}', [B2bRfqController::class, 'show'])->middleware('business.permission:orders.view');
            Route::post('/{rfq}/quotes', [B2bRfqController::class, 'submitQuote'])->middleware('business.permission:orders.manage');
            Route::post('/{rfq}/messages', [B2bRfqController::class, 'message'])->middleware('business.permission:orders.manage');
            Route::post('/{rfq}/quotes/{quote}/accept', [B2bRfqController::class, 'acceptQuote'])->middleware('business.permission:orders.manage');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/retailer-wholesale')
        ->group(function (): void {
            Route::get('/orders', [RetailerWholesaleController::class, 'index'])->middleware('business.permission:orders.view');
            Route::post('/orders/{order}/reorder', [RetailerWholesaleController::class, 'reorder'])->middleware('business.permission:orders.manage');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/distributor-network')
        ->group(function (): void {
            Route::get('/', [DistributorNetworkController::class, 'index'])->middleware('business.permission:territories.view');
            Route::post('/territories', [DistributorNetworkController::class, 'storeTerritory'])->middleware('business.permission:territories.manage');
            Route::post('/retailers', [DistributorNetworkController::class, 'storeRetailer'])->middleware('business.permission:retailers.manage');
            Route::post('/retailers/{retailer}/review', [DistributorNetworkController::class, 'reviewRetailer'])->middleware('business.permission:retailers.approve');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/procurement')
        ->group(function (): void {
            Route::get('/suppliers', [DistributorProcurementController::class, 'suppliers'])->middleware('business.permission:procurement.view');
            Route::post('/suppliers', [DistributorProcurementController::class, 'storeSupplier'])->middleware('business.permission:procurement.manage');
            Route::get('/purchase-orders', [DistributorProcurementController::class, 'purchaseOrders'])->middleware('business.permission:procurement.view');
            Route::post('/purchase-orders', [DistributorProcurementController::class, 'storePurchaseOrder'])->middleware('business.permission:procurement.manage');
            Route::post('/purchase-orders/{purchaseOrder}/approve', [DistributorProcurementController::class, 'approvePurchaseOrder'])->middleware('business.permission:procurement.approve');
            Route::post('/purchase-orders/{purchaseOrder}/goods-receipts', [DistributorProcurementController::class, 'receiveGoods'])->middleware('business.permission:inventory.manage');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/production')
        ->group(function (): void {
            Route::get('/dashboard', [FactoryProductionController::class, 'dashboard'])->middleware('business.permission:production.view');
            Route::get('/analytics', [FactoryProductionController::class, 'analytics'])->middleware('business.permission:production.view');
            Route::get('/workforce', [FactoryProductionController::class, 'workforce'])->middleware('business.permission:production.view');
            Route::post('/workforce', [FactoryProductionController::class, 'storeWorkforceMember'])->middleware('business.permission:production.manage');
            Route::post('/workforce/shifts', [FactoryProductionController::class, 'assignWorkforceShift'])->middleware('business.permission:production.manage');
            Route::get('/workforce/attendance-leave', [FactoryProductionController::class, 'workforceAttendance'])->middleware('business.permission:production.view');
            Route::get('/workforce/performance', [FactoryProductionController::class, 'workforcePerformance'])->middleware('business.permission:production.view');
            Route::post('/workforce/attendance', [FactoryProductionController::class, 'recordWorkforceAttendance'])->middleware('business.permission:production.manage');
            Route::post('/workforce/leave-requests', [FactoryProductionController::class, 'storeWorkforceLeave'])->middleware('business.permission:production.manage');
            Route::post('/workforce/leave-requests/{leaveRequest}/review', [FactoryProductionController::class, 'reviewWorkforceLeave'])->middleware('business.permission:production.approve');
            Route::get('/machines', [FactoryProductionController::class, 'machines'])->middleware('business.permission:production.view');
            Route::post('/machines', [FactoryProductionController::class, 'storeMachine'])->middleware('business.permission:production.manage');
            Route::get('/materials', [FactoryProductionController::class, 'materials'])->middleware('business.permission:production.view');
            Route::post('/materials', [FactoryProductionController::class, 'storeMaterial'])->middleware('business.permission:production.manage');
            Route::post('/materials/{material}/movement', [FactoryProductionController::class, 'moveMaterial'])->middleware('business.permission:production.manage');
            Route::get('/work-orders', [FactoryProductionController::class, 'workOrders'])->middleware('business.permission:production.view');
            Route::post('/work-orders', [FactoryProductionController::class, 'storeWorkOrder'])->middleware('business.permission:production.manage');
            Route::post('/work-orders/{workOrder}/issue-materials', [FactoryProductionController::class, 'issueWorkOrderMaterials'])->middleware('business.permission:production.manage');
            Route::post('/work-orders/{workOrder}/machine-assignments', [FactoryProductionController::class, 'assignMachine'])->middleware('business.permission:production.manage');
            Route::get('/work-orders/{workOrder}/costs', [FactoryProductionController::class, 'workOrderCosts'])->middleware('business.permission:production.view');
            Route::post('/work-orders/{workOrder}/costs', [FactoryProductionController::class, 'storeWorkOrderCost'])->middleware('business.permission:production.manage');
            Route::get('/production-batches', [FactoryProductionController::class, 'productionBatches'])->middleware('business.permission:production.view');
            Route::get('/production-batches/lookup/{batchCode}', [FactoryProductionController::class, 'productionBatchByCode'])->middleware('business.permission:production.view');
            Route::get('/production-batches/{batch}', [FactoryProductionController::class, 'productionBatch'])->middleware('business.permission:production.view');
            Route::post('/work-orders/{workOrder}/batches', [FactoryProductionController::class, 'storeProductionBatch'])->middleware('business.permission:production.approve');
            Route::get('/quality-inspections', [FactoryProductionController::class, 'qualityInspections'])->middleware('business.permission:production.view');
            Route::post('/work-orders/{workOrder}/quality-inspections', [FactoryProductionController::class, 'storeQualityInspection'])->middleware('business.permission:production.approve');
            Route::post('/quality-inspections/{inspection}/defects', [FactoryProductionController::class, 'storeQualityDefect'])->middleware('business.permission:production.approve');
            Route::patch('/quality-defects/{defect}/resolve', [FactoryProductionController::class, 'resolveQualityDefect'])->middleware('business.permission:production.approve');
            Route::post('/work-orders/{workOrder}/quality-review', [FactoryProductionController::class, 'reviewQuality'])->middleware('business.permission:production.approve');
            Route::post('/work-orders/{workOrder}/receive-finished-goods', [FactoryProductionController::class, 'receiveFinishedGoods'])->middleware('business.permission:inventory.manage');
            Route::get('/dispatches', [FactoryDispatchController::class, 'index'])->middleware('business.permission:inventory.view');
            Route::get('/dispatches/analytics', [FactoryDispatchController::class, 'analytics'])->middleware('business.permission:inventory.view');
            Route::get('/dispatches/{dispatch}', [FactoryDispatchController::class, 'show'])->middleware('business.permission:inventory.view');
            Route::post('/dispatches', [FactoryDispatchController::class, 'store'])->middleware('business.permission:inventory.manage');
            Route::patch('/dispatches/{dispatch}/status', [FactoryDispatchController::class, 'updateStatus'])->middleware('business.permission:inventory.manage');
            Route::get('/export-documents', [FactoryExportDocumentController::class, 'index'])->middleware('business.permission:inventory.view');
            Route::get('/export-documents/{document}', [FactoryExportDocumentController::class, 'show'])->middleware('business.permission:inventory.view');
            Route::post('/export-documents', [FactoryExportDocumentController::class, 'store'])->middleware('business.permission:inventory.manage');
            Route::post('/export-documents/{document}/certificate-of-origin', [FactoryExportDocumentController::class, 'storeCertificateOfOrigin'])->middleware('business.permission:inventory.manage');
            Route::get('/export-clearance', [FactoryExportClearanceController::class, 'index'])->middleware('business.permission:inventory.view');
            Route::get('/export-operations', [FactoryExportClearanceController::class, 'exportOperations'])->middleware('business.permission:inventory.view');
            Route::post('/export-clearance', [FactoryExportClearanceController::class, 'store'])->middleware('business.permission:inventory.manage');
            Route::patch('/export-clearance/{record}/status', [FactoryExportClearanceController::class, 'updateStatus'])->middleware('business.permission:inventory.manage');
            Route::get('/shipping-instructions', [FactoryExportClearanceController::class, 'shippingInstructions'])->middleware('business.permission:inventory.view');
            Route::post('/shipping-instructions', [FactoryExportClearanceController::class, 'storeShippingInstruction'])->middleware('business.permission:inventory.manage');
            Route::post('/export-document-verifications', [FactoryExportClearanceController::class, 'storeDocumentVerification'])->middleware('business.permission:inventory.manage');
            Route::patch('/export-document-verifications/{verification}/status', [FactoryExportClearanceController::class, 'updateDocumentVerification'])->middleware('business.permission:inventory.manage');
            Route::get('/freight-costs', [FactoryExportClearanceController::class, 'freightCosts'])->middleware('business.permission:inventory.view');
            Route::post('/freight-costs', [FactoryExportClearanceController::class, 'storeFreightCost'])->middleware('business.permission:inventory.manage');
            Route::patch('/freight-costs/{charge}/payment', [FactoryExportClearanceController::class, 'updateFreightPayment'])->middleware('business.permission:inventory.manage');
            Route::patch('/work-orders/{workOrder}/status', [FactoryProductionController::class, 'updateStatus'])->middleware('business.permission:production.manage');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/inventory')
        ->group(function (): void {
            Route::get('/', [SellerInventoryController::class, 'index'])->middleware('business.permission:inventory.view');
            Route::post('/products/{product}/adjust', [SellerInventoryController::class, 'adjust'])->middleware('business.permission:inventory.manage');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/labels')
        ->group(function (): void {
            Route::get('/products', [ProductLabelController::class, 'index'])->middleware('business.permission:inventory.view');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/products')
        ->group(function (): void {
            Route::get('/', [SellerProductController::class, 'index'])->middleware('business.permission:products.view');
            Route::get('/template', [SellerProductController::class, 'template'])->middleware('business.permission:products.view');
            Route::get('/export', [SellerProductController::class, 'export'])->middleware('business.permission:products.view');
            Route::post('/import', [SellerProductController::class, 'import'])->middleware('business.permission:products.create');
            Route::post('/', [SellerProductController::class, 'store'])->middleware('business.permission:products.create');
            Route::put('/{product}', [SellerProductController::class, 'update'])->middleware('business.permission:products.update');
            Route::delete('/{product}', [SellerProductController::class, 'destroy'])->middleware('business.permission:products.update');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/products/{product}/price-tiers')
        ->group(function (): void {
            Route::get('/', [SellerProductPriceTierController::class, 'index'])->middleware('business.permission:products.view');
            Route::put('/', [SellerProductPriceTierController::class, 'sync'])->middleware('business.permission:products.update');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/products/{product}/variants')
        ->group(function (): void {
            Route::get('/', [SellerProductVariantController::class, 'index'])->middleware('business.permission:products.view');
            Route::post('/', [SellerProductVariantController::class, 'store'])->middleware('business.permission:products.update');
            Route::put('/{variant}', [SellerProductVariantController::class, 'update'])->middleware('business.permission:products.update');
            Route::delete('/{variant}', [SellerProductVariantController::class, 'destroy'])->middleware('business.permission:products.update');
        });

    Route::middleware(['auth:sanctum', 'business.member:business'])
        ->prefix('businesses/{business}/orders')
        ->group(function (): void {
            Route::get('/', [SellerOrderController::class, 'index'])->middleware('business.permission:orders.view');
            Route::get('/{order}/batch-traceability', [SellerOrderController::class, 'batchTraceability'])->middleware('business.permission:orders.view');
            Route::patch('/items/{item}', [SellerOrderController::class, 'updateItem'])->middleware('business.permission:orders.manage');
        });

    Route::middleware(['auth:sanctum', 'permission:delivery.assign'])->group(function (): void {
        Route::get('/logistics/dispatch-options', [DeliveryAssignmentController::class, 'dispatchOptions']);
        Route::post('/orders/{order}/delivery-assignment', [DeliveryAssignmentController::class, 'assign']);
        Route::post('/orders/{order}/auto-delivery-assignment', [DeliveryAssignmentController::class, 'autoAssign']);
    });

    Route::middleware('auth:sanctum')->post('/customer/shipping-quote', [DeliveryRateCardController::class, 'quote']);

    Route::middleware(['auth:sanctum', 'permission:delivery.manage-rates'])
        ->prefix('logistics/rates')
        ->group(function (): void {
            Route::get('/', [DeliveryRateCardController::class, 'index']);
            Route::post('/', [DeliveryRateCardController::class, 'store']);
            Route::put('/{rate}', [DeliveryRateCardController::class, 'update']);
        });

    Route::middleware(['auth:sanctum', 'permission:delivery.manage-riders'])
        ->prefix('logistics/riders')
        ->group(function (): void {
            Route::get('/', [RiderManagementController::class, 'index']);
            Route::post('/', [RiderManagementController::class, 'store']);
            Route::patch('/{rider}/approval', [RiderManagementController::class, 'updateApproval']);
            Route::put('/{rider}/coverage', [RiderManagementController::class, 'updateCoverage']);
        });

    Route::get('/affiliate/track/{code}', [AffiliateController::class, 'track'])->where('code', '[a-z0-9]{12}')->middleware('throttle:60,1');

    Route::middleware(['auth:sanctum', 'role:affiliate,influencer'])->prefix('affiliate')->group(function (): void {
        Route::get('/dashboard', [AffiliateController::class, 'dashboard']);
        Route::post('/links', [AffiliateController::class, 'storeLink'])->middleware('throttle:20,1');
        Route::get('/campaigns', [AffiliateController::class, 'campaigns']);
        Route::post('/campaigns', [AffiliateController::class, 'storeCampaign'])->middleware('throttle:20,1');
        Route::patch('/campaigns/{campaign}', [AffiliateController::class, 'updateCampaign'])->middleware('throttle:20,1');
        Route::patch('/links/{link}', [AffiliateController::class, 'updateLink'])->middleware('throttle:20,1');
        Route::get('/commissions', [AffiliateController::class, 'commissions']);
        Route::post('/payouts', [AffiliateController::class, 'requestPayout'])->middleware('throttle:5,1');
    });

    Route::middleware(['auth:sanctum', 'role:super_admin'])->prefix('admin/influencers')->group(function (): void {
        Route::get('/', [InfluencerWorkspaceController::class, 'adminIndex']);
        Route::patch('/profiles/{profile}/review', [InfluencerWorkspaceController::class, 'reviewProfile']);
        Route::patch('/channels/{account}/review', [InfluencerWorkspaceController::class, 'reviewChannel']);
    });

    Route::middleware(['auth:sanctum', 'role:super_admin'])->prefix('admin/affiliate')->group(function (): void {
        Route::get('/commission-rules', [AffiliateController::class, 'commissionRules']);
        Route::post('/commission-rules', [AffiliateController::class, 'storeCommissionRule']);
        Route::get('/summary', [AffiliateController::class, 'adminSummary']);
        Route::get('/campaigns', [AffiliateController::class, 'adminCampaigns']);
        Route::patch('/campaigns/{campaign}/review', [AffiliateController::class, 'reviewCampaign']);
        Route::get('/commissions', [AffiliateController::class, 'adminCommissions']);
        Route::patch('/commissions/{commission}/review', [AffiliateController::class, 'reviewCommission']);
        Route::get('/payouts', [AffiliateController::class, 'adminPayouts']);
        Route::patch('/payouts/{payout}/review', [AffiliateController::class, 'reviewPayout']);
    });

    Route::get('/pickup/points', [PickupPointController::class, 'points'])->middleware('throttle:60,1');
    Route::middleware('auth:sanctum')->get('/customer/pickups', [PickupPointController::class, 'customerParcels']);
    Route::middleware(['auth:sanctum', 'role:logistics_manager,super_admin'])->prefix('pickup')->group(function (): void {
        Route::post('/points', [PickupPointController::class, 'storePoint']);
        Route::patch('/points/{point}', [PickupPointController::class, 'updatePoint']);
        Route::post('/orders/{order}/assign', [PickupPointController::class, 'assignOrder']);
        Route::post('/orders/{order}/auto-assign', [PickupPointController::class, 'autoAssignOrder']);
    });
    Route::middleware(['auth:sanctum', 'role:influencer'])->prefix('influencer')->group(function (): void {
        Route::get('/dashboard', [InfluencerWorkspaceController::class, 'dashboard']);
        Route::get('/profile', [InfluencerWorkspaceController::class, 'show']);
        Route::put('/profile', [InfluencerWorkspaceController::class, 'saveProfile']);
        Route::post('/profile/submit', [InfluencerWorkspaceController::class, 'submitProfile'])->middleware('throttle:5,1');
        Route::post('/channels', [InfluencerWorkspaceController::class, 'addSocialAccount']);
        Route::patch('/channels/{account}', [InfluencerWorkspaceController::class, 'updateSocialAccount']);
        Route::delete('/channels/{account}', [InfluencerWorkspaceController::class, 'deleteSocialAccount']);
    });

    Route::middleware(['auth:sanctum', 'role:logistics_manager,super_admin'])->prefix('admin/pickup')->group(function (): void {
        Route::get('/', [PickupPointController::class, 'adminIndex']);
        Route::get('/parcels', [PickupPointController::class, 'parcels']);
        Route::post('/points', [PickupPointController::class, 'storePoint']);
        Route::patch('/points/{point}', [PickupPointController::class, 'updatePoint']);
    });

    Route::middleware(['auth:sanctum', 'role:pickup_point_manager,logistics_manager,super_admin'])->prefix('pickup')->group(function (): void {
        Route::get('/dashboard', [PickupPointController::class, 'dashboard']);
        Route::get('/parcels', [PickupPointController::class, 'parcels']);
        Route::post('/parcels/{parcel}/arrived', [PickupPointController::class, 'markArrived']);
        Route::post('/parcels/{parcel}/collect', [PickupPointController::class, 'collect'])->middleware('throttle:10,1');
    });

    Route::middleware(['auth:sanctum', 'role:rider'])->prefix('rider')->group(function (): void {
        Route::get('/deliveries', [DeliveryAssignmentController::class, 'myDeliveries']);
        Route::get('/safety', [RiderSafetyController::class, 'riderIndex']);
        Route::post('/safety/incidents', [RiderSafetyController::class, 'report'])->middleware('throttle:5,1');
        Route::get('/compliance', [RiderComplianceController::class, 'riderDashboard']);
        Route::get('/fleet', [RiderFleetController::class, 'riderIndex']);
        Route::post('/fleet/vehicles/{vehicle}/maintenance', [RiderFleetController::class, 'submitMaintenance'])->middleware('throttle:10,1');
        Route::post('/fleet/vehicles/{vehicle}/fuel-logs', [RiderFleetController::class, 'submitFuelLog'])->middleware('throttle:20,1');
        Route::post('/compliance/documents', [RiderComplianceController::class, 'submitDocument'])->middleware('throttle:10,1');
        Route::get('/compliance/documents/{document}/download', [RiderComplianceController::class, 'downloadDocument']);
        Route::post('/compliance/insurance', [RiderComplianceController::class, 'submitInsurance']);
        Route::post('/compliance/claims', [RiderComplianceController::class, 'submitClaim'])->middleware('throttle:5,1');
        Route::post('/compliance/training', [RiderComplianceController::class, 'submitTraining']);
        Route::post('/compliance/inspections', [RiderComplianceController::class, 'submitInspection']);
        Route::get('/attendance', [RiderAttendanceController::class, 'riderDashboard']);
        Route::post('/attendance/check-in', [RiderAttendanceController::class, 'checkIn']);
        Route::post('/attendance/{attendance}/check-out', [RiderAttendanceController::class, 'checkOut']);
        Route::post('/attendance/leave-requests', [RiderAttendanceController::class, 'requestLeave']);
        Route::get('/route-plan', [DeliveryAssignmentController::class, 'routePlan']);
        Route::get('/profile', [RiderManagementController::class, 'myProfile']);
        Route::get('/earnings', [RiderEarningsController::class, 'index']);
        Route::get('/incentives', [RiderIncentiveController::class, 'index']);
        Route::get('/performance', [RiderPerformanceController::class, 'index']);
        Route::get('/statements', [RiderStatementController::class, 'monthly']);
        Route::get('/payouts/{payout}/receipt', [RiderStatementController::class, 'receipt']);
        Route::get('/payouts', [RiderPayoutController::class, 'index']);
        Route::post('/payout-methods', [RiderPayoutController::class, 'storeMethod']);
        Route::post('/payouts', [RiderPayoutController::class, 'request']);
        Route::patch('/availability', [RiderManagementController::class, 'updateAvailability']);
        Route::post('/location', [RiderManagementController::class, 'updateLocation']);
        Route::delete('/location', [RiderManagementController::class, 'stopLocation']);
        Route::post('/deliveries/scan-handover', [DeliveryAssignmentController::class, 'scanHandover']);
        Route::patch('/deliveries/{assignment}', [DeliveryAssignmentController::class, 'updateStatus']);
        Route::post('/deliveries/{assignment}/proof', [DeliveryAssignmentController::class, 'submitProof']);
    });

    Route::get('/track/{trackingCode}', [DeliveryAssignmentController::class, 'track'])
        ->where('trackingCode', '[A-Za-z0-9]+');

    Route::get('/marketplace/meta', function () {
        return response()->json([
            'name' => 'CHACHA',
            'tagline' => 'Everything You Need, All in One Place',
            'supported_markets' => [
                ['code' => 'PK', 'name' => 'Pakistan', 'currency' => 'PKR'],
                ['code' => 'CN', 'name' => 'China', 'currency' => 'CNY'],
                ['code' => 'AE', 'name' => 'United Arab Emirates', 'currency' => 'AED'],
                ['code' => 'SA', 'name' => 'Saudi Arabia', 'currency' => 'SAR'],
            ],
        ]);
    })->name('api.v1.marketplace.meta');

    Route::get('/countries', function () {
        return Country::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'currency_code', 'currency_symbol']);
    })->name('api.v1.countries');

    Route::get('/cities', function (Request $request) {
        $request->merge(['country' => strtoupper((string) $request->query('country', ''))]);

        $validated = $request->validate([
            'country' => [
                'required',
                'string',
                'size:2',
                Rule::exists('countries', 'code')->where('is_active', true),
            ],
        ]);

        return City::query()
            ->where('is_active', true)
            ->whereHas('country', fn ($query) => $query
                ->where('code', strtoupper($validated['country']))
                ->where('is_active', true))
            ->orderBy('name')
            ->get(['id', 'country_id', 'name', 'slug', 'region']);
    })->name('api.v1.cities');

    Route::get('/categories', function () {
        return Category::query()
            ->where('is_active', true)
            ->whereNull('parent_id')
            ->with(['children' => fn ($query) => $query
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('name')])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'parent_id', 'name', 'slug', 'description', 'image_path']);
    })->name('api.v1.categories');

    Route::get('/products/{product:slug}', function (Product $product) {
        abort_unless($product->status === 'active' && $product->approval_status === 'approved', 404);
        abort_unless($product->category()->where('is_active', true)->exists(), 404);

        return $product->load([
            'category:id,name,slug,description',
            'images:id,product_id,path,alt_text,sort_order,is_primary',
            'variants' => fn ($variants) => $variants->where('is_active', true),
            'priceTiers',
            'reviews' => fn ($reviews) => $reviews->where('status', 'approved')->with('user:id,name')->latest()->limit(20),
        ])->loadCount(['reviews as approved_reviews_count' => fn ($reviews) => $reviews->where('status', 'approved')])->loadAvg(['reviews as approved_reviews_average' => fn ($reviews) => $reviews->where('status', 'approved')], 'rating');
    })->name('api.v1.products.show');

    Route::get('/products', function (Request $request) {
        $validated = $request->validate([
            'category' => ['sometimes', 'string', 'max:120'],
            'search' => ['sometimes', 'string', 'max:120'],
            'min_price' => ['sometimes', 'numeric', 'min:0'],
            'max_price' => ['sometimes', 'numeric', 'gte:min_price'],
            'sort' => ['sometimes', Rule::in(['newest', 'price_asc', 'price_desc', 'name_asc'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:48'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = Product::query()
            ->where('status', 'active')
            ->where('approval_status', 'approved')
            ->whereHas('category', fn ($category) => $category->where('is_active', true))
            ->when($validated['category'] ?? null, function ($products, $slug): void {
                $products->whereHas('category', fn ($category) => $category->where('slug', $slug)->where('is_active', true));
            })
            ->when($validated['search'] ?? null, function ($products, $term): void {
                $products->where(function ($nested) use ($term): void {
                    $nested->where('name', 'like', "%{$term}%")
                        ->orWhere('description', 'like', "%{$term}%");
                });
            })
            ->when(isset($validated['min_price']), fn ($products) => $products->where('price', '>=', $validated['min_price']))
            ->when(isset($validated['max_price']), fn ($products) => $products->where('price', '<=', $validated['max_price']));

        match ($validated['sort'] ?? 'newest') {
            'price_asc' => $query->orderBy('price')->orderBy('id'),
            'price_desc' => $query->orderByDesc('price')->orderByDesc('id'),
            'name_asc' => $query->orderBy('name')->orderBy('id'),
            default => $query->latest(),
        };

        return $query
            ->with(['category:id,name,slug', 'images:id,product_id,path,alt_text,sort_order,is_primary'])
            ->paginate($validated['per_page'] ?? 12);
    })->name('api.v1.products');
});
