<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Partial deliveries. A sale confirmed with staged delivery keeps its goods in
 * stock; each shipment then takes out its own quantities. `closed_qty` is the
 * part of an order that will never come (sales: credited, purchases: dropped).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->boolean('staged_delivery')->default(false);
        });
        Schema::table('sale_lines', function (Blueprint $table) {
            $table->decimal('delivered_qty', 12, 3)->default(0);
            $table->decimal('closed_qty', 12, 3)->default(0);
        });
        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->decimal('closed_qty', 12, 3)->default(0);
        });
        Schema::table('shipments', function (Blueprint $table) {
            $table->foreignId('warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->foreignId('backorder_of_id')->nullable()->constrained('shipments')->nullOnDelete();
        });
        Schema::create('shipment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
            $table->foreignId('sale_line_id')->constrained('sale_lines')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_cost', 14, 6)->default(0); // cost when the goods left
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_lines');
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('backorder_of_id');
            $table->dropConstrainedForeignId('warehouse_id');
        });
        Schema::table('purchase_order_lines', fn (Blueprint $table) => $table->dropColumn('closed_qty'));
        Schema::table('sale_lines', fn (Blueprint $table) => $table->dropColumn(['delivered_qty', 'closed_qty']));
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('staged_delivery'));
    }
};
