<?php

use App\Support\Money;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Maintenance: the equipment the company uses, its breakdowns, planned servicing and what they cost. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment', function (Blueprint $t) {
            $t->id();
            $t->string('number', 40)->unique();
            $t->string('name', 120);
            $t->string('category', 60)->default('');
            $t->string('serial_number', 80)->default('');
            $t->string('location', 120)->default('');
            $t->foreignId('fixed_asset_id')->nullable()->unique()->constrained('fixed_assets')->nullOnDelete();
            $t->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete(); // who uses it
            $t->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete(); // who sold it
            $t->date('purchase_date')->nullable();
            $t->decimal('purchase_cost', 14, Money::SCALE)->nullable();
            $t->date('warranty_until')->nullable();
            $t->string('status', 10)->default('active'); // active | retired
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });

        Schema::create('maintenance_plans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('equipment_id')->constrained('equipment')->cascadeOnDelete();
            $t->string('name', 120);
            $t->unsignedSmallInteger('every');
            $t->string('unit', 8); // day | month
            $t->date('next_date');
            $t->unsignedSmallInteger('remind_days')->default(7);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->index(['is_active', 'next_date']);
        });

        Schema::create('maintenance_requests', function (Blueprint $t) {
            $t->id();
            $t->string('number', 40)->unique();
            $t->foreignId('equipment_id')->constrained('equipment')->restrictOnDelete();
            $t->foreignId('maintenance_plan_id')->nullable()->constrained('maintenance_plans')->nullOnDelete();
            $t->string('kind', 10);                        // breakdown | service
            $t->string('title', 150);
            $t->text('description')->nullable();
            $t->boolean('urgent')->default(false);
            $t->boolean('stopped')->default(false);        // the equipment cannot be used
            $t->string('status', 12)->default('reported'); // reported | in_progress | done | cancelled
            $t->date('due_date')->nullable();
            $t->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete(); // null: opened by its plan
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete(); // outside repairer
            $t->timestamp('started_at')->nullable();
            $t->timestamp('done_at')->nullable();
            $t->text('resolution')->nullable();
            $t->timestamps();
            $t->index(['status', 'due_date']);
        });

        Schema::create('maintenance_costs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('maintenance_request_id')->constrained('maintenance_requests')->cascadeOnDelete();
            $t->string('label', 200);
            $t->decimal('amount', 14, Money::SCALE); // without TVA
            $t->foreignId('vendor_bill_id')->nullable()->constrained('vendor_bills')->restrictOnDelete();
            $t->foreignId('product_id')->nullable()->constrained('products')->restrictOnDelete(); // part taken from stock
            $t->decimal('quantity', 12, 3)->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });

        DB::table('feature_flags')->updateOrInsert(['key' => 'maintenance'],
            ['name' => 'Maintenance', 'enabled' => true, 'is_locked' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('feature_flags')->where('key', 'maintenance')->delete();
        foreach (['maintenance_costs', 'maintenance_requests', 'maintenance_plans', 'equipment'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
