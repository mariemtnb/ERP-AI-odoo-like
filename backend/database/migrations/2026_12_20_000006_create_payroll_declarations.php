<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll declarations.
 *
 *  - employees: CIN, CNSS number (matricule + clé, 10 digits), family status
 *    and address — required by the CNSS file and the déclaration d'employeur.
 *  - company_profiles: CNSS employer number (6 + 2-digit key) and the CNSS
 *    "code d'exploitation" (00 = full rate).
 *  - payroll_runs: employer charges booked at approval (CNSS employer share,
 *    TFP, FOPROLOS) — previously computed but never posted.
 *  - cnss_declarations: one per quarter, with payment.
 *  - accounts 647 (charges sociales légales) and 4325 (État — TFP et FOPROLOS
 *    à payer).
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        Schema::table('employees', function (Blueprint $t) {
            $t->string('cin', 13)->default('');
            $t->string('id_type', 1)->default('2');        // 2 CIN, 3 carte de séjour
            $t->string('cnss_number', 12)->default('');
            $t->unsignedTinyInteger('marital_status')->default(1);   // 1 célibataire, 2 marié, 3 divorcé, 4 veuf
            $t->string('address', 120)->default('');
        });

        Schema::table('company_profiles', function (Blueprint $t) {
            $t->string('cnss_employer_number', 10)->default('');
            $t->string('cnss_operating_code', 2)->default('00');
        });

        Schema::table('payroll_runs', function (Blueprint $t) {
            $t->decimal('cnss_employer_total', 14, 3)->default(0);
            $t->decimal('tfp_total', 14, 3)->default(0);
            $t->decimal('foprolos_total', 14, 3)->default(0);
        });

        Schema::create('cnss_declarations', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('year');
            $t->unsignedTinyInteger('quarter');
            $t->string('status', 10)->default('draft');    // draft | filed | paid
            $t->json('data')->nullable();
            $t->decimal('total_salaries', 14, 3)->default(0);
            $t->decimal('total_due', 14, 3)->default(0);
            $t->date('due_date');
            $t->date('filed_at')->nullable();
            $t->date('paid_at')->nullable();
            $t->string('receipt_number', 40)->default('');
            $t->string('payment_method', 20)->default('');
            $t->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
            $t->foreignId('payment_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['year', 'quarter']);
        });

        foreach ([
            ['code' => '647', 'name' => 'Charges sociales légales', 'type' => 'expense'],
            ['code' => '4325', 'name' => 'État — TFP et FOPROLOS à payer', 'type' => 'liability'],
        ] as $a) {
            if (! DB::table('accounts')->where('code', $a['code'])->exists()) {
                DB::table('accounts')->insert($a + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach ([
            ['key' => 'social_charges_expense', 'account_code' => '647', 'label' => 'Employer social charges', 'description' => 'Cotisations patronales CNSS'],
            ['key' => 'payroll_taxes_payable', 'account_code' => '4325', 'label' => 'Payroll taxes payable', 'description' => 'TFP et FOPROLOS dus'],
        ] as $m) {
            if (! DB::table('account_mappings')->where('key', $m['key'])->exists()) {
                DB::table('account_mappings')->insert($m + ['created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('account_mappings')->whereIn('key', ['social_charges_expense', 'payroll_taxes_payable'])->delete();
        Schema::dropIfExists('cnss_declarations');
        Schema::table('payroll_runs', fn (Blueprint $t) => $t->dropColumn(['cnss_employer_total', 'tfp_total', 'foprolos_total']));
        Schema::table('company_profiles', fn (Blueprint $t) => $t->dropColumn(['cnss_employer_number', 'cnss_operating_code']));
        Schema::table('employees', fn (Blueprint $t) => $t->dropColumn(['cin', 'id_type', 'cnss_number', 'marital_status', 'address']));
    }
};
