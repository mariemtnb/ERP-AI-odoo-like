<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bank credit: loans (emprunts), leasing contracts, discounted traites.
 *
 *  - loans: one row per loan or leasing contract, with its terms.
 *  - loan_installments: the amortization schedule (opening balance,
 *    principal, interest, TVA for leasing, total), each posted when paid.
 *  - payment_instruments: escompte (bank, date, agios, net credited).
 *  - accounts (Tunisian chart, editable): 164 emprunts, 1675 dettes leasing,
 *    6511 intérêts des emprunts, 6512 agios d'escompte, 2283 matériel en
 *    leasing, 5114 effets escomptés non échus.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        Schema::create('loans', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();
            $t->string('kind', 10)->default('loan');                // loan | leasing
            $t->string('label', 150);
            $t->string('lender', 120)->default('');
            $t->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
            $t->decimal('principal', 14, 3);
            $t->decimal('annual_rate', 6, 3);                       // %
            $t->unsignedSmallInteger('periods');                    // number of instalments
            $t->string('frequency', 12)->default('monthly');        // monthly | quarterly | semiannual | annual
            $t->string('method', 20)->default('annuity');           // annuity | constant_principal
            $t->unsignedSmallInteger('deferral_periods')->default(0); // différé: interest only
            $t->date('start_date');                                 // disbursement / contract start
            $t->date('first_due_date');
            $t->decimal('residual_value', 14, 3)->default(0);       // leasing purchase option
            $t->decimal('vat_rate', 5, 2)->default(0);              // leasing rents
            $t->foreignId('fixed_asset_id')->nullable()->constrained('fixed_assets')->nullOnDelete();
            $t->string('status', 10)->default('draft');             // draft | active | closed
            $t->foreignId('start_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('loan_installments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('loan_id')->constrained('loans')->cascadeOnDelete();
            $t->unsignedSmallInteger('sequence');
            $t->date('due_date');
            $t->decimal('opening_balance', 14, 3);
            $t->decimal('principal', 14, 3);
            $t->decimal('interest', 14, 3);
            $t->decimal('vat', 14, 3)->default(0);
            $t->decimal('total', 14, 3);
            $t->decimal('closing_balance', 14, 3);
            $t->string('status', 10)->default('pending');          // pending | paid
            $t->date('paid_at')->nullable();
            $t->foreignId('payment_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->timestamps();
            $t->unique(['loan_id', 'sequence']);
        });

        Schema::table('payment_instruments', function (Blueprint $t) {
            $t->date('discounted_at')->nullable();
            $t->decimal('discount_interest', 14, 3)->default(0);
            $t->decimal('discount_commission', 14, 3)->default(0);
            $t->decimal('discount_commission_vat', 14, 3)->default(0);
        });

        foreach ([
            ['code' => '164', 'name' => 'Emprunts auprès des établissements financiers', 'type' => 'liability'],
            ['code' => '1675', 'name' => 'Dettes sur contrats de leasing', 'type' => 'liability'],
            ['code' => '6511', 'name' => 'Intérêts des emprunts et dettes', 'type' => 'expense'],
            ['code' => '6512', 'name' => "Agios d'escompte", 'type' => 'expense'],
            ['code' => '2283', 'name' => 'Matériel en leasing', 'type' => 'asset'],
            ['code' => '5114', 'name' => 'Effets escomptés non échus', 'type' => 'liability'],
        ] as $a) {
            if (! DB::table('accounts')->where('code', $a['code'])->exists()) {
                DB::table('accounts')->insert($a + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach ([
            ['key' => 'loans_payable', 'account_code' => '164', 'label' => 'Bank loans', 'description' => 'Emprunts bancaires'],
            ['key' => 'leasing_payable', 'account_code' => '1675', 'label' => 'Leasing debt', 'description' => 'Dettes leasing'],
            ['key' => 'loan_interest', 'account_code' => '6511', 'label' => 'Loan interest', 'description' => 'Intérêts des emprunts et du leasing'],
            ['key' => 'discount_charges', 'account_code' => '6512', 'label' => 'Discount charges', 'description' => "Intérêts d'escompte"],
            ['key' => 'leased_assets', 'account_code' => '2283', 'label' => 'Leased assets', 'description' => 'Biens pris en leasing'],
            ['key' => 'notes_discounted', 'account_code' => '5114', 'label' => 'Discounted notes', 'description' => 'Effets escomptés non échus'],
        ] as $m) {
            if (! DB::table('account_mappings')->where('key', $m['key'])->exists()) {
                DB::table('account_mappings')->insert($m + ['created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('account_mappings')->whereIn('key', ['loans_payable', 'leasing_payable', 'loan_interest', 'discount_charges', 'leased_assets', 'notes_discounted'])->delete();
        Schema::table('payment_instruments', fn (Blueprint $t) => $t->dropColumn(['discounted_at', 'discount_interest', 'discount_commission', 'discount_commission_vat']));
        Schema::dropIfExists('loan_installments');
        Schema::dropIfExists('loans');
    }
};
