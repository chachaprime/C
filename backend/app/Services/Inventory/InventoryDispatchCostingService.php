<?php

namespace App\Services\Inventory;

use App\Models\InventoryCostLayer;
use App\Models\PaymentLedgerJournal;
use App\Models\WarehouseMovement;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class InventoryDispatchCostingService
{
    public function consume(WarehouseMovement $movement, int $dispatchQuantity): array
    {
        if ($movement->movement_type !== 'dispatch' || $dispatchQuantity < 1) {
            throw new InvalidArgumentException('FIFO costing requires a positive warehouse dispatch.');
        }

        return DB::transaction(function () use ($movement, $dispatchQuantity): array {
            $existing = PaymentLedgerJournal::query()
                ->where('source_type', 'warehouse_dispatch_cogs')
                ->where('source_id', $movement->id)
                ->with('postings')
                ->first();

            if ($existing) {
                $consumptions = DB::table('inventory_cost_consumptions')
                    ->where('warehouse_movement_id', $movement->id)->get();
                $costedQuantity = (int) $consumptions->sum('quantity_consumed');
                return [
                    'costed_quantity' => $costedQuantity,
                    'uncosted_quantity' => max(0, $dispatchQuantity - $costedQuantity),
                    'cogs_by_currency' => $existing->postings->where('account_code', 'cost_of_goods_sold')->map(fn ($p) => ['currency_code' => $p->currency_code, 'amount_minor' => (int) $p->amount_minor])->values(),
                    'journal_id' => $existing->id,
                ];
            }

            $query = InventoryCostLayer::query()
                ->where('business_id', $movement->business_id)
                ->where('warehouse_id', $movement->warehouse_id)
                ->where('product_id', $movement->product_id)
                ->where('quantity_remaining', '>', 0);

            if ($movement->product_variant_id === null) {
                $query->whereNull('product_variant_id');
            } else {
                $query->where('product_variant_id', $movement->product_variant_id);
            }

            $layers = $query->orderBy('received_at')->orderBy('id')->lockForUpdate()->get();
            $remaining = $dispatchQuantity;
            $plan = [];
            $currencies = [];

            foreach ($layers as $layer) {
                if ($remaining === 0) {
                    break;
                }
                $take = min($remaining, (int) $layer->quantity_remaining);
                if ($take < 1) {
                    continue;
                }
                $currencies[$layer->currency_code] = true;
                $plan[] = ['layer' => $layer, 'quantity' => $take];
                $remaining -= $take;
            }

            if (count($currencies) > 1) {
                abort(422, 'FIFO dispatch spans inventory cost layers in multiple currencies. Convert inventory costs to one approved functional currency before dispatch costing.');
            }

            $now = now();
            $costedQuantity = 0;
            $totalCost = 0;
            $currency = array_key_first($currencies);

            foreach ($plan as $allocation) {
                /** @var InventoryCostLayer $layer */
                $layer = $allocation['layer'];
                $quantity = (int) $allocation['quantity'];
                $unitCost = (int) $layer->unit_cost_minor;
                if ($unitCost > 0 && $quantity > intdiv(PHP_INT_MAX, $unitCost)) {
                    abort(422, 'COGS amount exceeds the supported range.');
                }
                $value = $quantity * $unitCost;
                if ($value > (int) $layer->remaining_value_minor) {
                    abort(422, 'Inventory cost layer value is inconsistent with its remaining quantity.');
                }

                $layer->update([
                    'quantity_remaining' => (int) $layer->quantity_remaining - $quantity,
                    'remaining_value_minor' => (int) $layer->remaining_value_minor - $value,
                ]);

                DB::table('inventory_cost_consumptions')->insert([
                    'warehouse_movement_id' => $movement->id,
                    'inventory_cost_layer_id' => $layer->id,
                    'quantity_consumed' => $quantity,
                    'unit_cost_minor' => $unitCost,
                    'total_cost_minor' => $value,
                    'currency_code' => $layer->currency_code,
                    'consumed_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $costedQuantity += $quantity;
                $totalCost += $value;
            }

            $journal = null;
            if ($costedQuantity > 0 && $totalCost > 0) {
                $journal = PaymentLedgerJournal::query()->create([
                    'journal_number' => 'CH-COGS-'.$movement->id,
                    'source_type' => 'warehouse_dispatch_cogs',
                    'source_id' => $movement->id,
                    'currency_code' => $currency,
                    'effective_at' => $movement->created_at ?? $now,
                    'recorded_at' => $now,
                    'status' => 'posted',
                    'metadata' => [
                        'warehouse_movement_id' => $movement->id,
                        'dispatch_quantity' => $dispatchQuantity,
                        'costed_quantity' => $costedQuantity,
                        'uncosted_quantity' => max(0, $dispatchQuantity - $costedQuantity),
                        'cost_method' => 'FIFO',
                    ],
                ]);

                $journal->postings()->createMany([
                    ['account_code' => 'cost_of_goods_sold', 'direction' => 'debit', 'amount_minor' => $totalCost, 'currency_code' => $currency, 'created_at' => $now],
                    ['account_code' => 'inventory_asset', 'direction' => 'credit', 'amount_minor' => $totalCost, 'currency_code' => $currency, 'created_at' => $now],
                ]);
            }

            return [
                'costed_quantity' => $costedQuantity,
                'uncosted_quantity' => max(0, $dispatchQuantity - $costedQuantity),
                'cogs_by_currency' => $costedQuantity > 0 ? [['currency_code' => $currency, 'amount_minor' => $totalCost]] : [],
                'journal_id' => $journal?->id,
            ];
        }, attempts: 3);
    }
}
