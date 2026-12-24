<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-step routes: a warehouse can receive in 1 to 3 steps (receive, check,
 * store) and deliver in 1 to 3 steps (pick, pack, ship). Goods on their way sit
 * in zones, which are warehouses of their own under a parent, so nothing can
 * sell them yet they stay in the stock value.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouses', function (Blueprint $t) {
            $t->foreignId('parent_id')->nullable()->constrained('warehouses')->restrictOnDelete();
            $t->string('zone', 12)->nullable(); // reception | shipping | reject
            $t->unsignedTinyInteger('reception_steps')->default(1);
            $t->unsignedTinyInteger('delivery_steps')->default(1);
            $t->unique(['parent_id', 'zone']);
        });
        // Steps the shipment was planned with; null leaves straight from the shelves.
        Schema::table('shipments', fn (Blueprint $t) => $t->unsignedTinyInteger('route_steps')->nullable());

        Schema::create('stock_tasks', function (Blueprint $t) {
            $t->id();
            $t->string('number', 40)->unique();
            $t->string('kind', 10);                    // check | store | pick | pack
            $t->string('status', 10)->default('open'); // open | done | cancelled
            $t->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $t->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->cascadeOnDelete();
            $t->foreignId('shipment_id')->nullable()->constrained('shipments')->cascadeOnDelete();
            $t->unsignedInteger('packages')->nullable();
            $t->decimal('weight', 10, 3)->nullable();
            $t->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('done_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'kind']);
        });
        Schema::create('stock_task_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_task_id')->constrained('stock_tasks')->cascadeOnDelete();
            $t->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $t->foreignId('purchase_order_line_id')->nullable()->constrained('purchase_order_lines')->nullOnDelete();
            $t->foreignId('shipment_line_id')->nullable()->constrained('shipment_lines')->nullOnDelete();
            $t->decimal('quantity', 12, 3);
            $t->decimal('done_qty', 12, 3)->default(0);
            $t->decimal('rejected_qty', 12, 3)->default(0);
            $t->decimal('settled_qty', 12, 3)->default(0); // rejects returned, scrapped or put in stock
            $t->string('note')->default('');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_task_lines');
        Schema::dropIfExists('stock_tasks');
        Schema::table('shipments', fn (Blueprint $t) => $t->dropColumn('route_steps'));
        Schema::table('warehouses', function (Blueprint $t) {
            $t->dropUnique(['parent_id', 'zone']);
            $t->dropConstrainedForeignId('parent_id');
            $t->dropColumn(['zone', 'reception_steps', 'delivery_steps']);
        });
    }
};
