<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer credit control.
 *
 *  - customers: credit limit, manual hold, own payment terms, doubtful status
 *    (with the amounts moved to 416, provisioned and written off).
 *  - sales: who overrode a credit block, and why.
 *  - installments: late interest — the date interest was last charged up to,
 *    and a flag on the installment that bills it.
 *  - late_interest_charges: each interest note (note de débit).
 *  - customer_reminders: relances, by level, with the channels used.
 *  - payment_instruments: bounced cheque follow-up (Loi 2024-41: 7 working
 *    days' notice before the bank's certificat de non-paiement, up to 9 months
 *    to regularise after a complaint) — deadlines are settings.
 *  - company_profiles: late interest rate (0 = off), relance thresholds, SMS
 *    gateway, cheque deadlines.
 *  - accounts: 7631 intérêts de retard, 491 provision clients, 6817 dotations,
 *    7817 reprises (654 pertes sur créances already exists).
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        Schema::table('customers', function (Blueprint $t) {
            $t->decimal('credit_limit', 14, 3)->nullable();
            $t->boolean('credit_hold')->default(false);
            $t->unsignedSmallInteger('payment_terms_days')->nullable();
            $t->boolean('is_doubtful')->default(false);
            $t->date('doubtful_at')->nullable();
            $t->decimal('doubtful_amount', 14, 3)->default(0);
            $t->decimal('provision_amount', 14, 3)->default(0);
            $t->decimal('written_off_amount', 14, 3)->default(0);
        });

        Schema::table('sales', function (Blueprint $t) {
            $t->foreignId('credit_override_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('credit_override_reason', 255)->default('');
        });

        Schema::table('installments', function (Blueprint $t) {
            $t->date('interest_charged_until')->nullable();
            $t->boolean('is_interest')->default(false);
        });

        Schema::create('late_interest_charges', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();
            $t->foreignId('plan_id')->constrained('installment_plans')->cascadeOnDelete();
            $t->foreignId('installment_id')->nullable()->constrained('installments')->nullOnDelete();
            $t->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $t->decimal('amount', 14, 3);
            $t->decimal('rate', 5, 2);
            $t->json('details');
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('customer_reminders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $t->unsignedTinyInteger('level');
            $t->decimal('amount_overdue', 14, 3);
            $t->unsignedSmallInteger('oldest_days');
            $t->json('items');
            $t->json('channels')->nullable();   // {email: ts, sms: ts, letter: ts}
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['customer_id', 'level']);
        });

        Schema::table('payment_instruments', function (Blueprint $t) {
            $t->string('followup_status', 20)->default('');   // notice | cnp | complaint | regularised | written_off
            $t->date('cnp_expected_at')->nullable();
            $t->date('cnp_received_at')->nullable();
            $t->date('complaint_filed_at')->nullable();
            $t->date('regularisation_deadline')->nullable();
            $t->text('followup_notes')->nullable();
        });

        Schema::table('company_profiles', function (Blueprint $t) {
            $t->decimal('late_interest_rate', 5, 2)->default(0);          // % per year, 0 = off
            $t->json('dunning_days')->nullable();                          // days overdue for levels 1, 2, 3
            $t->unsignedSmallInteger('dunning_repeat_days')->default(15);
            $t->string('sms_gateway_url', 255)->default('');               // e.g. https://…?to={to}&text={message}
            $t->unsignedTinyInteger('cheque_cnp_working_days')->default(7);
            $t->unsignedTinyInteger('cheque_regularisation_months')->default(9);
        });
        DB::table('company_profiles')->update(['dunning_days' => json_encode([7, 30, 60])]);

        foreach ([
            ['code' => '7631', 'name' => 'Intérêts de retard facturés', 'type' => 'income'],
            ['code' => '491', 'name' => 'Provisions pour dépréciation des comptes clients', 'type' => 'asset'],
            ['code' => '6817', 'name' => 'Dotations aux provisions pour dépréciation des créances', 'type' => 'expense'],
            ['code' => '7817', 'name' => 'Reprises sur provisions pour dépréciation des créances', 'type' => 'income'],
        ] as $a) {
            if (! DB::table('accounts')->where('code', $a['code'])->exists()) {
                DB::table('accounts')->insert($a + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach ([
            ['key' => 'late_interest_income', 'account_code' => '7631', 'label' => 'Late interest income', 'description' => 'Intérêts de retard facturés aux clients'],
            ['key' => 'provision_doubtful', 'account_code' => '491', 'label' => 'Doubtful debt provision', 'description' => 'Provision pour dépréciation des clients'],
            ['key' => 'provision_expense', 'account_code' => '6817', 'label' => 'Provision expense', 'description' => 'Dotations aux provisions'],
            ['key' => 'provision_reversal', 'account_code' => '7817', 'label' => 'Provision reversal', 'description' => 'Reprises sur provisions'],
            ['key' => 'bad_debt_expense', 'account_code' => '654', 'label' => 'Bad debts', 'description' => 'Pertes sur créances irrécouvrables'],
        ] as $m) {
            if (! DB::table('account_mappings')->where('key', $m['key'])->exists()) {
                DB::table('account_mappings')->insert($m + ['created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('account_mappings')->whereIn('key', ['late_interest_income', 'provision_doubtful', 'provision_expense', 'provision_reversal', 'bad_debt_expense'])->delete();
        Schema::table('company_profiles', fn (Blueprint $t) => $t->dropColumn([
            'late_interest_rate', 'dunning_days', 'dunning_repeat_days', 'sms_gateway_url', 'cheque_cnp_working_days', 'cheque_regularisation_months',
        ]));
        Schema::table('payment_instruments', fn (Blueprint $t) => $t->dropColumn([
            'followup_status', 'cnp_expected_at', 'cnp_received_at', 'complaint_filed_at', 'regularisation_deadline', 'followup_notes',
        ]));
        Schema::dropIfExists('customer_reminders');
        Schema::dropIfExists('late_interest_charges');
        Schema::table('installments', fn (Blueprint $t) => $t->dropColumn(['interest_charged_until', 'is_interest']));
        Schema::table('sales', function (Blueprint $t) {
            $t->dropConstrainedForeignId('credit_override_by');
            $t->dropColumn('credit_override_reason');
        });
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn([
            'credit_limit', 'credit_hold', 'payment_terms_days', 'is_doubtful', 'doubtful_at', 'doubtful_amount', 'provision_amount', 'written_off_amount',
        ]));
    }
};
