<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SellerProductController extends Controller
{
    public function index(Request $request, Business $business): JsonResponse
    {
        $products = Product::query()
            ->where('business_id', $business->id)
            ->with(['category:id,name,slug', 'images:id,product_id,path,alt_text,is_primary', 'variants' => fn ($query) => $query->where('is_active', true)])
            ->latest()
            ->paginate(min((int) $request->query('per_page', 20), 48));

        return response()->json($products);
    }

    public function template()
    {
        return response()->streamDownload(function (): void {
            $output = fopen('php://output', 'w');
            if ($output === false) {
                return;
            }

            fwrite($output, chr(239).chr(187).chr(191));
            fputcsv($output, [
                'sku', 'name', 'description', 'category_id', 'currency_code', 'price',
                'wholesale_price', 'minimum_order_quantity', 'lead_time_days', 'stock_quantity', 'status',
            ]);
            fclose($output);
        }, 'chacha-product-import-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function export(Request $request, Business $business)
    {
        $query = Product::query()->where('business_id', $business->id)->orderBy('id');

        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'w');
            if ($output === false) {
                return;
            }

            fwrite($output, chr(239).chr(187).chr(191));
            fputcsv($output, [
                'sku', 'name', 'description', 'category_id', 'currency_code', 'price',
                'wholesale_price', 'minimum_order_quantity', 'lead_time_days', 'stock_quantity', 'status',
            ]);

            $query->chunk(500, function ($products) use ($output): void {
                foreach ($products as $product) {
                    fputcsv($output, [
                        $this->spreadsheetSafe($product->sku),
                        $this->spreadsheetSafe($product->name),
                        $this->spreadsheetSafe($product->description),
                        $product->category_id,
                        $product->currency_code,
                        $product->price,
                        $product->wholesale_price,
                        $product->minimum_order_quantity,
                        $product->lead_time_days,
                        $product->stock_quantity,
                        $product->status,
                    ]);
                }
            });

            fclose($output);
        }, 'chacha-products-'.$business->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function import(Request $request, Business $business): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
        ]);

        $handle = fopen($request->file('file')->getRealPath(), 'r');
        if ($handle === false) {
            return response()->json(['message' => 'The CSV file could not be read.'], 422);
        }

        $headers = fgetcsv($handle);
        $expected = [
            'sku', 'name', 'description', 'category_id', 'currency_code', 'price',
            'wholesale_price', 'minimum_order_quantity', 'lead_time_days', 'stock_quantity', 'status',
        ];
        if (is_array($headers) && isset($headers[0])) {
            $headers[0] = str_starts_with((string) $headers[0], chr(239).chr(187).chr(191))
                ? substr((string) $headers[0], 3)
                : (string) $headers[0];
        }
        if ($headers !== $expected) {
            fclose($handle);
            return response()->json([
                'message' => 'CSV headers do not match the CHACHA product template.',
                'expected_headers' => $expected,
            ], 422);
        }

        $rows = [];
        $errors = [];
        $line = 1;
        while (($values = fgetcsv($handle)) !== false) {
            $line++;
            if (count($values) === 1 && trim((string) $values[0]) === '') {
                continue;
            }
            if (count($values) !== count($expected)) {
                $errors[] = ['row' => $line, 'errors' => ['The row has an incorrect number of columns.']];
                continue;
            }
            $row = array_combine($expected, $values);
            foreach (['description', 'category_id', 'wholesale_price', 'lead_time_days'] as $nullableField) {
                if (isset($row[$nullableField]) && trim((string) $row[$nullableField]) === '') {
                    $row[$nullableField] = null;
                }
            }
            $validator = Validator::make($row, [
                'sku' => ['required', 'string', 'max:100'],
                'name' => ['required', 'string', 'max:180'],
                'description' => ['nullable', 'string', 'max:10000'],
                'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('is_active', true)],
                'currency_code' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
                'price' => ['required', 'numeric', 'min:0', 'max:999999999999'],
                'wholesale_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
                'minimum_order_quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
                'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
                'stock_quantity' => ['required', 'integer', 'min:0', 'max:4294967295'],
                'status' => ['required', Rule::in(['draft', 'active', 'archived'])],
            ]);
            if ($validator->fails()) {
                $errors[] = ['row' => $line, 'errors' => $validator->errors()->all()];
                continue;
            }
            $rows[] = $validator->validated();
            if (count($rows) + count($errors) > 500) {
                $errors[] = ['row' => $line, 'errors' => ['A maximum of 500 product rows can be imported at once.']];
                break;
            }
        }
        fclose($handle);

        $duplicates = collect($rows)->pluck('sku')->duplicates()->values();
        if ($duplicates->isNotEmpty()) {
            $errors[] = ['row' => null, 'errors' => ['Duplicate SKU values found in the CSV: '.$duplicates->implode(', ')]];
        }
        if ($errors !== []) {
            return response()->json([
                'message' => 'No products were imported. Correct the CSV errors and try again.',
                'errors' => $errors,
            ], 422);
        }

        $created = 0;
        $updated = 0;
        DB::transaction(function () use ($rows, $business, &$created, &$updated): void {
            foreach ($rows as $row) {
                $existing = Product::withTrashed()->where('sku', $row['sku'])->lockForUpdate()->first();
                if ($existing && (int) $existing->business_id !== (int) $business->id) {
                    abort(422, 'SKU '.$row['sku'].' is already assigned to another business.');
                }

                $attributes = [
                    ...$row,
                    'business_id' => $business->id,
                    'approval_status' => 'pending',
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                    'rejection_reason' => null,
                ];
                if ($existing) {
                    if ($existing->trashed()) {
                        $existing->restore();
                    }
                    if ($existing->variants()->where('is_active', true)->exists()) {
                        $attributes['stock_quantity'] = $existing->stock_quantity;
                    }
                    $existing->update($attributes);
                    $updated++;
                } else {
                    $attributes['slug'] = Str::slug($row['name']).'-'.Str::lower(Str::random(6));
                    Product::query()->create($attributes);
                    $created++;
                }
            }
        });

        return response()->json([
            'message' => 'Product CSV import completed.',
            'created' => $created,
            'updated' => $updated,
            'total' => count($rows),
        ]);
    }

    private function spreadsheetSafe(?string $value): ?string
    {
        if ($value !== null && preg_match('/^[=+@\\-\\t\\r]/', $value)) {
            return "'".$value;
        }

        return $value;
    }

    public function store(Request $request, Business $business): JsonResponse
    {
        $data = $this->validated($request);
        $data['business_id'] = $business->id;
        $data['approval_status'] = 'pending';
        $data['reviewed_by'] = null;
        $data['reviewed_at'] = null;
        $data['rejection_reason'] = null;
        $data['slug'] = Str::slug($data['name']).'-'.Str::lower(Str::random(6));

        $product = Product::query()->create($data);

        return response()->json($product->load('category:id,name,slug'), 201);
    }

    public function update(Request $request, Business $business, Product $product): JsonResponse
    {
        abort_unless((int) $product->business_id === (int) $business->id, 404);

        $data = $this->validated($request, $product);
        $data['approval_status'] = 'pending';
        $data['reviewed_by'] = null;
        $data['reviewed_at'] = null;
        $data['rejection_reason'] = null;
        if ($product->variants()->where('is_active', true)->exists()) {
            unset($data['stock_quantity']);
        }
        if ($data['name'] !== $product->name) {
            $data['slug'] = Str::slug($data['name']).'-'.Str::lower(Str::random(6));
        }

        $product->update($data);

        return response()->json($product->fresh()->load('category:id,name,slug'));
    }

    public function destroy(Business $business, Product $product): JsonResponse
    {
        abort_unless((int) $product->business_id === (int) $business->id, 404);
        $product->delete();

        return response()->json(['message' => 'Product archived from the active catalog.']);
    }

    private function validated(Request $request, ?Product $product = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:10000'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('is_active', true)],
            'sku' => ['nullable', 'string', 'max:100', Rule::unique('products', 'sku')->ignore($product?->id)],
            'currency_code' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'price' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'compare_at_price' => ['nullable', 'numeric', 'gte:price', 'max:999999999999'],
            'wholesale_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'minimum_order_quantity' => ['sometimes', 'required', 'integer', 'min:1', 'max:4294967295'],
            'lead_time_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'stock_quantity' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'status' => ['required', Rule::in(['draft', 'active', 'archived'])],
        ]);
    }
}
