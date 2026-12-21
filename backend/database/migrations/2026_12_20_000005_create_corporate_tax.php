<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Impôt sur les sociétés, acomptes provisionnels and TVA liquidation.
 *
 * Settings (2026, to be confirmed by the accountant): IS 20 % (LF 2025),
 * minimum d'impôt 0.2 % of local turnover TTC with a 500 TND floor, CSS 3 % of
 * the taxable result with a 400 TND minimum, acomptes 3 × 30 % of last year's IS.
 *
 * Accounts (editable): 4369 TVA à payer, 434 IS à payer, 4342 acomptes
 * provisionnels versés, 69 impôts sur les bénéfices.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        Schema::table('company_profiles', function (Blueprint $t) {
            $t->decimal('corporate_tax_rate', 5, 2)->default(20);
            $t->decimal('minimum_tax_rate', 5, 3)->default(0.2);
            $t->decimal('minimum_tax_floor', 10, 3)->default(500);
            $t->decimal('css_company_rate', 5, 2)->default(3);
            $t->decimal('css_company_minimum', 10, 3)->default(400);
            $t->decimal('provisional_installment_rate', 5, 2)->default(30);
        });

        Schema::table('tax_declarations', function (Blueprint $t) {
            $t->foreignId('liquidation_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
        });

        Schema::create('corporate_tax_returns', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('fiscal_year')->unique();
            $t->string('status', 10)->default('draft');      // draft | locked | filed | paid
            $t->json('data')->nullable();
            $t->json('adjustments')->nullable();               // {add_backs: [{label, amount}], deductions: [...]}
            $t->decimal('tax_due', 14, 3)->default(0);         // max(IS, minimum d'impôt)
            $t->decimal('css', 14, 3)->default(0);
            $t->decimal('to_pay', 14, 3)->default(0);
            $t->decimal('credit', 14, 3)->default(0);
            $t->date('due_date');
            $t->date('filed_at')->nullable();
            $t->date('paid_at')->nullable();
            $t->string('receipt_number', 40)->default('');
            $t->string('payment_method', 20)->default('');
            $t->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
            $t->foreignId('provision_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('payment_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('provisional_installments', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('fiscal_year');           // year they are paid in (and imputed on)
            $t->unsignedTinyInteger('number');                 // 1, 2, 3
            $t->unsignedSmallInteger('base_year');
            $t->decimal('base_tax', 14, 3);                    // IS of base_year
            $t->decimal('rate', 5, 2);
            $t->decimal('amount', 14, 3);                      // base × rate
            $t->decimal('withholdings_imputed', 14, 3)->default(0);
            $t->decimal('paid_amount', 14, 3)->default(0);     // cash actually paid
            $t->date('due_date');
            $t->string('status', 10)->default('pending');      // pending | paid
            $t->date('paid_at')->nullable();
            $t->string('receipt_number', 40)->default('');
            $t->string('payment_method', 20)->default('');
            $t->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
            $t->foreignId('payment_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->timestamps();
            $t->unique(['fiscal_year', 'number']);
        });

        foreach ([
            ['code' => '4369', 'name' => 'État — TVA à payer', 'type' => 'liability'],
            ['code' => '434', 'name' => 'État — impôt sur les sociétés à payer', 'type' => 'liability'],
            ['code' => '4342', 'name' => 'État — acomptes provisionnels versés', 'type' => 'asset'],
            ['code' => '69', 'name' => 'Impôts sur les bénéfices', 'type' => 'expense'],
        ] as $a) {
            if (! DB::table('accounts')->where('code', $a['code'])->exists()) {
                DB::table('accounts')->insert($a + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach ([
            ['key' => 'vat_payable', 'account_code' => '4369', 'label' => 'VAT payable', 'description' => 'TVA due après liquidation du mois'],
            ['key' => 'corporate_tax_payable', 'account_code' => '434', 'label' => 'Corporate tax payable', 'description' => 'IS et CSS dus'],
            ['key' => 'provisional_tax', 'account_code' => '4342', 'label' => 'Provisional tax paid', 'description' => 'Acomptes provisionnels versés'],
            ['key' => 'corporate_tax_expense', 'account_code' => '69', 'label' => 'Corporate tax expense', 'description' => 'IS et CSS de l’exercice'],
        ] as $m) {
            if (! DB::table('account_mappings')->where('key', $m['key'])->exists()) {
                DB::table('account_mappings')->insert($m + ['created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('account_mappings')->whereIn('key', ['vat_payable', 'corporate_tax_payable', 'provisional_tax', 'corporate_tax_expense'])->delete();
        Schema::dropIfExists('provisional_installments');
        Schema::dropIfExists('corporate_tax_returns');
        Schema::table('tax_declarations', fn (Blueprint $t) => $t->dropConstrainedForeignId('liquidation_entry_id'));
        Schema::table('company_profiles', fn (Blueprint $t) => $t->dropColumn([
            'corporate_tax_rate', 'minimum_tax_rate', 'minimum_tax_floor', 'css_company_rate', 'css_company_minimum', 'provisional_installment_rate',
        ]));
    }
};
