<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_rule_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commission_rule_id')->constrained()->restrictOnDelete();
            $table->string('event_type', 40);
            $table->decimal('previous_rate', 5, 2)->nullable();
            $table->decimal('new_rate', 5, 2)->nullable();
            $table->boolean('previous_active')->nullable();
            $table->boolean('new_active')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['commission_rule_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_rule_events');
    }
};
