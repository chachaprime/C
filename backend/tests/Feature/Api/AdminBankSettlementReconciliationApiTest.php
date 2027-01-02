<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AdminBankSettlementReconciliationApiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role = Role::query()->firstOrCreate(['code' => 'super_admin'], [
            'name' => 'Super Admin', 'guard_name' => 'web', 'is_system' => true,
        ]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);
        return $user;
    }

    private function importProviderStatement(): void
    {
        $this->post('/api/v1/admin/access/provider-settlements/import', [
            'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'pk-sandbox',
            'environment' => 'sandbox',
            'currency_code' => 'PKR',
            'statement' => UploadedFile::fake()->createWithContent(
                'provider.csv',
                "provider_reference,settlement_reference,gross_amount_minor,fee_amount_minor,net_amount_minor,currency_code,settled_at\n"
                ."PROV-TXN-1,SETTLE-001,12500,250,12250,PKR,2026-12-29T10:00:00Z\n"
                ."PROV-TXN-2,SETTLE-001,5000,100,4900,PKR,2026-12-29T10:00:00Z\n"
            ),
        ])->assertCreated();
    }

    public function test_bank_credit_matches_aggregate_provider_net_for_same_settlement_reference_and_currency(): void
    {
        $user = User::factory()->create();
        $order = $user->orders()->create([
            'order_number' => 'CH-BANK-'.strtoupper(uniqid()),
            'status' => 'pending', 'payment_status' => 'paid', 'payment_method' => 'payfast_pk',
            'currency_code' => 'PKR', 'subtotal' => '125.00', 'shipping_total' => '0.00',
            'tax_total' => '0.00', 'grand_total' => '125.00',
            'shipping_address' => ['country' => 'Pakistan'],
        ]);
        \App\Models\PaymentAttempt::query()->create([
            'order_id' => $order->id, 'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'pk-sandbox', 'environment' => 'sandbox',
            'idempotency_key' => 'bank-'.$order->id, 'provider_reference' => 'PROV-TXN-1',
            'amount_minor' => 12500, 'currency_code' => 'PKR', 'status' => 'succeeded',
        ]);
        \App\Models\PaymentAttempt::query()->create([
            'order_id' => $order->id, 'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'pk-sandbox', 'environment' => 'sandbox',
            'idempotency_key' => 'bank-second-'.$order->id, 'provider_reference' => 'PROV-TXN-2',
            'amount_minor' => 5000, 'currency_code' => 'PKR', 'status' => 'succeeded',
        ]);
        \App\Models\PaymentProviderAccount::query()->create([
            'provider_code' => 'payfast_pk', 'display_name' => 'PayFast Pakistan',
            'country_code' => 'PK', 'environment' => 'sandbox',
            'merchant_account_ref' => 'pk-sandbox', 'settlement_currency' => 'PKR',
            'presentment_currencies' => ['PKR'], 'onboarding_status' => 'sandbox_tested',
            'is_enabled' => false,
        ]);

        $this->actingAs($this->admin(), 'sanctum');
        $this->importProviderStatement();
        $bankCsv = "bank_transaction_reference,settlement_reference,credit_amount_minor,currency_code,value_date\n"
            ."BANK-TXN-9,SETTLE-001,17150,PKR,2026-12-30T09:00:00Z\n";
        $this->post('/api/v1/admin/access/bank-settlements/import', [
            'bank_name' => 'Example Bank', 'bank_account_ref' => 'acct-test-01',
            'currency_code' => 'PKR',
            'statement' => UploadedFile::fake()->createWithContent('bank.csv', $bankCsv),
        ])->assertCreated()
            ->assertJsonPath('data.matched_count', 1)
            ->assertJsonPath('data.review_count', 0);

        $this->assertDatabaseHas('bank_statement_rows', [
            'bank_transaction_reference' => 'BANK-TXN-9',
            'credit_amount_minor' => 17150,
            'reconciliation_status' => 'matched',
        ]);
        $this->assertDatabaseCount('payment_ledger_journals', 0);
    }

    public function test_bank_credit_amount_mismatch_is_flagged_for_review(): void
    {
        $user = User::factory()->create();
        $order = $user->orders()->create([
            'order_number' => 'CH-BANK-MISMATCH-'.strtoupper(uniqid()),
            'status' => 'pending', 'payment_status' => 'paid', 'payment_method' => 'payfast_pk',
            'currency_code' => 'PKR', 'subtotal' => '125.00', 'shipping_total' => '0.00',
            'tax_total' => '0.00', 'grand_total' => '125.00',
            'shipping_address' => ['country' => 'Pakistan'],
        ]);
        \App\Models\PaymentAttempt::query()->create([
            'order_id' => $order->id, 'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'pk-sandbox', 'environment' => 'sandbox',
            'idempotency_key' => 'bank-mismatch-'.$order->id, 'provider_reference' => 'PROV-TXN-X',
            'amount_minor' => 12500, 'currency_code' => 'PKR', 'status' => 'succeeded',
        ]);
        \App\Models\PaymentProviderAccount::query()->create([
            'provider_code' => 'payfast_pk', 'display_name' => 'PayFast Pakistan',
            'country_code' => 'PK', 'environment' => 'sandbox',
            'merchant_account_ref' => 'pk-sandbox', 'settlement_currency' => 'PKR',
            'presentment_currencies' => ['PKR'], 'onboarding_status' => 'sandbox_tested',
            'is_enabled' => false,
        ]);
        $this->actingAs($this->admin(), 'sanctum');
        $this->post('/api/v1/admin/access/provider-settlements/import', [
            'provider_code' => 'payfast_pk', 'merchant_account_ref' => 'pk-sandbox',
            'environment' => 'sandbox', 'currency_code' => 'PKR',
            'statement' => UploadedFile::fake()->createWithContent('provider.csv',
                "provider_reference,settlement_reference,gross_amount_minor,fee_amount_minor,net_amount_minor,currency_code,settled_at\nPROV-TXN-X,SETTLE-X,12500,250,12250,PKR,\n"),
        ])->assertCreated();

        $this->post('/api/v1/admin/access/bank-settlements/import', [
            'bank_name' => 'Example Bank', 'bank_account_ref' => 'acct-test-02',
            'currency_code' => 'PKR',
            'statement' => UploadedFile::fake()->createWithContent('bank.csv',
                "bank_transaction_reference,settlement_reference,credit_amount_minor,currency_code,value_date\nBANK-TXN-X,SETTLE-X,12000,PKR,\n"),
        ])->assertCreated()->assertJsonPath('data.review_count', 1);

        $this->assertDatabaseHas('bank_statement_rows', [
            'bank_transaction_reference' => 'BANK-TXN-X',
            'reconciliation_status' => 'review_required',
        ]);
    }

    public function test_exact_bank_statement_file_cannot_be_imported_twice(): void
    {
        $this->actingAs($this->admin(), 'sanctum');
        $csv = "bank_transaction_reference,settlement_reference,credit_amount_minor,currency_code,value_date\nBANK-DUP,SET-NONE,1000,PKR,\n";
        $payload = ['bank_name' => 'Example Bank', 'bank_account_ref' => 'acct-dup', 'currency_code' => 'PKR'];
        $this->post('/api/v1/admin/access/bank-settlements/import', [
            ...$payload, 'statement' => UploadedFile::fake()->createWithContent('bank.csv', $csv),
        ])->assertCreated();
        $this->post('/api/v1/admin/access/bank-settlements/import', [
            ...$payload, 'statement' => UploadedFile::fake()->createWithContent('bank.csv', $csv),
        ])->assertStatus(409);
    }
}
