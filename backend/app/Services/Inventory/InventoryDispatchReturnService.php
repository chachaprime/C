<?php

namespace App\Services\Inventory;

use App\Models\InventoryCostLayer;
use App\Models\PaymentLedgerJournal;
use App\Models\WarehouseMovement;
use Illuminate\Support\Facades\DB;

final class InventoryDispatchReturnService
{
    public function restore(
        WarehouseMovement $returnMovement,
        int $originalDispatchMovementId,
        int $quantity,
        string $returnReference,
        ?int $actorId
    ): array {
        return DB::transaction(function () use ($returnMovement, $originalDispatchMovementId, $quantity, $returnReference, $actorId): array {
            $original = WarehouseMovement::query()->whereKey($originalDispatchMovementId)
                ->where('business_id', $returnMovement->business_id)
                ->where('warehouse_id', $returnMovement->warehouse_id)
                ->where('product_id', $returnMovement->product_id)
                ->where('product_variant_id', $returnMovement->product_variant_id)
                ->where('movement_type', 'dispatch')
                ->lockForUpdate()->firstOrFail();

            $alreadyReturned = (int) DB::table('inventory_dispatch_returns')
                ->where('original_dispatch_movement_id', $original->id)
                ->sum('quantity_returned');
            $dispatched = abs((int) $original->quantity_change);
            abort_if($quantity < 1 || $alreadyReturned + $quantity > $dispatched, 422,
                'Returned quantity exceeds the unreturned quantity of the original dispatch.');

            $returnId = DB::table('inventory_dispatch_returns')->insertGetId([
                'business_id' => $returnMovement->business_id,
                'warehouse_id' => $returnMovement->warehouse_id,
                'return_movement_id' => $returnMovement->id,
                'original_dispatch_movement_id' => $original->id,
                'return_reference' => $returnReference,
                'quantity_returned' => $quantity,
                'costed_quantity' => 0,
                'uncosted_quantity' => $quantity,
                'recorded_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $consumptions = DB::table('inventory_cost_consumptions')
                ->where('warehouse_movement_id', $original->id)
                ->orderBy('id')->get();
            $remaining = $quantity;
            $costedQuantity = 0;
            $totalCost = 0;
            $currency = null;
            $now = now();

            foreach ($consumptions as $consumption) {
                if ($remaining === 0) {
                    break;
                }
                $previouslyReturned = (int) DB::table('inventory_dispatch_return_items')
                    ->join('inventory_dispatch_returns', 'inventory_dispatch_returns.id', '=', 'inventory_dispatch_return_items.inventory_dispatch_return_id')
                    ->where('inventory_dispatch_returns.original_dispatch_movement_id', $original->id)
                    ->where('inventory_dispatch_return_items.inventory_cost_layer_id', $consumption->inventory_cost_layer_id)
                    ->sum('inventory_dispatch_return_items.quantity_returned');
                $available = max(0, (int) $consumption->quantity_consumed - $previouslyReturned);
                $take = min($remaining, $available);
                if ($take < 1) {
                    continue;
                }

                $layer = InventoryCostLayer::query()->whereKey($consumption->inventory_cost_layer_id)
                    ->lockForUpdate()->firstOrFail();
                $unitCost = (int) $consumption->unit_cost_minor;
                if ($unitCost > 0 && $take > intdiv(PHP_INT_MAX, $unitCost)) {
                    abort(422, 'Returned inventory value exceeds the supported range.');
                }
                $value = $take * $unitCost;
                abort_if((int) $layer->quantity_remaining + $take > 4294967295
                    || (int) $layer->remaining_value_minor > PHP_INT_MAX - $value, 422,
                    'Restored inventory layer exceeds the supported range.');

                $layer->update([
                    'quantity_remaining' => (int) $layer->quantity_remaining + $take,
                    'remaining_value_minor' => (int) $layer->remaining_value_minor + $value,
                ]);
                DB::table('inventory_dispatch_return_items')->insert([
                    'inventory_dispatch_return_id' => $returnId,
                    'inventory_cost_layer_id' => $layer->id,
                    'quantity_returned' => $take,
                    'unit_cost_minor' => $unitCost,
                    'total_cost_minor' => $value,
                    'currency_code' => $consumption->currency_code,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $currency = $consumption->currency_code;
                $costedQuantity += $take;
                $totalCost += $value;
                $remaining -= $take;
            }

            DB::table('inventory_dispatch_returns')->where('id', $returnId)->update([
                'costed_quantity' => $costedQuantity,
                'uncosted_quantity' => max(0, $quantity - $costedQuantity),
                'updated_at' => $now,
            ]);

            $journal = null;
            if ($costedQuantity > 0 && $totalCost > 0) {
                $journal = PaymentLedgerJournal::query()->create([
                    'journal_number' => 'CH-COGS-RETURN-'.$returnMovement->id,
                    'source_type' => 'warehouse_dispatch_return',
                    'source_id' => $returnMovement->id,
                    'currency_code' => $currency,
                    'effective_at' => $returnMovement->created_at ?? $now,
                    'recorded_at' => $now,
                    'status' => 'posted',
                    'metadata' => [
                        'original_dispatch_movement_id' => $original->id,
                        'return_reference' => $returnReference,
                        'quantity_returned' => $quantity,
                        'costed_quantity' => $costedQuantity,
                        'uncosted_quantity' => max(0, $quantity - $costedQuantity),
                        'cost_method' => 'FIFO reversal at original dispatch cost',
                    ],
                ]);
                $journal->postings()->createMany([
                    ['account_code' => 'inventory_asset', 'direction' => 'debit', 'amount_minor' => $totalCost, 'currency_code' => $currency, 'created_at' => $now],
                    ['account_code' => 'cost_of_goods_sold', 'direction' => 'credit', 'amount_minor' => $totalCost, 'currency_code' => $currency, 'created_at' => $now],
                ]);
            }

            return [
                'return_id' => $returnId,
                'costed_quantity' => $costedQuantity,
                'uncosted_quantity' => max(0, $quantity - $costedQuantity),
                'cogs_reversal_by_currency' => $costedQuantity > 0 ? [['currency_code' => $currency, 'amount_minor' => $totalCost]] : [],
                'journal_id' => $journal?->id,
            ];
        }, attempts: 3);
    }
}
