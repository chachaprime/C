<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_transfers', function (Blueprint $table): void {
            $table->text('discrepancy_resolution_note')->nullable();
            $table->foreignId('discrepancy_resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('discrepancy_resolved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_transfers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('discrepancy_resolved_by');
            $table->dropColumn(['discrepancy_resolution_note', 'discrepancy_resolved_at']);
        });
    }
};
