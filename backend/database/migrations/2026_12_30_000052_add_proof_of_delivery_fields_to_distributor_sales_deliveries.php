<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('distributor_sales_deliveries', function (Blueprint $table): void {
            $table->string('recipient_name', 160)->nullable()->after('proof_note');
            $table->string('recipient_phone', 40)->nullable()->after('recipient_name');
            $table->string('proof_photo_path')->nullable()->after('recipient_phone');
            $table->string('recipient_signature_path')->nullable()->after('proof_photo_path');
            $table->decimal('proof_latitude', 10, 7)->nullable()->after('recipient_signature_path');
            $table->decimal('proof_longitude', 10, 7)->nullable()->after('proof_latitude');
            $table->timestamp('proof_submitted_at')->nullable()->after('proof_longitude');
        });
    }

    public function down(): void
    {
        Schema::table('distributor_sales_deliveries', function (Blueprint $table): void {
            $table->dropColumn([
                'recipient_name', 'recipient_phone', 'proof_photo_path',
                'recipient_signature_path', 'proof_latitude', 'proof_longitude',
                'proof_submitted_at',
            ]);
        });
    }
};
