<?php

use App\Support\Money;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Remarks and complaints, planned and costed production, purchase requests, returns to suppliers, expected deliveries. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('remarks', function (Blueprint $t) {
            $t->id();
            $t->string('number', 40)->unique();
            $t->string('subject_type', 20); // customer | supplier | purchase | product | employee | work_order
            $t->unsignedBigInteger('subject_id');
            $t->string('kind', 12)->default('remark'); // remark | complaint | suggestion | praise | report
            $t->string('priority', 8)->default('normal'); // low | normal | high
            $t->string('status', 12)->default('open'); // open | in_progress | resolved
            $t->string('title', 160);
            $t->text('body')->nullable();
            $t->date('remark_date');
            $t->date('due_date')->nullable();
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->text('resolution')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->index(['subject_type', 'subject_id']);
            $t->index(['status', 'due_date']);
        });

        Schema::table('bills_of_materials', function (Blueprint $t) {
            $t->decimal('labour_cost', 14, Money::SCALE)->default(0);   // per batch
            $t->decimal('overhead_cost', 14, Money::SCALE)->default(0); // per batch: energy, machine…
            $t->json('steps')->nullable();                               // [{name, minutes}]
        });

        Schema::table('work_orders', function (Blueprint $t) {
            $t->date('planned_start')->nullable();
            $t->date('planned_end')->nullable();
            $t->string('priority', 8)->default('normal');
            $t->string('workshop', 80)->default('');
            $t->foreignId('equipment_id')->nullable()->constrained('equipment')->nullOnDelete();
            $t->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete(); // in charge
            $t->string('notes', 500)->default('');
            $t->json('steps')->nullable(); // [{name, minutes, done_at, done_by}]
            $t->decimal('produced_qty', 12, 3)->default(0);
            $t->decimal('scrap_qty', 12, 3)->default(0);
        });

        Schema::create('production_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('work_order_id')->constrained('work_orders')->cascadeOnDelete();
            $t->date('log_date');
            $t->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $t->decimal('good_qty', 12, 3)->default(0);
            $t->decimal('scrap_qty', 12, 3)->default(0);
            $t->decimal('hours', 7, 2)->default(0);
            $t->decimal('material_cost', 14, Money::SCALE)->default(0);
            $t->decimal('labour_cost', 14, Money::SCALE)->default(0);
            $t->decimal('overhead_cost', 14, Money::SCALE)->default(0);
            $t->string('note', 255)->default('');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->index('log_date');
        });

        // Orders finished before this version: what they made is known, their cost is not.
        DB::table('work_orders')->where('status', 'done')->update(['produced_qty' => DB::raw('quantity')]);

        Schema::create('purchase_requests', function (Blueprint $t) {
            $t->id();
            $t->string('number', 40)->unique();
            $t->string('status', 12)->default('pending'); // pending | approved | rejected | ordered | cancelled
            $t->string('reason', 255)->default('');
            $t->date('needed_by')->nullable();
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 255)->default('');
            $t->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
            $t->foreignId('rfq_id')->nullable()->constrained('rfqs')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('purchase_request_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_request_id')->constrained('purchase_requests')->cascadeOnDelete();
            $t->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $t->decimal('quantity', 12, 3);
            $t->string('note', 160)->default('');
        });

        Schema::table('purchase_orders', fn (Blueprint $t) => $t->date('expected_date')->nullable());
        Schema::table('purchase_order_lines', fn (Blueprint $t) => $t->decimal('returned_qty', 12, 3)->default(0)); // sent back after billing

        Schema::create('supplier_returns', function (Blueprint $t) {
            $t->id();
            $t->string('number', 40)->unique();
            $t->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $t->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $t->foreignId('vendor_bill_id')->nullable()->constrained('vendor_bills')->restrictOnDelete();
            $t->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $t->date('return_date');
            $t->string('reason', 255);
            $t->string('credit_ref', 80)->default(''); // number of the supplier's credit note
            $t->boolean('replacement')->default(false);
            $t->decimal('total_amount', 14, Money::SCALE);
            $t->decimal('vat_amount', 14, Money::SCALE);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('supplier_return_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('supplier_return_id')->constrained('supplier_returns')->cascadeOnDelete();
            $t->foreignId('purchase_order_line_id')->constrained('purchase_order_lines')->restrictOnDelete();
            $t->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $t->decimal('quantity', 12, 3);
            $t->decimal('unit_price', 14, Money::SCALE);
            $t->decimal('tax_rate', 6, 3)->default(0);
        });

        DB::table('feature_flags')->updateOrInsert(['key' => 'remarks'], ['name' => 'Remarks & complaints',
            'description' => 'Remarks, complaints and suggestions about customers, suppliers, purchases, products and staff.', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('feature_flags')->where('key', 'remarks')->delete();
        foreach (['supplier_return_lines', 'supplier_returns', 'purchase_request_lines', 'purchase_requests', 'production_logs', 'remarks'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('purchase_order_lines', fn (Blueprint $t) => $t->dropColumn('returned_qty'));
        Schema::table('purchase_orders', fn (Blueprint $t) => $t->dropColumn('expected_date'));
        Schema::table('work_orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('equipment_id');
            $t->dropConstrainedForeignId('employee_id');
            $t->dropColumn(['planned_start', 'planned_end', 'priority', 'workshop', 'notes', 'steps', 'produced_qty', 'scrap_qty']);
        });
        Schema::table('bills_of_materials', fn (Blueprint $t) => $t->dropColumn(['labour_cost', 'overhead_cost', 'steps']));
    }
};
