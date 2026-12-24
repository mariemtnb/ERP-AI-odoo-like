<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Special TVA cases.
 *
 *  - customers: TVA regime (normal / suspension / exempt) with the visa or
 *    attestation number, date and validity; public bodies, which withhold
 *    25 % of the TVA on what they pay
 *  - sales: the regime applied (frozen at confirmation), its document and
 *    the TVA left uncharged; sale lines keep the rate that was suspended
 *  - products: subject to FODEC; droit de consommation rate. Sale, POS and
 *    credit-note lines snapshot both rates
 *  - payments: TVA withheld by a public customer
 *  - vat_adjustments: TVA recovered on a debt written off (régularisation)
 *  - company: rate and threshold of the TVA retenue; accounts 4371 FODEC
 *    and 4372 droit de consommation collected
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            $t->string('vat_regime', 12)->default('normal');         // normal | suspension | exempt
            $t->string('vat_document_number', 60)->default('');
            $t->date('vat_document_date')->nullable();
            $t->date('vat_document_valid_until')->nullable();
            $t->boolean('is_public_body')->default(false);
        });
        Schema::table('sales', function (Blueprint $t) {
            $t->string('vat_regime', 12)->default('normal');
            $t->string('vat_document_number', 60)->default('');
            $t->decimal('suspended_vat', 14, 3)->default(0);
        });
        Schema::table('sale_lines', function (Blueprint $t) {
            $t->decimal('suspended_rate', 5, 2)->default(0);
        });
        foreach (['sale_lines', 'pos_order_lines', 'credit_note_lines'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->decimal('fodec_rate', 5, 2)->default(0);
                $t->decimal('duty_rate', 5, 2)->default(0);
            });
        }
        Schema::table('products', function (Blueprint $t) {
            $t->boolean('fodec')->default(false);
            $t->decimal('consumption_duty_rate', 5, 2)->default(0);
        });
        Schema::table('payments', function (Blueprint $t) {
            $t->decimal('vat_withholding_amount', 14, 3)->default(0);
            $t->foreignId('vat_withholding_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
        });
        Schema::table('company_profiles', function (Blueprint $t) {
            $t->decimal('vat_withholding_rate', 5, 2)->default(25);
            $t->decimal('vat_withholding_threshold', 14, 3)->default(1000);
        });
        Schema::create('vat_adjustments', function (Blueprint $t) {
            $t->id();
            $t->date('adjustment_date');
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $t->string('reason', 20)->default('bad_debt');
            $t->string('justification', 255);                        // judgment, PV de carence…
            $t->decimal('base_ttc', 14, 3)->default(0);
            $t->decimal('vat_amount', 14, 3)->default(0);
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        $now = now();
        foreach ([
            ['code' => '4371', 'name' => 'État — FODEC collecté à payer', 'type' => 'liability'],
            ['code' => '4372', 'name' => 'État — droit de consommation à payer', 'type' => 'liability'],
        ] as $a) {
            if (! DB::table('accounts')->where('code', $a['code'])->exists()) {
                DB::table('accounts')->insert($a + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach ([
            ['key' => 'fodec_payable', 'account_code' => '4371', 'label' => 'FODEC payable', 'description' => 'FODEC facturé, à reverser'],
            ['key' => 'consumption_duty_payable', 'account_code' => '4372', 'label' => 'Consumption duty payable', 'description' => 'Droit de consommation facturé, à reverser'],
        ] as $m) {
            if (! DB::table('account_mappings')->where('key', $m['key'])->exists()) {
                DB::table('account_mappings')->insert($m + ['created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('account_mappings')->whereIn('key', ['fodec_payable', 'consumption_duty_payable'])->delete();
        Schema::dropIfExists('vat_adjustments');
        Schema::table('company_profiles', fn (Blueprint $t) => $t->dropColumn(['vat_withholding_rate', 'vat_withholding_threshold']));
        Schema::table('payments', function (Blueprint $t) {
            $t->dropConstrainedForeignId('vat_withholding_entry_id');
            $t->dropColumn('vat_withholding_amount');
        });
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['fodec', 'consumption_duty_rate']));
        foreach (['sale_lines', 'pos_order_lines', 'credit_note_lines'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['fodec_rate', 'duty_rate']));
        }
        Schema::table('sale_lines', fn (Blueprint $t) => $t->dropColumn('suspended_rate'));
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn(['vat_regime', 'vat_document_number', 'suspended_vat']));
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(['vat_regime', 'vat_document_number', 'vat_document_date', 'vat_document_valid_until', 'is_public_body']));
    }
};
