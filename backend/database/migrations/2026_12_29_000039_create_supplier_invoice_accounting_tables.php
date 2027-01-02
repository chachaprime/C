<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('supplier_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->string('invoice_number', 120);
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('total_minor');
            $table->unsignedBigInteger('paid_minor')->default(0);
            $table->date('invoice_date');
            $table->date('due_date')->nullable();
            $table->string('status', 24)->default('pending_review');
            $table->text('evidence_note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['supplier_id', 'invoice_number']);
            $table->index(['business_id', 'status', 'currency_code', 'due_date'], 'sup_inv_biz_stat_curr_due_idx');
            $table->index(['purchase_order_id', 'status']);
        });

        Schema::create('supplier_invoice_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_item_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity_invoiced');
            $table->unsignedBigInteger('unit_cost_minor');
            $table->unsignedBigInteger('line_total_minor');
            $table->timestamps();
            $table->unique(['supplier_invoice_id', 'purchase_order_item_id'], 'supplier_invoice_po_line_unique');
        });

        Schema::create('supplier_invoice_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_invoice_id')->constrained()->restrictOnDelete();
            $table->string('event_type', 32);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->text('note')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['supplier_invoice_id', 'created_at']);
        });

        Schema::create('supplier_invoice_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_invoice_id')->constrained()->restrictOnDelete();
            $table->string('bank_account_ref', 128);
            $table->string('bank_transaction_reference', 191);
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->date('value_date')->nullable();
            $table->char('statement_file_sha256', 64);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->unique(['bank_account_ref', 'bank_transaction_reference'], 'supplier_invoice_bank_tx_unique');
            $table->index(['supplier_invoice_id', 'recorded_at']);
            $table->index(['statement_file_sha256']);
        });

        $now = now();
        foreach ([
            ['inventory_asset', 'Inventory asset', 'asset', 'debit', 'Inventory value recognized from matched supplier invoices.'],
            ['supplier_accounts_payable', 'Supplier accounts payable', 'liability', 'credit', 'Approved supplier invoices awaiting bank-verified payment matching.'],
        ] as [$code, $name, $type, $normal, $description]) {
            DB::table('payment_ledger_accounts')->updateOrInsert(
                ['account_code' => $code],
                ['account_name' => $name, 'account_type' => $type, 'normal_balance' => $normal, 'description' => $description, 'is_system' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_invoice_payments');
        Schema::dropIfExists('supplier_invoice_events');
        Schema::dropIfExists('supplier_invoice_items');
        Schema::dropIfExists('supplier_invoices');
        DB::table('payment_ledger_accounts')->whereIn('account_code', ['inventory_asset', 'supplier_accounts_payable'])->delete();
    }
};
