<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_transfers', function (Blueprint $table): void {
            $table->string('logistics_status', 24)->default('not_started')->index();
            $table->string('dispatch_reference', 120)->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recipient_name', 160)->nullable();
            $table->unsignedInteger('received_quantity')->nullable();
            $table->string('proof_photo_path')->nullable();
            $table->text('receiving_note')->nullable();
            $table->text('discrepancy_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_transfers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('received_by');
            $table->dropIndex('warehouse_transfers_logistics_status_index');
            $table->dropColumn([
                'logistics_status', 'dispatch_reference', 'dispatched_at', 'received_at',
                'recipient_name', 'received_quantity', 'proof_photo_path',
                'receiving_note', 'discrepancy_note',
            ]);
        });
    }
};
