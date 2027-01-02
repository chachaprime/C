<?php
namespace App\Services\Inventory;

use App\Models\InventoryCostLayer;
use App\Models\SupplierInvoice;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class InventoryCostLayerService
{
    public function createForApprovedInvoice(SupplierInvoice $invoice): void
    {
        $invoice->loadMissing(['purchaseOrder', 'items.purchaseOrderItem']);
        if ($invoice->status !== 'approved' || !$invoice->purchaseOrder) {
            throw new InvalidArgumentException('Only an approved invoice with a purchase order can create inventory cost layers.');
        }

        foreach ($invoice->items as $line) {
            $poItem = $line->purchaseOrderItem;
            if (!$poItem || (int) $line->quantity_invoiced < 1 || (int) $line->unit_cost_minor !== (int) $poItem->unit_cost_minor) {
                throw new InvalidArgumentException('Invoice line does not match its purchase order cost.');
            }
            $quantity = (int) $line->quantity_invoiced;
            $unitCost = (int) $line->unit_cost_minor;
            $receiptDate = DB::table('goods_receipt_items')
                ->join('goods_receipts', 'goods_receipts.id', '=', 'goods_receipt_items.goods_receipt_id')
                ->where('goods_receipt_items.purchase_order_item_id', $poItem->id)
                ->orderBy('goods_receipts.received_at')
                ->value('goods_receipts.received_at') ?? $invoice->invoice_date;
            if ($unitCost > 0 && $quantity > intdiv(PHP_INT_MAX, $unitCost)) {
                throw new InvalidArgumentException('Inventory cost layer value exceeds the supported range.');
            }

            InventoryCostLayer::query()->firstOrCreate(
                ['supplier_invoice_item_id' => $line->id],
                [
                    'business_id' => $invoice->business_id,
                    'warehouse_id' => $invoice->purchaseOrder->warehouse_id,
                    'product_id' => $poItem->product_id,
                    'product_variant_id' => $poItem->product_variant_id,
                    'supplier_invoice_id' => $invoice->id,
                    'currency_code' => $invoice->currency_code,
                    'quantity_received' => $quantity,
                    'quantity_remaining' => $quantity,
                    'unit_cost_minor' => $unitCost,
                    'remaining_value_minor' => $quantity * $unitCost,
                    'received_at' => $receiptDate,
                ]
            );
        }
    }

    public function availableQuantity(int $businessId, int $warehouseId, int $productId, ?int $variantId, string $currencyCode): int
    {
        return (int) InventoryCostLayer::query()
            ->where('business_id', $businessId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->when($variantId === null, fn ($q) => $q->whereNull('product_variant_id'), fn ($q) => $q->where('product_variant_id', $variantId))
            ->where('currency_code', strtoupper($currencyCode))
            ->where('quantity_remaining', '>', 0)
            ->sum('quantity_remaining');
    }

    public function consumeForDistributorDispatch(int $businessId, int $warehouseId, int $productId, ?int $variantId, int $quantity, string $currencyCode, int $movementId): int
    {
        if ($quantity < 1) {
            throw new InvalidArgumentException('Dispatch cost quantity must be positive.');
        }

        return DB::transaction(function () use ($businessId, $warehouseId, $productId, $variantId, $quantity, $currencyCode, $movementId): int {
            $layers = InventoryCostLayer::query()
                ->where('business_id', $businessId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_id', $productId)
                ->when($variantId === null, fn ($q) => $q->whereNull('product_variant_id'), fn ($q) => $q->where('product_variant_id', $variantId))
                ->where('currency_code', strtoupper($currencyCode))
                ->where('quantity_remaining', '>', 0)
                ->orderBy('received_at')->orderBy('id')
                ->lockForUpdate()->get();

            $available = (int) $layers->sum('quantity_remaining');
            if ($available < $quantity) {
                throw new InvalidArgumentException('Insufficient approved FIFO cost-layer quantity for this dispatch.');
            }

            $remaining = $quantity;
            $costMinor = 0;
            foreach ($layers as $layer) {
                if ($remaining === 0) break;
                $take = min($remaining, (int) $layer->quantity_remaining);
                $unitCost = (int) $layer->unit_cost_minor;
                if ($take > 0 && $unitCost > 0 && $take > intdiv(PHP_INT_MAX, $unitCost)) {
                    throw new InvalidArgumentException('Dispatch cost exceeds the supported amount range.');
                }
                $lineCost = $take * $unitCost;
                if ($costMinor > PHP_INT_MAX - $lineCost) {
                    throw new InvalidArgumentException('Dispatch cost exceeds the supported amount range.');
                }
                $newQuantity = (int) $layer->quantity_remaining - $take;
                $newValue = (int) $layer->remaining_value_minor - $lineCost;
                if ($newValue < 0) {
                    throw new InvalidArgumentException('FIFO layer value is inconsistent with its unit cost.');
                }
                $layer->update(['quantity_remaining' => $newQuantity, 'remaining_value_minor' => $newValue]);
                $costMinor += $lineCost;
                $remaining -= $take;
            }

            $now = now();
            $journal = \App\Models\PaymentLedgerJournal::query()->create([
                'journal_number' => 'CH-DIST-COGS-'.$movementId,
                'source_type' => 'warehouse_dispatch_cogs',
                'source_id' => $movementId,
                'currency_code' => strtoupper($currencyCode),
                'effective_at' => $now,
                'recorded_at' => $now,
                'status' => 'posted',
                'metadata' => ['business_id' => $businessId, 'warehouse_id' => $warehouseId, 'product_id' => $productId, 'quantity' => $quantity, 'cost_method' => 'FIFO'],
            ]);
            $journal->postings()->createMany([
                ['account_code' => 'cost_of_goods_sold', 'direction' => 'debit', 'amount_minor' => $costMinor, 'currency_code' => strtoupper($currencyCode), 'created_at' => $now],
                ['account_code' => 'inventory_asset', 'direction' => 'credit', 'amount_minor' => $costMinor, 'currency_code' => strtoupper($currencyCode), 'created_at' => $now],
            ]);

            return $costMinor;
        }, attempts: 3);
    }

}
