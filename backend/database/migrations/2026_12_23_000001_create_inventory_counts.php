<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Physical inventory (inventaire physique).
 *
 *  - inventory_counts: one count session per warehouse; while it is open the
 *    counted products are frozen there (no stock movement), so the
 *    quantity on the books cannot move under the counters
 *  - inventory_count_lines: one line per product, plus one per lot for
 *    products tracked by lot; book quantity snapshot, counted quantity,
 *    and once validated the difference and its value at average cost (HT)
 *  - account 603 "Variation des stocks" and the mapping `inventory_variation`:
 *    validated differences post Dr/Cr stock against it
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_counts', function (Blueprint $t) {
            $t->id();
            $t->string('number', 40)->unique();
            $t->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $t->date('count_date');
            $t->string('status', 12)->default('counting');   // counting | validated | cancelled
            $t->string('scope', 12)->default('all');          // all | selection
            $t->text('notes')->nullable();
            $t->decimal('total_gain', 14, 3)->default(0);
            $t->decimal('total_loss', 14, 3)->default(0);
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('validated_at')->nullable();
            $t->timestamps();
            $t->index(['warehouse_id', 'status']);
        });

        Schema::create('inventory_count_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('inventory_count_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->foreignId('stock_lot_id')->nullable()->constrained('stock_lots')->nullOnDelete();
            $t->decimal('book_qty', 14, 3)->default(0);
            $t->decimal('counted_qty', 14, 3)->nullable();
            $t->decimal('difference', 14, 3)->default(0);
            $t->decimal('unit_cost', 14, 4)->default(0);
            $t->decimal('value', 14, 3)->default(0);
            $t->string('note', 255)->default('');
            $t->foreignId('counted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('counted_at')->nullable();
            $t->unique(['inventory_count_id', 'product_id', 'stock_lot_id']);
        });

        $now = now();
        if (! DB::table('accounts')->where('code', '603')->exists()) {
            DB::table('accounts')->insert(['code' => '603', 'name' => 'Variation des stocks', 'type' => 'expense',
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        if (! DB::table('account_mappings')->where('key', 'inventory_variation')->exists()) {
            DB::table('account_mappings')->insert(['key' => 'inventory_variation', 'account_code' => '603',
                'label' => 'Inventory variation', 'description' => 'Écarts d’inventaire (variation des stocks)',
                'created_at' => $now, 'updated_at' => $now]);
        }
        if (! DB::table('numbering_sequences')->where('key', 'inventory_count')->exists()) {
            DB::table('numbering_sequences')->insert([
                'company_id' => DB::table('companies')->orderBy('id')->value('id'),
                'key' => 'inventory_count', 'name' => 'Inventaires physiques',
                'format' => '{PREFIX}-{YYYY}-{SEQ:4}', 'prefix' => 'INVT', 'next_number' => 1,
                'reset_period' => 'yearly', 'current_period' => (string) $now->year, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('numbering_sequences')->where('key', 'inventory_count')->delete();
        DB::table('account_mappings')->where('key', 'inventory_variation')->delete();
        Schema::dropIfExists('inventory_count_lines');
        Schema::dropIfExists('inventory_counts');
    }
};
