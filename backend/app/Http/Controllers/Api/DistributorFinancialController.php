<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\OperatingExpense;
use App\Models\OperatingExpenseEvent;
use App\Models\DistributorSalesOrder;
use App\Services\Payments\OperatingExpenseLedgerPostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DistributorFinancialController extends Controller
{
    private const CATEGORIES = ['payment_gateway_fee', 'bank_charge', 'logistics', 'salary', 'office_rent', 'marketing', 'software', 'other'];

    private function ensureDistributor(Business $business): void
    {
        abort_unless($business->business_type === 'distributor', 404);
    }

    public function expenses(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['pending_review', 'approved', 'rejected', 'paid'])],
            'category' => ['sometimes', Rule::in(self::CATEGORIES)],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = OperatingExpense::query()->where('business_id', $business->id)
            ->with(['creator:id,name', 'reviewer:id,name', 'events.actor:id,name'])
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['category'] ?? null, fn ($q, $v) => $q->where('category', $v))
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('currency_code', strtoupper($v)))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('expense_date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('expense_date', '<=', $v));

        return response()->json([
            'expenses' => $query->latest('expense_date')->latest('id')->paginate($filters['per_page'] ?? 25),
            'totals_by_currency' => OperatingExpense::query()->where('business_id', $business->id)
                ->whereIn('status', ['approved', 'paid'])->select('currency_code')
                ->selectRaw("SUM(CASE WHEN status = 'paid' THEN amount_minor ELSE 0 END) as paid_total_minor")
                ->selectRaw("SUM(CASE WHEN status = 'approved' THEN amount_minor ELSE 0 END) as approved_unpaid_total_minor")
                ->groupBy('currency_code')->get(),
            'categories' => self::CATEGORIES,
        ]);
    }

    public function store(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $data = $request->validate([
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'description' => ['required', 'string', 'min:3', 'max:500'],
            'vendor_name' => ['nullable', 'string', 'max:160'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:999999999999999'],
            'currency_code' => ['required', 'regex:/^[A-Za-z]{3}$/'],
            'reference' => ['nullable', 'string', 'max:120'],
            'expense_date' => ['required', 'date'],
            'evidence_note' => ['nullable', 'string', 'max:4000'],
        ]);

        $expense = DB::transaction(function () use ($data, $request, $business): OperatingExpense {
            $expense = OperatingExpense::query()->create([
                ...$data, 'business_id' => $business->id,
                'currency_code' => strtoupper($data['currency_code']),
                'status' => 'pending_review', 'created_by' => $request->user()->id,
            ]);
            OperatingExpenseEvent::query()->create([
                'expense_id' => $expense->id, 'event_type' => 'submitted',
                'to_status' => 'pending_review', 'note' => $data['evidence_note'] ?? null,
                'actor_id' => $request->user()->id,
            ]);
            return $expense;
        });

        return response()->json(['message' => 'Expense submitted for approval; no ledger entry or payment was created.', 'expense' => $expense], 201);
    }

    public function review(Request $request, Business $business, OperatingExpense $expense): JsonResponse
    {
        $this->ensureDistributor($business);
        abort_unless((int) $expense->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'note' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $updated = DB::transaction(function () use ($data, $request, $business, $expense): OperatingExpense {
            $row = OperatingExpense::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($expense->id);
            abort_unless($row->status === 'pending_review', 409, 'Only pending expenses can be reviewed.');
            abort_if((int) $row->created_by === (int) $request->user()->id, 403, 'The submitter cannot approve their own expense.');
            $from = $row->status;
            $row->forceFill(['status' => $data['decision'], 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()])->save();
            if ($data['decision'] === 'approved') {
                app(OperatingExpenseLedgerPostingService::class)->recordApproval($row);
            }
            OperatingExpenseEvent::query()->create([
                'expense_id' => $row->id, 'event_type' => 'reviewed',
                'from_status' => $from, 'to_status' => $data['decision'],
                'note' => $data['note'], 'actor_id' => $request->user()->id,
            ]);
            return $row->fresh(['creator:id,name', 'reviewer:id,name', 'events.actor:id,name']);
        });

        return response()->json(['message' => $data['decision'] === 'approved' ? 'Expense approved and posted to the distributor expense ledger.' : 'Expense rejected; no ledger journal was posted.', 'expense' => $updated]);
    }





    public function monthlyStatements(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $filters = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
        ]);

        $sales = DistributorSalesOrder::query()->where('distributor_business_id', $business->id)
            ->where('status', 'dispatched')
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('dispatched_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('dispatched_at', '<=', $v))
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('currency_code', strtoupper($v)))
            ->get(['dispatched_at', 'currency_code', 'total_minor'])
            ->groupBy(fn ($row): string => substr((string) $row->dispatched_at, 0, 7).'|'.$row->currency_code);

        $cogs = DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->join('warehouse_movements as movements', function ($join) use ($business): void {
                $join->on('movements.id', '=', 'journals.source_id')->where('movements.business_id', '=', $business->id);
            })
            ->where('journals.status', 'posted')->where('journals.source_type', 'warehouse_dispatch_cogs')
            ->where('postings.account_code', 'cost_of_goods_sold')->where('postings.direction', 'debit')
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '<=', $v))
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('postings.currency_code', strtoupper($v)))
            ->get(['journals.effective_at', 'postings.currency_code', 'postings.amount_minor'])
            ->groupBy(fn ($row): string => substr((string) $row->effective_at, 0, 7).'|'.$row->currency_code);

        $expenses = DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->join('operating_expenses as expense', function ($join) use ($business): void {
                $join->on('expense.id', '=', 'journals.source_id')->where('expense.business_id', '=', $business->id);
            })
            ->where('journals.status', 'posted')->where('journals.source_type', 'operating_expense_approval')
            ->where('postings.direction', 'debit')->where('postings.account_code', 'like', 'operating_expense_%')
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '<=', $v))
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('postings.currency_code', strtoupper($v)))
            ->get(['journals.effective_at', 'postings.currency_code', 'postings.amount_minor'])
            ->groupBy(fn ($row): string => substr((string) $row->effective_at, 0, 7).'|'.$row->currency_code);

        $keys = $sales->keys()->merge($cogs->keys())->merge($expenses->keys())->unique()->sort()->values();
        $statements = $keys->map(function (string $key) use ($sales, $cogs, $expenses): array {
            [$period, $currency] = explode('|', $key, 2);
            $saleRows = $sales->get($key, collect());
            $cogsRows = $cogs->get($key, collect());
            $expenseRows = $expenses->get($key, collect());
            $gross = (int) $saleRows->sum('total_minor');
            $cost = (int) $cogsRows->sum('amount_minor');
            $expense = (int) $expenseRows->sum('amount_minor');
            return [
                'period' => $period,
                'currency_code' => $currency,
                'dispatched_orders' => $saleRows->count(),
                'gross_sales_minor' => $gross,
                'cost_of_goods_sold_minor' => $cost,
                'gross_margin_minor' => $gross - $cost,
                'operating_expenses_minor' => $expense,
                'management_contribution_minor' => $gross - $cost - $expense,
                'costing_coverage' => $saleRows->isNotEmpty() && $cogsRows->isEmpty() ? 'no_costed_dispatches_or_missing_cost_layers' : 'ledger_posted_costs_only',
            ];
        })->values();

        return response()->json([
            'statements' => $statements,
            'basis' => 'Monthly management contribution is dispatched wholesale sales less posted FIFO COGS and approved operating expense journals. Dispatches without cost layers are not estimated; missing COGS coverage must be checked against inventory valuation and dispatch costing status. Not statutory net profit. Currency totals are not converted.',
        ]);
    }

    public function bankCashOutflows(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $filters = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
        ]);

        $supplierRows = DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->join('supplier_invoice_payments as payments', 'payments.id', '=', 'journals.source_id')
            ->join('supplier_invoices as invoices', 'invoices.id', '=', 'payments.supplier_invoice_id')
            ->where('invoices.business_id', $business->id)
            ->where('journals.status', 'posted')
            ->where('journals.source_type', 'supplier_invoice_bank_payment')
            ->where('postings.account_code', 'bank_cash')
            ->where('postings.direction', 'credit')
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('postings.currency_code', strtoupper($v)))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '<=', $v))
            ->select('journals.effective_at', 'postings.currency_code', 'postings.amount_minor')->get();

        $expenseRows = DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->join('operating_expense_bank_matches as matches', 'matches.id', '=', 'journals.source_id')
            ->join('operating_expenses as expense', 'expense.id', '=', 'matches.expense_id')
            ->where('expense.business_id', $business->id)
            ->where('matches.match_status', 'matched')
            ->where('journals.status', 'posted')
            ->where('journals.source_type', 'operating_expense_bank_payment')
            ->where('postings.account_code', 'bank_cash')
            ->where('postings.direction', 'credit')
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('postings.currency_code', strtoupper($v)))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '<=', $v))
            ->select('journals.effective_at', 'postings.currency_code', 'postings.amount_minor')->get();

        $supplier = $supplierRows->groupBy(fn ($row): string => substr((string) $row->effective_at, 0, 7).'|'.$row->currency_code);
        $expenses = $expenseRows->groupBy(fn ($row): string => substr((string) $row->effective_at, 0, 7).'|'.$row->currency_code);
        $keys = $supplier->keys()->merge($expenses->keys())->unique()->sort()->values();

        $periods = $keys->map(function (string $key) use ($supplier, $expenses): array {
            [$period, $currency] = explode('|', $key, 2);
            $supplierLines = $supplier->get($key, collect());
            $expenseLines = $expenses->get($key, collect());
            $supplierMinor = (int) $supplierLines->sum('amount_minor');
            $expenseMinor = (int) $expenseLines->sum('amount_minor');
            return [
                'period' => $period,
                'currency_code' => $currency,
                'supplier_payment_outflow_minor' => $supplierMinor,
                'supplier_payment_count' => $supplierLines->count(),
                'operating_expense_outflow_minor' => $expenseMinor,
                'operating_expense_payment_count' => $expenseLines->count(),
                'total_verified_outflow_minor' => $supplierMinor + $expenseMinor,
            ];
        })->values();

        return response()->json([
            'periods' => $periods,
            'totals_by_currency' => $periods->groupBy('currency_code')->map(fn ($rows, $currency): array => [
                'currency_code' => $currency,
                'supplier_payment_outflow_minor' => (int) $rows->sum('supplier_payment_outflow_minor'),
                'operating_expense_outflow_minor' => (int) $rows->sum('operating_expense_outflow_minor'),
                'total_verified_outflow_minor' => (int) $rows->sum('total_verified_outflow_minor'),
            ])->values(),
            'basis' => 'Only posted bank_cash credits linked to matched supplier invoice payments and matched operating expense bank debits are included. This is verified outgoing cash movement, not a complete cash flow statement; incoming cash receipts and unlinked bank transactions are not included. Currency totals are not converted.',
        ]);
    }

    public function supplierPayables(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $filters = $request->validate([
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'as_of' => ['sometimes', 'date'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $asOf = $filters['as_of'] ?? today()->toDateString();
        $days30 = \Carbon\CarbonImmutable::parse($asOf)->subDays(30)->toDateString();
        $days60 = \Carbon\CarbonImmutable::parse($asOf)->subDays(60)->toDateString();

        $base = DB::table('supplier_invoices as invoices')
            ->join('suppliers', 'suppliers.id', '=', 'invoices.supplier_id')
            ->where('invoices.business_id', $business->id)
            ->whereIn('invoices.status', ['approved', 'partially_paid', 'paid'])
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('invoices.currency_code', strtoupper($v)));

        $totals = (clone $base)->select('invoices.currency_code')
            ->selectRaw('COUNT(*) as invoice_count')
            ->selectRaw('SUM(invoices.total_minor) as invoiced_minor')
            ->selectRaw('SUM(invoices.paid_minor) as bank_matched_paid_minor')
            ->selectRaw('SUM(invoices.total_minor - invoices.paid_minor) as outstanding_minor')
            ->selectRaw("SUM(CASE WHEN invoices.due_date IS NOT NULL AND invoices.due_date < ? AND invoices.total_minor > invoices.paid_minor THEN invoices.total_minor - invoices.paid_minor ELSE 0 END) as overdue_minor", [$asOf])
            ->groupBy('invoices.currency_code')->get();

        $aging = (clone $base)->whereRaw('(invoices.total_minor - invoices.paid_minor) > 0')
            ->select('invoices.currency_code')
            ->selectRaw("SUM(CASE WHEN invoices.due_date IS NULL OR invoices.due_date >= ? THEN invoices.total_minor - invoices.paid_minor ELSE 0 END) as current_minor", [$asOf])
            ->selectRaw("SUM(CASE WHEN invoices.due_date < ? AND invoices.due_date >= ? THEN invoices.total_minor - invoices.paid_minor ELSE 0 END) as days_1_30_minor", [$asOf, $days30])
            ->selectRaw("SUM(CASE WHEN invoices.due_date < ? AND invoices.due_date >= ? THEN invoices.total_minor - invoices.paid_minor ELSE 0 END) as days_31_60_minor", [$days30, $days60])
            ->selectRaw("SUM(CASE WHEN invoices.due_date < ? THEN invoices.total_minor - invoices.paid_minor ELSE 0 END) as over_60_days_minor", [$days60])
            ->groupBy('invoices.currency_code')->get();

        $invoices = (clone $base)->select(
                'invoices.id', 'invoices.invoice_number', 'invoices.currency_code',
                'invoices.total_minor', 'invoices.paid_minor', 'invoices.invoice_date',
                'invoices.due_date', 'invoices.status', 'suppliers.name as supplier_name',
                'suppliers.supplier_code', 'invoices.purchase_order_id'
            )
            ->orderByRaw("CASE WHEN invoices.due_date IS NULL THEN 1 ELSE 0 END")
            ->orderBy('invoices.due_date')->orderByDesc('invoices.id')
            ->paginate($filters['per_page'] ?? 25);

        $payments = DB::table('supplier_invoice_payments as payments')
            ->join('supplier_invoices as invoices', 'invoices.id', '=', 'payments.supplier_invoice_id')
            ->join('suppliers', 'suppliers.id', '=', 'invoices.supplier_id')
            ->where('invoices.business_id', $business->id)
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('payments.currency_code', strtoupper($v)))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('payments.value_date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('payments.value_date', '<=', $v))
            ->select('payments.currency_code')
            ->selectRaw('COUNT(*) as matched_payment_count')
            ->selectRaw('SUM(payments.amount_minor) as bank_matched_supplier_payments_minor')
            ->groupBy('payments.currency_code')->get();

        return response()->json([
            'as_of' => $asOf,
            'payables_by_currency' => $totals,
            'aging_by_currency' => $aging,
            'bank_matched_payments_by_currency' => $payments,
            'invoices' => $invoices,
            'basis' => 'Supplier invoices are included only after approval. Paid amounts are based on matched bank statement payment rows; pending or unmatched bank rows are excluded. Currency totals are not converted.',
        ]);
    }

    public function inventoryValuation(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $filters = $request->validate([
            'warehouse_id' => ['sometimes', 'integer', Rule::exists('warehouses', 'id')->where('business_id', $business->id)],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $layers = DB::table('inventory_cost_layers')
            ->where('business_id', $business->id)
            ->when($filters['warehouse_id'] ?? null, fn ($q, $v) => $q->where('warehouse_id', $v))
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('currency_code', strtoupper($v)))
            ->select('warehouse_id', 'product_id', 'product_variant_id', 'currency_code')
            ->selectRaw('SUM(quantity_received) as quantity_received')
            ->selectRaw('SUM(quantity_remaining) as quantity_remaining')
            ->selectRaw('SUM(remaining_value_minor) as remaining_value_minor')
            ->selectRaw('CASE WHEN SUM(quantity_remaining) > 0 THEN SUM(remaining_value_minor) / SUM(quantity_remaining) ELSE 0 END as weighted_average_unit_cost_minor')
            ->groupBy('warehouse_id', 'product_id', 'product_variant_id', 'currency_code');

        $normal = DB::table('warehouse_stocks as stocks')
            ->join('warehouses', 'warehouses.id', '=', 'stocks.warehouse_id')
            ->join('products', 'products.id', '=', 'stocks.product_id')
            ->leftJoinSub(clone $layers, 'layers', function ($join): void {
                $join->on('layers.warehouse_id', '=', 'stocks.warehouse_id')
                    ->on('layers.product_id', '=', 'stocks.product_id')
                    ->whereNull('layers.product_variant_id');
            })
            ->where('warehouses.business_id', $business->id)
            ->whereNull('products.deleted_at')
            ->when($filters['warehouse_id'] ?? null, fn ($q, $v) => $q->where('stocks.warehouse_id', $v))
            ->selectRaw("stocks.warehouse_id, warehouses.name as warehouse_name, products.id as product_id, products.name as product_name, products.sku, NULL as product_variant_id, NULL as variant_name, stocks.quantity as on_hand_quantity, layers.currency_code, COALESCE(layers.quantity_received, 0) as quantity_received, COALESCE(layers.quantity_remaining, 0) as quantity_remaining, COALESCE(layers.remaining_value_minor, 0) as remaining_value_minor, COALESCE(layers.weighted_average_unit_cost_minor, 0) as weighted_average_unit_cost_minor");

        $variants = DB::table('warehouse_variant_stocks as stocks')
            ->join('warehouses', 'warehouses.id', '=', 'stocks.warehouse_id')
            ->join('products', 'products.id', '=', 'stocks.product_id')
            ->join('product_variants as variants', 'variants.id', '=', 'stocks.product_variant_id')
            ->leftJoinSub(clone $layers, 'layers', function ($join): void {
                $join->on('layers.warehouse_id', '=', 'stocks.warehouse_id')
                    ->on('layers.product_id', '=', 'stocks.product_id')
                    ->on('layers.product_variant_id', '=', 'stocks.product_variant_id');
            })
            ->where('warehouses.business_id', $business->id)
            ->whereNull('products.deleted_at')->whereNull('variants.deleted_at')
            ->when($filters['warehouse_id'] ?? null, fn ($q, $v) => $q->where('stocks.warehouse_id', $v))
            ->selectRaw("stocks.warehouse_id, warehouses.name as warehouse_name, products.id as product_id, products.name as product_name, products.sku, variants.id as product_variant_id, variants.name as variant_name, stocks.quantity as on_hand_quantity, layers.currency_code, COALESCE(layers.quantity_received, 0) as quantity_received, COALESCE(layers.quantity_remaining, 0) as quantity_remaining, COALESCE(layers.remaining_value_minor, 0) as remaining_value_minor, COALESCE(layers.weighted_average_unit_cost_minor, 0) as weighted_average_unit_cost_minor");

        $rows = $normal->unionAll($variants)->orderBy('warehouse_id')->orderBy('product_id')->paginate($filters['per_page'] ?? 50);
        $rows->getCollection()->transform(function ($row): array {
            $onHand = (int) $row->on_hand_quantity;
            $layerQuantity = (int) $row->quantity_remaining;
            return [
                'warehouse_id' => (int) $row->warehouse_id,
                'warehouse_name' => $row->warehouse_name,
                'product_id' => (int) $row->product_id,
                'product_name' => $row->product_name,
                'sku' => $row->sku,
                'product_variant_id' => $row->product_variant_id ? (int) $row->product_variant_id : null,
                'variant_name' => $row->variant_name,
                'currency_code' => $row->currency_code,
                'on_hand_quantity' => $onHand,
                'quantity_received' => (int) $row->quantity_received,
                'quantity_remaining' => $layerQuantity,
                'costed_value_minor' => (int) $row->remaining_value_minor,
                'weighted_average_unit_cost_minor' => (int) $row->weighted_average_unit_cost_minor,
                'quantity_variance' => $layerQuantity - $onHand,
                'valuation_status' => $layerQuantity === $onHand ? 'quantity_aligned' : ($layerQuantity < $onHand ? 'stock_without_cost_layer' : 'cost_layers_exceed_stock'),
            ];
        });

        $totals = DB::table('inventory_cost_layers')->where('business_id', $business->id)
            ->when($filters['warehouse_id'] ?? null, fn ($q, $v) => $q->where('warehouse_id', $v))
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('currency_code', strtoupper($v)))
            ->select('currency_code')
            ->selectRaw('SUM(remaining_value_minor) as costed_inventory_value_minor')
            ->selectRaw('SUM(quantity_remaining) as costed_units')
            ->groupBy('currency_code')->get();

        return response()->json([
            'inventory' => $rows,
            'totals_by_currency' => $totals,
            'method' => 'Remaining approved supplier invoice FIFO cost layers, grouped by currency.',
            'notice' => 'Stock quantities without approved invoice cost layers are not assigned an estimated value. Quantity variance is shown per product and variant; historical stock may remain uncosted. Currency totals are not converted.',
        ]);
    }

    public function profitLoss(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $filters = $request->validate([
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);

        $sales = DistributorSalesOrder::query()->where('distributor_business_id', $business->id)
            ->where('status', 'dispatched')
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('currency_code', strtoupper($v)))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('dispatched_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('dispatched_at', '<=', $v))
            ->select('currency_code')->selectRaw('COUNT(*) as dispatched_orders')
            ->selectRaw('COALESCE(SUM(total_minor), 0) as gross_sales_minor')
            ->groupBy('currency_code')->get()->keyBy('currency_code');

        $expenseRows = DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->join('operating_expenses as expenses', function ($join) use ($business): void {
                $join->on('expenses.id', '=', 'journals.source_id')
                    ->where('expenses.business_id', '=', $business->id);
            })
            ->where('journals.status', 'posted')
            ->where('journals.source_type', 'operating_expense_approval')
            ->where('postings.direction', 'debit')
            ->where('postings.account_code', 'like', 'operating_expense_%')
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('postings.currency_code', strtoupper($v)))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '<=', $v))
            ->select('postings.currency_code', 'postings.account_code')
            ->selectRaw('COALESCE(SUM(postings.amount_minor), 0) as expense_minor')
            ->groupBy('postings.currency_code', 'postings.account_code')->get();

        $cogsRows = DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->join('warehouse_movements as movements', function ($join) use ($business): void {
                $join->on('movements.id', '=', 'journals.source_id')
                    ->where('movements.business_id', '=', $business->id);
            })
            ->where('journals.status', 'posted')
            ->where('journals.source_type', 'warehouse_dispatch_cogs')
            ->where('postings.account_code', 'cost_of_goods_sold')
            ->where('postings.direction', 'debit')
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('postings.currency_code', strtoupper($v)))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '<=', $v))
            ->select('postings.currency_code')
            ->selectRaw('COALESCE(SUM(postings.amount_minor), 0) as cogs_minor')
            ->groupBy('postings.currency_code')->get()->keyBy('currency_code');

        $currencies = collect($sales->keys())->merge($expenseRows->pluck('currency_code'))->merge($cogsRows->keys())->unique()->sort()->values();
        $statements = $currencies->map(function (string $currency) use ($sales, $expenseRows, $cogsRows): array {
            $sale = $sales->get($currency);
            $expenses = $expenseRows->where('currency_code', $currency);
            $gross = (int) ($sale->gross_sales_minor ?? 0);
            $expenseTotal = (int) $expenses->sum('expense_minor');
            $cogs = (int) ($cogsRows->get($currency)->cogs_minor ?? 0);
            $grossMargin = $gross - $cogs;
            return [
                'currency_code' => $currency,
                'dispatched_orders' => (int) ($sale->dispatched_orders ?? 0),
                'gross_sales_minor' => $gross,
                'cost_of_goods_sold_minor' => $cogs,
                'gross_margin_minor' => $grossMargin,
                'recognised_operating_expense_minor' => $expenseTotal,
                'management_contribution_minor' => $grossMargin - $expenseTotal,
                'costing_coverage' => $cogs === 0 ? 'no_costed_dispatches_or_missing_cost_layers' : 'fifo_costs_posted_verify_dispatch_coverage',
                'expense_breakdown' => $expenses->map(fn ($row): array => [
                    'category' => str_replace('operating_expense_', '', $row->account_code),
                    'amount_minor' => (int) $row->expense_minor,
                ])->values(),
            ];
        })->values();

        return response()->json([
            'statements' => $statements,
            'basis' => [
                'revenue' => 'Gross value of dispatched distributor wholesale orders.',
                'cost_of_goods_sold' => 'FIFO cost-layer consumption posted to cost_of_goods_sold only when every line of a distributor dispatch has sufficient approved cost layers in the order currency. The report does not certify that every dispatch in the period was costed.',
                'expenses' => 'Approved distributor operating expenses posted to the ledger.',
                'limitations' => 'This is a management contribution report, not statutory net profit. Dispatches with missing or insufficient approved cost layers are excluded from COGS and flagged. Returns, taxes, depreciation and other accruals are not included. All values are grouped by currency and are not converted.',
            ],
            'filters' => $filters,
        ]);
    }
}
