<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ProductCsvApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $user = User::factory()->create();
        $role = Role::query()->create([
            'name' => 'Seller',
            'code' => 'seller',
            'guard_name' => 'web',
            'is_system' => true,
        ]);
        $permissions = collect([
            ['name' => 'View products', 'code' => 'products.view'],
            ['name' => 'Create products', 'code' => 'products.create'],
            ['name' => 'Update products', 'code' => 'products.update'],
        ])->map(fn (array $permission): Permission => Permission::query()->create([
            ...$permission,
            'module' => 'products',
        ]));
        $role->permissions()->attach($permissions->pluck('id')->all());

        $business = Business::query()->create([
            'name' => 'CSV Test Store',
            'slug' => 'csv-test-store',
            'business_type' => 'seller',
            'status' => 'active',
            'created_by' => $user->id,
        ]);
        $business->members()->attach($user->id, [
            'role_id' => $role->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return compact('user', 'business');
    }

    private function csv(array $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, [
            'sku', 'name', 'description', 'category_id', 'currency_code', 'price',
            'wholesale_price', 'minimum_order_quantity', 'lead_time_days', 'stock_quantity', 'status',
        ]);
        foreach ($rows as $row) {
            fputcsv($stream, $row);
        }
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);

        return chr(239).chr(187).chr(191).$content;
    }

    private function row(string $sku, string $name = 'Bulk Product'): array
    {
        return [
            $sku, $name, 'CSV description', '', 'USD', '25.00', '18.00', '10', '6', '80', 'draft',
        ];
    }

    public function test_business_member_can_import_products_and_update_existing_skus(): void
    {
        $fixture = $this->fixture();
        Product::query()->create([
            'business_id' => $fixture['business']->id,
            'name' => 'Old Product Name',
            'slug' => 'old-product-name',
            'sku' => 'CSV-UPDATE-1',
            'currency_code' => 'USD',
            'price' => 10,
            'stock_quantity' => 2,
            'status' => 'draft',
        ]);

        $upload = UploadedFile::fake()->createWithContent('products.csv', $this->csv([
            $this->row('CSV-UPDATE-1', 'Updated Product'),
            $this->row('CSV-CREATE-1', 'New Product'),
        ]));

        $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/products/import', ['file' => $upload])
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('total', 2);

        $this->assertDatabaseHas('products', [
            'business_id' => $fixture['business']->id,
            'sku' => 'CSV-UPDATE-1',
            'name' => 'Updated Product',
            'wholesale_price' => '18.00',
            'minimum_order_quantity' => 10,
            'stock_quantity' => 80,
        ]);
        $this->assertDatabaseHas('products', [
            'business_id' => $fixture['business']->id,
            'sku' => 'CSV-CREATE-1',
            'name' => 'New Product',
        ]);
    }

    public function test_import_rejects_invalid_rows_without_partially_creating_products(): void
    {
        $fixture = $this->fixture();
        $upload = UploadedFile::fake()->createWithContent('products.csv', $this->csv([
            $this->row('CSV-GOOD-1', 'Valid Product'),
            ['CSV-BAD-1', '', 'Invalid', '', 'USD', '-5', '', '0', '', '-1', 'unknown'],
        ]));

        $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/products/import', ['file' => $upload])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'No products were imported. Correct the CSV errors and try again.');

        $this->assertDatabaseMissing('products', ['sku' => 'CSV-GOOD-1']);
        $this->assertDatabaseMissing('products', ['sku' => 'CSV-BAD-1']);
    }

    public function test_import_rejects_duplicate_skus_in_one_file(): void
    {
        $fixture = $this->fixture();
        $upload = UploadedFile::fake()->createWithContent('products.csv', $this->csv([
            $this->row('DUPLICATE-1', 'First Product'),
            $this->row('DUPLICATE-1', 'Second Product'),
        ]));

        $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/products/import', ['file' => $upload])
            ->assertUnprocessable()
            ->assertJsonFragment(['Duplicate SKU values found in the CSV: DUPLICATE-1']);

        $this->assertDatabaseMissing('products', ['sku' => 'DUPLICATE-1']);
    }

    public function test_import_cannot_claim_a_sku_owned_by_another_business(): void
    {
        $fixture = $this->fixture();
        $other = Business::query()->create([
            'name' => 'Other CSV Store',
            'slug' => 'other-csv-store',
            'business_type' => 'seller',
            'status' => 'active',
            'created_by' => $fixture['user']->id,
        ]);
        Product::query()->create([
            'business_id' => $other->id,
            'name' => 'Protected Product',
            'slug' => 'protected-product',
            'sku' => 'OWNED-SKU',
            'currency_code' => 'USD',
            'price' => 15,
            'stock_quantity' => 4,
            'status' => 'draft',
        ]);
        $upload = UploadedFile::fake()->createWithContent('products.csv', $this->csv([
            $this->row('OWNED-SKU', 'Attempted Takeover'),
        ]));

        $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/products/import', ['file' => $upload])
            ->assertUnprocessable();

        $this->assertDatabaseHas('products', [
            'business_id' => $other->id,
            'sku' => 'OWNED-SKU',
            'name' => 'Protected Product',
        ]);
    }

    public function test_business_member_can_download_the_import_template_with_utf8_bom(): void
    {
        $fixture = $this->fixture();

        $response = $this->actingAs($fixture['user'])
            ->get('/api/v1/businesses/'.$fixture['business']->id.'/products/template')
            ->assertOk()
            ->assertDownload('chacha-product-import-template.csv');

        $content = $response->streamedContent();
        $this->assertStringStartsWith(chr(239).chr(187).chr(191), $content);
        $this->assertStringContainsString('sku,name,description,category_id', $content);
    }

    public function test_business_member_can_export_only_their_products_as_csv(): void
    {
        $fixture = $this->fixture();
        Product::query()->create([
            'business_id' => $fixture['business']->id,
            'name' => '=Unsafe Formula',
            'slug' => 'unsafe-formula',
            'sku' => 'EXPORT-1',
            'currency_code' => 'USD',
            'price' => 20,
            'wholesale_price' => 15,
            'minimum_order_quantity' => 5,
            'stock_quantity' => 10,
            'status' => 'draft',
        ]);

        $response = $this->actingAs($fixture['user'])
            ->get('/api/v1/businesses/'.$fixture['business']->id.'/products/export')
            ->assertOk()
            ->assertDownload('chacha-products-'.$fixture['business']->id.'.csv');

        $this->assertStringContainsString("'=Unsafe Formula", $response->streamedContent());
        $this->assertStringContainsString('EXPORT-1', $response->streamedContent());
        $this->assertStringContainsString('minimum_order_quantity', $response->streamedContent());
    }
}
