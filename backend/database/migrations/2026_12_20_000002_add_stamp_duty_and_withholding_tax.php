<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Timbre fiscal on invoices and retenue à la source on payments.
 *
 *  - customers / suppliers get their matricule fiscal (needed on invoices and
 *    on the certificat de retenue); suppliers a default retenue type;
 *    customers a stamp exemption flag.
 *  - sales carry the stamp applied when they are confirmed (invoiced).
 *  - company_profiles.stamp_duty_brackets: optional scale by invoice amount
 *    (Loi de finances 2026 introduced one for large stores); empty = the flat
 *    stamp_duty_amount.
 *  - withholding_rates: the retenue table, editable, seeded with the rates of
 *    the Code de l'IRPP et de l'IS as published for 2026 — to be confirmed by
 *    the company's accountant.
 *  - payments record the retenue withheld (outbound) or suffered (inbound),
 *    its own journal entry, and the certificate number.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        Schema::table('company_profiles', function (Blueprint $t) {
            $t->json('stamp_duty_brackets')->nullable();
        });

        Schema::table('customers', function (Blueprint $t) {
            $t->string('tax_id', 40)->default('');
            $t->boolean('stamp_exempt')->default(false);
        });

        Schema::table('suppliers', function (Blueprint $t) {
            $t->string('tax_id', 40)->default('');
            $t->string('withholding_code', 30)->nullable();
        });

        Schema::table('sales', function (Blueprint $t) {
            $t->decimal('stamp_duty', 14, 3)->default(0);
        });

        Schema::create('withholding_rates', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('label', 120);
            $t->decimal('rate', 5, 2);
            // Applies only when the invoice total (TTC) reaches this amount; 0 = always.
            $t->decimal('threshold', 14, 3)->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        DB::table('withholding_rates')->insert(array_map(fn ($r) => $r + [
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ], [
            ['code' => 'purchases', 'label' => 'Acquisitions de biens et services (≥ 1 000 TND TTC)', 'rate' => 1.5, 'threshold' => 1000],
            ['code' => 'fees_real', 'label' => 'Honoraires — régime réel / personnes morales', 'rate' => 3, 'threshold' => 0],
            ['code' => 'fees_flat', 'label' => 'Honoraires — régime forfaitaire, commissions', 'rate' => 10, 'threshold' => 0],
            ['code' => 'rent', 'label' => 'Loyers (immeubles, fonds de commerce)', 'rate' => 10, 'threshold' => 0],
            ['code' => 'rent_hotel', 'label' => 'Loyers des hôtels', 'rate' => 5, 'threshold' => 0],
        ]));

        Schema::table('payments', function (Blueprint $t) {
            $t->string('withholding_code', 30)->nullable();
            $t->decimal('withholding_rate', 5, 2)->default(0);
            $t->decimal('withholding_amount', 14, 3)->default(0);
            $t->foreignId('withholding_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->string('certificate_number', 40)->default('');
        });

        // Accounts (Tunisian chart; editable) and their semantic mappings.
        foreach ([
            ['code' => '4322', 'name' => 'État — retenues à la source à reverser', 'type' => 'liability'],
            ['code' => '4341', 'name' => 'État — retenues à la source subies (à imputer)', 'type' => 'asset'],
        ] as $a) {
            if (! DB::table('accounts')->where('code', $a['code'])->exists()) {
                DB::table('accounts')->insert($a + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach ([
            ['key' => 'withholding_payable', 'account_code' => '4322', 'label' => 'Withholding tax payable', 'description' => 'Retenues à la source opérées, à reverser'],
            ['key' => 'withholding_receivable', 'account_code' => '4341', 'label' => 'Withholding tax suffered', 'description' => 'Retenues à la source subies, imputables sur l’impôt'],
        ] as $m) {
            if (! DB::table('account_mappings')->where('key', $m['key'])->exists()) {
                DB::table('account_mappings')->insert($m + ['created_at' => $now, 'updated_at' => $now]);
            }
        }

        // Certificate numbering: RS-YYYY-0001, reset yearly.
        if (! DB::table('numbering_sequences')->where('key', 'withholding_certificate')->exists()) {
            DB::table('numbering_sequences')->insert([
                'company_id' => DB::table('companies')->orderBy('id')->value('id'),
                'key' => 'withholding_certificate',
                'name' => 'Certificats de retenue à la source',
                'format' => '{PREFIX}-{YYYY}-{SEQ:4}',
                'prefix' => 'RS',
                'next_number' => 1,
                'reset_period' => 'yearly',
                'current_period' => (string) $now->year,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('numbering_sequences')->where('key', 'withholding_certificate')->delete();
        DB::table('account_mappings')->whereIn('key', ['withholding_payable', 'withholding_receivable'])->delete();
        Schema::table('payments', function (Blueprint $t) {
            $t->dropConstrainedForeignId('withholding_entry_id');
            $t->dropColumn(['withholding_code', 'withholding_rate', 'withholding_amount', 'certificate_number']);
        });
        Schema::dropIfExists('withholding_rates');
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn('stamp_duty'));
        Schema::table('suppliers', fn (Blueprint $t) => $t->dropColumn(['tax_id', 'withholding_code']));
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(['tax_id', 'stamp_exempt']));
        Schema::table('company_profiles', fn (Blueprint $t) => $t->dropColumn('stamp_duty_brackets'));
    }
};
