<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Imports and customs.
 *
 *  - import_files: the customs declaration of a received purchase order (number,
 *    date, exchange rate, customs value, duties, TVA and income-tax advance
 *    paid at customs). Every amount is typed from the declaration itself.
 *  - import_file_lines: foreign price and weight of each received product
 *  - import_file_charges: transport, transit, insurance… (frais d'approche)
 *  - vendor bills: foreign currency and rate; a line may be a service (no product)
 *  - payments: foreign amount, rate of the day and exchange difference
 */
return new class extends Migration
{
    private const ACCOUNTS = [
        ['code' => '4373', 'name' => 'État — droits et taxes de douane à payer', 'type' => 'liability'],
        ['code' => '655', 'name' => 'Pertes de change', 'type' => 'expense'],
        ['code' => '756', 'name' => 'Gains de change', 'type' => 'revenue'],
    ];

    private const MAPPINGS = [
        ['key' => 'customs_payable', 'account_code' => '4373', 'label' => 'Customs duties payable', 'description' => 'Droits, TVA et avance liquidés par la douane, à payer'],
        ['key' => 'exchange_loss', 'account_code' => '655', 'label' => 'Exchange losses', 'description' => 'Pertes de change au règlement'],
        ['key' => 'exchange_gain', 'account_code' => '756', 'label' => 'Exchange gains', 'description' => 'Gains de change au règlement'],
    ];

    public function up(): void
    {
        Schema::create('import_files', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->unique();
            $t->foreignId('purchase_order_id')->unique()->constrained('purchase_orders')->restrictOnDelete();
            $t->string('status', 12)->default('draft');           // draft | validated
            $t->string('invoice_ref', 120)->default('');          // the foreign supplier's invoice
            $t->date('invoice_date')->nullable();
            $t->string('currency_code', 3);
            $t->decimal('exchange_rate', 14, 6);                  // rate printed on the declaration
            $t->string('declaration_number', 40)->default('');
            $t->date('declaration_date')->nullable();
            $t->string('customs_office', 120)->default('');
            $t->decimal('customs_value', 14, 3)->default(0);      // valeur en douane
            $t->decimal('customs_duties', 14, 3)->default(0);
            $t->decimal('other_taxes', 14, 3)->default(0);        // not recoverable: part of the cost
            $t->decimal('vat_base', 14, 3)->default(0);
            $t->decimal('vat_amount', 14, 3)->default(0);         // recoverable
            $t->decimal('income_tax_advance', 14, 3)->default(0); // imputed on the IS
            $t->text('notes')->nullable();
            $t->timestamp('validated_at')->nullable();
            $t->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->date('customs_paid_at')->nullable();
            $t->string('customs_receipt', 60)->default('');
            $t->foreignId('customs_payment_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('import_file_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('import_file_id')->constrained()->cascadeOnDelete();
            $t->foreignId('purchase_order_line_id')->constrained('purchase_order_lines')->restrictOnDelete();
            $t->decimal('foreign_unit_price', 14, 4);
            $t->decimal('weight', 14, 3)->default(0);             // total weight of the line, kg
            $t->decimal('landed_unit_cost', 14, 4)->nullable();   // frozen at validation
        });
        Schema::create('import_file_charges', function (Blueprint $t) {
            $t->id();
            $t->foreignId('import_file_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 12);                               // transport | transit | insurance | other
            $t->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $t->string('invoice_ref', 120)->default('');
            $t->date('invoice_date');
            $t->decimal('amount_ht', 14, 3);
            $t->decimal('tax_rate', 6, 3)->default(0);
            $t->string('basis', 10)->default('value');            // value | weight | quantity
        });

        Schema::table('vendor_bills', function (Blueprint $t) {
            $t->foreignId('import_file_id')->nullable()->constrained()->nullOnDelete();
            $t->string('currency_code', 3)->default('');          // empty = dinars
            $t->decimal('exchange_rate', 14, 6)->default(0);
            $t->decimal('foreign_total', 14, 3)->default(0);
        });
        Schema::table('vendor_bill_lines', function (Blueprint $t) {
            $t->unsignedBigInteger('product_id')->nullable()->change();
            $t->string('description', 160)->default('');
        });
        Schema::table('payments', function (Blueprint $t) {
            $t->decimal('foreign_amount', 14, 3)->default(0);
            $t->decimal('exchange_rate', 14, 6)->default(0);
            $t->decimal('exchange_difference', 14, 3)->default(0); // > 0 loss, < 0 gain
            $t->foreignId('exchange_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
        });

        $now = now();
        foreach (self::ACCOUNTS as $a) {
            if (! DB::table('accounts')->where('code', $a['code'])->exists()) {
                DB::table('accounts')->insert($a + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach (self::MAPPINGS as $m) {
            if (! DB::table('account_mappings')->where('key', $m['key'])->exists()) {
                DB::table('account_mappings')->insert($m + ['created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('account_mappings')->whereIn('key', array_column(self::MAPPINGS, 'key'))->delete();
        Schema::table('payments', function (Blueprint $t) {
            $t->dropConstrainedForeignId('exchange_entry_id');
            $t->dropColumn(['foreign_amount', 'exchange_rate', 'exchange_difference']);
        });
        Schema::table('vendor_bill_lines', fn (Blueprint $t) => $t->dropColumn('description'));
        Schema::table('vendor_bills', function (Blueprint $t) {
            $t->dropConstrainedForeignId('import_file_id');
            $t->dropColumn(['currency_code', 'exchange_rate', 'foreign_total']);
        });
        Schema::dropIfExists('import_file_charges');
        Schema::dropIfExists('import_file_lines');
        Schema::dropIfExists('import_files');
    }
};
