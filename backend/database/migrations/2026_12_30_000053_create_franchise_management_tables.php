<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('franchise_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('business_id')->nullable()->constrained('businesses')->nullOnDelete();
            $table->string('proposed_name', 180);
            $table->string('legal_name', 180);
            $table->string('registration_number', 100)->nullable();
            $table->foreignId('country_id')->constrained()->restrictOnDelete();
            $table->foreignId('city_id')->constrained()->restrictOnDelete();
            $table->string('contact_name', 120);
            $table->string('email', 180);
            $table->string('phone', 40);
            $table->string('address', 500);
            $table->text('business_plan')->nullable();
            $table->string('status', 24)->default('pending_review')->index();
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });

        Schema::create('franchise_branches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('franchise_business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('city_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('branch_name', 160);
            $table->string('branch_code', 40);
            $table->string('address', 500);
            $table->string('phone', 40)->nullable();
            $table->string('status', 20)->default('active')->index();
            $table->date('opened_on')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['franchise_business_id', 'branch_code']);
            $table->index(['franchise_business_id', 'city_id', 'status']);
        });

        Schema::create('franchise_branch_staff', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained('franchise_branches')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('role_code', 32)->default('staff');
            $table->string('status', 20)->default('active');
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('franchise_royalty_policies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('franchise_business_id')->unique()->constrained('businesses')->restrictOnDelete();
            $table->unsignedSmallInteger('rate_basis_points')->default(0);
            $table->unsignedBigInteger('fixed_monthly_fee_minor')->default(0);
            $table->char('currency_code', 3)->default('CNY');
            $table->date('effective_from');
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('franchise_royalty_declarations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('franchise_business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('franchise_branches')->restrictOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('gross_sales_minor');
            $table->unsignedSmallInteger('rate_basis_points');
            $table->unsignedBigInteger('fixed_fee_minor')->default(0);
            $table->unsignedBigInteger('royalty_amount_minor');
            $table->string('status', 24)->default('submitted')->index();
            $table->text('declaration_note')->nullable();
            $table->text('review_note')->nullable();
            $table->foreignId('declared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'period_start', 'period_end'], 'franchise_royalty_period_unique');
            $table->index(['franchise_business_id', 'status', 'period_start'], 'frd_business_status_period_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_royalty_declarations');
        Schema::dropIfExists('franchise_royalty_policies');
        Schema::dropIfExists('franchise_branch_staff');
        Schema::dropIfExists('franchise_branches');
        Schema::dropIfExists('franchise_applications');
    }
};
