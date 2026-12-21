<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fiscal calendar, late penalties and attestations.
 *
 *  - fiscal_obligations: the recurring deadlines (editable). Seeded with the
 *    usual dates for a company in 2026 — to be confirmed by the accountant:
 *    monthly declaration (day from the company profile), acomptes
 *    provisionnels 28/06, 28/09, 28/12, CNSS quarterly declaration 15 days
 *    after each quarter, annual IS return 25/03, déclaration de l'employeur
 *    28/02. A date falling on a weekend moves to the next Monday.
 *  - fiscal_obligation_filings: an obligation marked done for one due month.
 *  - company_profiles: late penalty rates (art. 81 CDPF as applied in 2026:
 *    1.25 % per month or fraction, + 3 % once the delay passes 60 days,
 *    capped at the tax itself).
 *  - fiscal_certificates: attestation de situation fiscale (and others) with
 *    their expiry date, to be alerted before they lapse.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        Schema::table('company_profiles', function (Blueprint $t) {
            $t->decimal('late_penalty_monthly_rate', 5, 2)->default(1.25);
            $t->decimal('late_penalty_fixed_rate', 5, 2)->default(3);
            $t->unsignedSmallInteger('late_penalty_fixed_after_days')->default(60);
        });

        Schema::create('fiscal_obligations', function (Blueprint $t) {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('label', 150);
            $t->json('months');                          // due months (1–12); all 12 for monthly
            $t->unsignedTinyInteger('day')->nullable();  // null = the company's declaration due day
            $t->unsignedSmallInteger('alert_days')->default(7);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        DB::table('fiscal_obligations')->insert(array_map(fn ($o) => $o + [
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ], [
            ['code' => 'monthly_declaration', 'label' => 'Déclaration mensuelle des impôts', 'months' => json_encode(range(1, 12)), 'day' => null, 'alert_days' => 7],
            ['code' => 'provisional_installment', 'label' => 'Acompte provisionnel (IS)', 'months' => json_encode([6, 9, 12]), 'day' => 28, 'alert_days' => 10],
            ['code' => 'cnss_quarterly', 'label' => 'Déclaration et paiement CNSS du trimestre', 'months' => json_encode([1, 4, 7, 10]), 'day' => 15, 'alert_days' => 7],
            ['code' => 'annual_corporate_tax', 'label' => "Déclaration annuelle de l'IS", 'months' => json_encode([3]), 'day' => 25, 'alert_days' => 20],
            ['code' => 'employer_declaration', 'label' => "Déclaration de l'employeur", 'months' => json_encode([2]), 'day' => 28, 'alert_days' => 15],
        ]));

        Schema::create('fiscal_obligation_filings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('fiscal_obligation_id')->constrained()->cascadeOnDelete();
            $t->string('due_month', 7);                  // YYYY-MM of the deadline
            $t->date('done_at');
            $t->decimal('amount', 14, 3)->default(0);
            $t->decimal('penalties', 14, 3)->default(0);
            $t->string('reference', 60)->default('');    // quittance / receipt
            $t->string('notes', 255)->default('');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['fiscal_obligation_id', 'due_month']);
        });

        Schema::create('fiscal_certificates', function (Blueprint $t) {
            $t->id();
            $t->string('type', 30);                      // tax_clearance | cnss_clearance | other
            $t->string('label', 120)->default('');
            $t->string('number', 60)->default('');
            $t->date('issued_at');
            $t->date('expires_at');
            $t->unsignedSmallInteger('alert_days')->default(15);
            $t->string('file_path', 255)->default('');
            $t->string('notes', 255)->default('');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_certificates');
        Schema::dropIfExists('fiscal_obligation_filings');
        Schema::dropIfExists('fiscal_obligations');
        Schema::table('company_profiles', fn (Blueprint $t) => $t->dropColumn([
            'late_penalty_monthly_rate', 'late_penalty_fixed_rate', 'late_penalty_fixed_after_days',
        ]));
    }
};
