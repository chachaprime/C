<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_assignments', function (Blueprint $table): void {
            $table->string('proof_photo_path')->nullable()->after('delivery_note');
            $table->string('recipient_signature_path')->nullable()->after('proof_photo_path');
            $table->timestamp('proof_submitted_at')->nullable()->after('recipient_signature_path');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_assignments', function (Blueprint $table): void {
            $table->dropColumn(['proof_photo_path', 'recipient_signature_path', 'proof_submitted_at']);
        });
    }
};
