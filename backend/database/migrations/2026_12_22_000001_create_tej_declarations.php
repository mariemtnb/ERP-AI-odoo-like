<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * TEJ (tej.finances.gov.tn): retenue certificates must be issued on the DGI
 * platform since 1 January 2026. We build the monthly XML file in the DGI
 * format (TEJDeclarationRS_v1.0.xsd) and track what was filed.
 *
 *  - withholding_rates.tej_operation_code: the DGI operation code (RS1_…, RS7_…)
 *  - suppliers: how TEJ identifies the beneficiary (matricule fiscal, CIN +
 *    birth date, passport / carte de séjour + country, other identifier) and
 *    residence; an optional operation code overriding the rate's (purchases
 *    from companies taxed at 15 % / 10 % use RS7_000002 / RS7_000003)
 *  - tej_declarations: one file per month and act (0 initial, 1 rectificative)
 *  - payments: the declaration that last carried the certificate and the
 *    number TEJ gave it
 *  - fiscal_obligations: the TEJ deadline (end of the month after payment)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withholding_rates', function (Blueprint $t) {
            $t->string('tej_operation_code', 20)->nullable();
        });
        foreach ([
            'purchases' => 'RS7_000001',
            'fees_real' => 'RS2_000002',
            'fees_flat' => 'RS2_000001',
            'rent' => 'RS1_000002',
            'rent_hotel' => 'RS1_000001',
        ] as $code => $tej) {
            DB::table('withholding_rates')->where('code', $code)->update(['tej_operation_code' => $tej]);
        }

        Schema::table('suppliers', function (Blueprint $t) {
            $t->string('tej_id_type', 12)->default('mf');      // mf | cin | passport | residence | other
            $t->string('tej_id_number', 40)->default('');
            $t->date('birth_date')->nullable();
            $t->string('country', 2)->default('TN');
            $t->boolean('is_resident')->default(true);
            $t->string('activity', 120)->default('');
            $t->string('tej_operation_code', 20)->nullable();
        });

        Schema::create('tej_declarations', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('year');
            $t->unsignedTinyInteger('month');
            $t->unsignedTinyInteger('act')->default(0);         // 0 initial, 1 rectificative
            $t->string('status', 12)->default('draft');        // draft | filed
            $t->string('filename', 60);
            $t->longText('xml');
            $t->unsignedInteger('added_count')->default(0);
            $t->unsignedInteger('modified_count')->default(0);
            $t->unsignedInteger('cancelled_count')->default(0);
            $t->decimal('total_withholding', 14, 3)->default(0);
            $t->date('filed_at')->nullable();
            $t->string('filed_reference', 80)->default('');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('filed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['year', 'month']);
        });

        Schema::table('payments', function (Blueprint $t) {
            $t->foreignId('tej_declaration_id')->nullable()->constrained('tej_declarations')->nullOnDelete();
            $t->string('tej_number', 60)->default('');
            $t->boolean('tej_cancelled')->default(false);
        });

        $now = now();
        DB::table('fiscal_obligations')->insert([
            'code' => 'tej_certificates', 'label' => 'Certificats de retenue sur TEJ',
            'months' => json_encode(range(1, 12)), 'day' => 31, 'alert_days' => 7,
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('fiscal_obligations')->where('code', 'tej_certificates')->delete();
        Schema::table('payments', function (Blueprint $t) {
            $t->dropConstrainedForeignId('tej_declaration_id');
            $t->dropColumn(['tej_number', 'tej_cancelled']);
        });
        Schema::dropIfExists('tej_declarations');
        Schema::table('suppliers', function (Blueprint $t) {
            $t->dropColumn(['tej_id_type', 'tej_id_number', 'birth_date', 'country', 'is_resident', 'activity', 'tej_operation_code']);
        });
        Schema::table('withholding_rates', function (Blueprint $t) {
            $t->dropColumn('tej_operation_code');
        });
    }
};
