<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\B2bQuote;
use App\Models\B2bRfq;
use App\Models\B2bRfqMessage;
use App\Models\Business;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class B2bRfqController extends Controller
{
    private function ensureBuyer(Business $business): void
    {
        abort_unless($business->business_type === 'seller' && $business->status === 'active', 404);
    }

    private function ensureSupplier(Business $business): void
    {
        abort_unless(in_array($business->business_type, ['supplier', 'factory', 'distributor'], true) && $business->status === 'active', 404);
    }

    private function visibleRfq(Business $business, B2bRfq $rfq): B2bRfq
    {
        abort_unless((int) $rfq->buyer_business_id === (int) $business->id || $rfq->status === 'open' || $rfq->status === 'quoted', 404);
        return $rfq;
    }

    public function index(Request $request, Business $business): JsonResponse
    {
        if ($business->business_type === 'seller') {
            $rows = B2bRfq::query()->where('buyer_business_id', $business->id);
        } else {
            $this->ensureSupplier($business);
            $rows = B2bRfq::query()->whereIn('status', ['open', 'quoted']);
        }
        $page = $rows->with(['buyer:id,name', 'items'])
            ->latest()->paginate(min(max((int) $request->query('per_page', 20), 1), 50));
        $page->getCollection()->transform(function (B2bRfq $rfq) use ($business): B2bRfq {
            $isBuyer = (int) $rfq->buyer_business_id === (int) $business->id;
            $rfq->setRelation('quotes', $rfq->quotes()
                ->when(! $isBuyer, fn ($query) => $query->where('supplier_business_id', $business->id))
                ->with('supplier:id,name')->get());
            return $rfq;
        });
        return response()->json($page);
    }

    public function store(Request $request, Business $business): JsonResponse
    {
        $this->ensureBuyer($business);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'currency_code' => ['required', 'regex:/^[A-Za-z]{3}$/'],
            'needed_by' => ['nullable', 'date', 'after_or_equal:today'],
            'destination_country' => ['nullable', 'regex:/^[A-Za-z]{2}$/'],
            'destination_city' => ['nullable', 'string', 'max:120'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_name' => ['required', 'string', 'max:180'],
            'items.*.specification' => ['nullable', 'string', 'max:1000'],
            'items.*.sku' => ['nullable', 'string', 'max:100'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000000'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
        ]);
        $rfq = DB::transaction(function () use ($request, $business, $data): B2bRfq {
            $rfq = B2bRfq::query()->create([
                'buyer_business_id' => $business->id,
                'rfq_number' => 'CH-RFQ-'.Str::upper((string) Str::ulid()),
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'currency_code' => strtoupper($data['currency_code']),
                'needed_by' => $data['needed_by'] ?? null,
                'destination_country' => isset($data['destination_country']) ? strtoupper($data['destination_country']) : null,
                'destination_city' => $data['destination_city'] ?? null,
                'status' => 'open',
                'created_by' => $request->user()->id,
            ]);
            $rfq->items()->createMany(array_map(fn ($item) => [
                'product_name' => $item['product_name'],
                'specification' => $item['specification'] ?? null,
                'sku' => $item['sku'] ?? null,
                'quantity' => $item['quantity'],
                'unit' => $item['unit'] ?? 'pcs',
            ], $data['items']));
            return $rfq->load('items');
        });
        return response()->json(['rfq' => $rfq, 'message' => 'RFQ published to eligible suppliers.'], 201);
    }

    public function show(Business $business, B2bRfq $rfq): JsonResponse
    {
        $this->visibleRfq($business, $rfq);
        if ($business->business_type === 'seller') {
            abort_unless((int) $rfq->buyer_business_id === (int) $business->id, 404);
        } else {
            $this->ensureSupplier($business);
        }
        $isBuyer = (int) $rfq->buyer_business_id === (int) $business->id;
        $rfq->load(['buyer:id,name', 'items']);
        $rfq->setRelation('quotes', $rfq->quotes()
            ->when(! $isBuyer, fn ($query) => $query->where('supplier_business_id', $business->id))
            ->with('supplier:id,name')->get());
        $canReadNegotiation = $isBuyer || $rfq->quotes()->where('supplier_business_id', $business->id)->exists();
        $rfq->setRelation('messages', $canReadNegotiation
            ? $rfq->messages()->with('senderBusiness:id,name')->orderBy('created_at')->get()
            : collect());
        return response()->json($rfq);
    }

    public function submitQuote(Request $request, Business $business, B2bRfq $rfq): JsonResponse
    {
        $this->ensureSupplier($business);
        abort_unless(in_array($rfq->status, ['open', 'quoted'], true), 409, 'This RFQ is no longer accepting quotations.');
        $data = $request->validate([
            'currency_code' => ['required', 'regex:/^[A-Za-z]{3}$/'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:today'],
            'lead_time_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'incoterm' => ['nullable', 'string', 'max:12'],
            'terms' => ['nullable', 'string', 'max:4000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.rfq_item_id' => ['required', 'integer', Rule::exists('b2b_rfq_items', 'id')->where('rfq_id', $rfq->id), 'distinct'],
            'items.*.unit_cost_minor' => ['required', 'integer', 'min:0', 'max:999999999999'],
        ]);
        abort_unless(strtoupper($data['currency_code']) === $rfq->currency_code, 422, 'Quotation currency must match the RFQ currency.');
        $requested = $rfq->items()->get()->keyBy('id');
        abort_unless(count($data['items']) === $requested->count(), 422, 'Quote every requested RFQ line exactly once.');
        $lines = [];
        $total = 0;
        foreach ($data['items'] as $line) {
            $item = $requested->get($line['rfq_item_id']);
            $unit = (int) $line['unit_cost_minor'];
            $qty = (int) $item->quantity;
            abort_if($unit > 0 && $qty > intdiv(999999999999, $unit), 422, 'Quotation line total exceeds the supported limit.');
            $lineTotal = $qty * $unit;
            abort_if($total > 999999999999 - $lineTotal, 422, 'Quotation total exceeds the supported limit.');
            $total += $lineTotal;
            $lines[] = ['rfq_item_id' => $item->id, 'product_name' => $item->product_name, 'quantity' => $qty, 'unit' => $item->unit, 'unit_cost_minor' => $unit, 'line_total_minor' => $lineTotal];
        }
        abort_if($total < 1, 422, 'Quotation total must be greater than zero.');
        $quote = DB::transaction(function () use ($request, $business, $rfq, $data, $lines, $total): B2bQuote {
            $locked = B2bRfq::query()->lockForUpdate()->findOrFail($rfq->id);
            abort_unless(in_array($locked->status, ['open', 'quoted'], true), 409);
            $quote = B2bQuote::query()->where('rfq_id', $locked->id)->where('supplier_business_id', $business->id)->lockForUpdate()->first();
            if ($quote) {
                abort_unless(in_array($quote->status, ['submitted', 'countered'], true), 409, 'This quotation can no longer be revised.');
                $quote->update([
                    'currency_code' => strtoupper($data['currency_code']), 'total_minor' => $total,
                    'valid_until' => $data['valid_until'] ?? null, 'lead_time_days' => $data['lead_time_days'] ?? null,
                    'incoterm' => $data['incoterm'] ?? null, 'terms' => $data['terms'] ?? null,
                    'items' => $lines, 'status' => 'submitted', 'revision' => $quote->revision + 1,
                ]);
            } else {
                $quote = B2bQuote::query()->create([
                    'rfq_id' => $locked->id, 'supplier_business_id' => $business->id,
                    'quote_number' => 'CH-QT-'.Str::upper((string) Str::ulid()),
                    'currency_code' => strtoupper($data['currency_code']), 'total_minor' => $total,
                    'valid_until' => $data['valid_until'] ?? null, 'lead_time_days' => $data['lead_time_days'] ?? null,
                    'incoterm' => $data['incoterm'] ?? null, 'terms' => $data['terms'] ?? null,
                    'items' => $lines, 'status' => 'submitted', 'revision' => 1,
                    'created_by' => $request->user()->id,
                ]);
            }
            $locked->update(['status' => 'quoted']);
            return $quote->fresh('supplier:id,name');
        });
        return response()->json(['quote' => $quote, 'message' => 'Quotation submitted. The buyer may review it or continue negotiation.'], 201);
    }

    public function message(Request $request, Business $business, B2bRfq $rfq): JsonResponse
    {
        $this->visibleRfq($business, $rfq);
        $this->ensureParticipant($business, $rfq);
        $data = $request->validate(['message' => ['required', 'string', 'min:2', 'max:3000']]);
        $message = B2bRfqMessage::query()->create([
            'rfq_id' => $rfq->id, 'sender_business_id' => $business->id,
            'sender_user_id' => $request->user()->id, 'message' => $data['message'],
        ]);
        return response()->json(['message' => $message->load('senderBusiness:id,name')], 201);
    }

    public function acceptQuote(Request $request, Business $business, B2bRfq $rfq, B2bQuote $quote): JsonResponse
    {
        $this->ensureBuyer($business);
        abort_unless((int) $rfq->buyer_business_id === (int) $business->id && (int) $quote->rfq_id === (int) $rfq->id, 404);
        $accepted = DB::transaction(function () use ($request, $rfq, $quote): B2bQuote {
            $lockedRfq = B2bRfq::query()->lockForUpdate()->findOrFail($rfq->id);
            abort_unless(in_array($lockedRfq->status, ['open', 'quoted'], true), 409, 'This RFQ is already closed.');
            $lockedQuote = B2bQuote::query()->where('rfq_id', $lockedRfq->id)->lockForUpdate()->findOrFail($quote->id);
            abort_unless($lockedQuote->status === 'submitted' && (!$lockedQuote->valid_until || $lockedQuote->valid_until->isToday() || $lockedQuote->valid_until->isFuture()), 422, 'This quotation is not currently valid.');
            $lockedQuote->update(['status' => 'accepted']);
            B2bQuote::query()->where('rfq_id', $lockedRfq->id)->where('id', '!=', $lockedQuote->id)->whereIn('status', ['submitted', 'countered'])->update(['status' => 'declined']);
            $lockedRfq->update(['status' => 'accepted', 'accepted_quote_id' => $lockedQuote->id]);
            B2bRfqMessage::query()->create([
                'rfq_id' => $lockedRfq->id, 'sender_business_id' => $lockedRfq->buyer_business_id,
                'sender_user_id' => $request->user()->id, 'message' => 'Quotation '.$lockedQuote->quote_number.' accepted. Create a confirmed wholesale order separately.',
            ]);
            return $lockedQuote->fresh('supplier:id,name');
        });
        return response()->json(['quote' => $accepted, 'message' => 'Quotation accepted. This records commercial acceptance only; it does not create an order, reserve stock, or process payment.']);
    }

    private function ensureParticipant(Business $business, B2bRfq $rfq): void
    {
        $isBuyer = (int) $rfq->buyer_business_id === (int) $business->id;
        $hasQuoted = $rfq->quotes()->where('supplier_business_id', $business->id)->exists();
        abort_unless($isBuyer || $hasQuoted, 404);
    }
}
