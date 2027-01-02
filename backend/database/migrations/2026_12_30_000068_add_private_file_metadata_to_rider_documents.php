<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rider_documents', function (Blueprint $table): void {
            $table->string('file_path', 500)->nullable()->after('document_reference');
            $table->string('original_filename', 255)->nullable()->after('file_path');
            $table->string('mime_type', 120)->nullable()->after('original_filename');
            $table->unsignedBigInteger('file_size')->nullable()->after('mime_type');
        });
    }

    public function down(): void
    {
        Schema::table('rider_documents', function (Blueprint $table): void {
            $table->dropColumn(['file_path', 'original_filename', 'mime_type', 'file_size']);
        });
    }
};
