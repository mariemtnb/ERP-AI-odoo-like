<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Déclaration mensuelle des impôts (imprimé DGI 2023).
 *
 *  - tax_declarations: one per month (plus rectificatives), with its computed
 *    figures frozen as JSON once locked, and its filing / payment record
 *    (recette des finances, receipt number, scan).
 *  - company_profiles: the rates the form needs that the law ties to the
 *    company (TFP 1 % industry / 2 % others, FOPROLOS 1 %, TCL 0.2 %, FODEC
 *    1 % for industrial products), the filing deadline (28th for companies)
 *    and the recette des finances the company files at.
 *  - withholding_rates.declaration_line: the line of the form each retenue
 *    type is reported on.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        Schema::table('company_profiles', function (Blueprint $t) {
            $t->string('activity', 150)->default('');
            $t->decimal('tfp_rate', 5, 2)->default(2);
            $t->decimal('foprolos_rate', 5, 2)->default(1);
            $t->decimal('tcl_rate', 6, 3)->default(0.2);
            $t->decimal('fodec_rate', 5, 2)->default(0);
            $t->unsignedTinyInteger('declaration_due_day')->default(28);
            $t->string('recette_name', 120)->default('');
            $t->string('recette_code', 10)->default('');
        });

        Schema::table('withholding_rates', function (Blueprint $t) {
            $t->string('declaration_line', 10)->default('');
        });
        foreach (['rent' => '4', 'fees_flat' => '5', 'fees_real' => '6', 'rent_hotel' => '8', 'purchases' => '17'] as $code => $line) {
            DB::table('withholding_rates')->where('code', $code)->update(['declaration_line' => $line]);
        }
        // The form (line 17) ties the purchases rate to the PAYER's own tax regime.
        DB::table('withholding_rates')->where('code', 'purchases')->update([
            'label' => 'Acquisitions ≥ 1 000 TND TTC (1,5 % ; 1 % si IS à 15 % ; 0,5 % si IS à 10 %)',
        ]);

        Schema::create('tax_declarations', function (Blueprint $t) {
            $t->id();
            $t->string('period', 7);                    // YYYY-MM
            $t->string('kind', 1)->default('0');        // 0 spontanée, 2 rectificative (codes of the form)
            $t->string('status', 10)->default('draft'); // draft | locked | filed | paid
            $t->json('data')->nullable();               // every computed line, frozen when locked
            $t->json('adjustments')->nullable();        // manual amounts (droit de consommation, pénalités…)
            $t->decimal('total_due', 14, 3)->default(0);
            $t->decimal('vat_credit_out', 14, 3)->default(0);
            $t->date('due_date');
            $t->timestamp('locked_at')->nullable();
            $t->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $t->date('filed_at')->nullable();
            $t->string('filing_reference', 60)->default('');
            $t->date('paid_at')->nullable();
            $t->decimal('paid_amount', 14, 3)->default(0);
            $t->string('receipt_number', 40)->default('');
            $t->string('recette_name', 120)->default('');
            $t->string('recette_code', 10)->default('');
            $t->string('payment_method', 20)->default('');
            $t->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
            $t->foreignId('payment_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->string('receipt_path', 255)->default('');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['period', 'status']);
        });

        foreach ([
            ['code' => '66', 'name' => 'Impôts, taxes et versements assimilés', 'type' => 'expense'],
            ['code' => '6711', 'name' => 'Pénalités fiscales', 'type' => 'expense'],
        ] as $a) {
            if (! DB::table('accounts')->where('code', $a['code'])->exists()) {
                DB::table('accounts')->insert($a + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach ([
            ['key' => 'taxes_expense', 'account_code' => '66', 'label' => 'Taxes expense', 'description' => 'TFP, FOPROLOS, TCL, FODEC, droit de consommation'],
            ['key' => 'tax_penalties', 'account_code' => '6711', 'label' => 'Tax penalties', 'description' => 'Pénalités de retard'],
        ] as $m) {
            if (! DB::table('account_mappings')->where('key', $m['key'])->exists()) {
                DB::table('account_mappings')->insert($m + ['created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('account_mappings')->whereIn('key', ['taxes_expense', 'tax_penalties'])->delete();
        Schema::dropIfExists('tax_declarations');
        Schema::table('withholding_rates', fn (Blueprint $t) => $t->dropColumn('declaration_line'));
        Schema::table('company_profiles', fn (Blueprint $t) => $t->dropColumn([
            'activity', 'tfp_rate', 'foprolos_rate', 'tcl_rate', 'fodec_rate', 'declaration_due_day', 'recette_name', 'recette_code',
        ]));
    }
};
