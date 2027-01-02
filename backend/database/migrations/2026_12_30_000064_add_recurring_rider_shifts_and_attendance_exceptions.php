<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rider_shift_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rider_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 120);
            $table->unsignedTinyInteger('weekday');
            $table->time('starts_at_local');
            $table->unsignedInteger('duration_minutes');
            $table->string('timezone', 64)->default('UTC');
            $table->unsignedSmallInteger('grace_minutes')->default(10);
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['is_active', 'weekday', 'effective_from']);
        });

        Schema::table('rider_shifts', function (Blueprint $table): void {
            $table->foreignId('template_id')->nullable()->after('rider_id')->constrained('rider_shift_templates')->nullOnDelete();
            $table->unique(['template_id', 'starts_at'], 'rider_shift_template_start_unique');
        });

        Schema::table('rider_attendances', function (Blueprint $table): void {
            $table->string('exception_code', 32)->nullable()->index();
            $table->text('exception_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rider_attendances', function (Blueprint $table): void {
            $table->dropIndex('rider_attendances_exception_code_index');
            $table->dropColumn(['exception_code', 'exception_note']);
        });
        if (DB::connection()->getDriverName() === 'mysql') {
            Schema::table('rider_shifts', function (Blueprint $table): void {
                // The composite unique index is also the FK's supporting index on MySQL.
                $table->index('template_id', 'rider_shift_template_fk_idx');
                $table->dropUnique('rider_shift_template_start_unique');
                $table->dropForeign('rider_shifts_template_id_foreign');
                $table->dropIndex('rider_shift_template_fk_idx');
                $table->dropColumn('template_id');
            });
        } else {
            Schema::table('rider_shifts', function (Blueprint $table): void {
                $table->dropUnique('rider_shift_template_start_unique');
                $table->dropConstrainedForeignId('template_id');
            });
        }
        Schema::dropIfExists('rider_shift_templates');
    }
};
