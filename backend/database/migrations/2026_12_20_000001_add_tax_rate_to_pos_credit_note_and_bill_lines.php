<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Line-level VAT on POS tickets, credit notes and vendor bills.
 *
 * Sale and purchase-order lines already carry their own rate. Without one here
 * the VAT return could not include POS sales, subtract credit notes, or deduct
 * input VAT from vendor bills. Existing rows are backfilled:
 *   - credit note lines take the rate of the original sale line (same product);
 *   - vendor bill lines take the rate of the matching purchase-order line;
 *   - anything left (POS lines, unmatched lines) takes the company default.
 * Prices stay VAT-inclusive, as everywhere else.
 */
return new class extends Migration
{
    public function up(): void
    {
        $default = (float) (DB::table('company_profiles')->value('default_vat_rate') ?? 19);

        foreach (['pos_order_lines', 'credit_note_lines', 'vendor_bill_lines'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->decimal('tax_rate', 5, 2)->default(0)->after('unit_price');
            });
        }

        DB::statement('UPDATE credit_note_lines SET tax_rate = COALESCE((
            SELECT sl.tax_rate FROM sale_lines sl
            JOIN credit_notes cn ON cn.sale_id = sl.sale_id
            WHERE cn.id = credit_note_lines.credit_note_id AND sl.product_id = credit_note_lines.product_id
            ORDER BY sl.id LIMIT 1), ?)', [$default]);

        DB::statement('UPDATE vendor_bill_lines SET tax_rate = COALESCE((
            SELECT pl.tax_rate FROM purchase_order_lines pl
            JOIN vendor_bills vb ON vb.purchase_order_id = pl.purchase_order_id
            WHERE vb.id = vendor_bill_lines.vendor_bill_id AND pl.product_id = vendor_bill_lines.product_id
            ORDER BY pl.id LIMIT 1), ?)', [$default]);

        DB::table('pos_order_lines')->update(['tax_rate' => $default]);
    }

    public function down(): void
    {
        foreach (['pos_order_lines', 'credit_note_lines', 'vendor_bill_lines'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('tax_rate'));
        }
    }
};
