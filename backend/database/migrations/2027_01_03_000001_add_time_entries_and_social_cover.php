<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Overtime, lateness and absences feeding the payslip, the social cover of each
 * employee (CNSS, CNRPS or none) and the catalogue of pay items (rubriques).
 *
 * Every rate is data, editable in Labour law → Social cover. Sources are kept
 * on each scheme; `to_confirm` marks the ones an accountant must check.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        Schema::create('social_schemes', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('fund', 10);                       // cnss | cnrps
            $t->string('name', 150);
            $t->string('category', 60)->default('');      // 1, 2… as printed by the fund
            $t->string('base_mode', 10)->default('salary'); // salary | fixed
            $t->decimal('fixed_base', 12, 3)->nullable(); // monthly, when fixed
            // [{label, employee_rate, employer_rate, base: gross|permanent}], rates in %.
            // Null: the general CNSS rates of the payroll settings.
            $t->json('components')->nullable();
            $t->boolean('is_default')->default(false);
            $t->boolean('to_confirm')->default(false);
            $t->string('source', 255)->default('');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        $row = fn (array $s) => $s + [
            'category' => '', 'base_mode' => 'salary', 'fixed_base' => null, 'components' => null,
            'is_default' => false, 'to_confirm' => false, 'source' => '', 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ];
        $c = fn (string $label, float $employee, float $employer, string $base = 'gross') => [
            'label' => $label, 'employee_rate' => $employee, 'employer_rate' => $employer, 'base' => $base,
        ];
        $rows = [
            $row(['code' => 'cnss_rsna', 'fund' => 'cnss', 'name' => 'Régime général non agricole (RSNA)', 'category' => '1', 'is_default' => true,
                'source' => 'CLEISS, cotisations au 01/01/2025 ; loi de finances 2025, art. 17']),
            $row(['code' => 'cnss_rsaa', 'fund' => 'cnss', 'name' => 'Régime agricole amélioré (RSAA)', 'category' => '2', 'to_confirm' => true,
                'components' => json_encode([$c('CNSS RSAA', 6.99, 12.48)]), 'source' => 'CNSS, taux au 01/07/2010']),
            $row(['code' => 'cnss_rsa', 'fund' => 'cnss', 'name' => 'Régime agricole (RSA) — base SMAG × 15 jours par mois', 'category' => '3', 'to_confirm' => true,
                'base_mode' => 'fixed', 'fixed_base' => 283.560,
                'components' => json_encode([$c('CNSS RSA', 4.57, 7.72)]), 'source' => 'CNSS, secteur agricole : ouvrier ordinaire, 850,680 DT par trimestre']),
            $row(['code' => 'cnss_domestic', 'fund' => 'cnss', 'name' => 'Employés de maison — base 2/3 du SMIG', 'category' => '4', 'to_confirm' => true,
                'base_mode' => 'fixed', 'fixed_base' => 338.667,
                'components' => json_encode([$c('CNSS gens de maison', 2.5, 5.0)]), 'source' => 'CNSS, gens de maison, montants de janvier 2026']),
            $row(['code' => 'cnrps_general', 'fund' => 'cnrps', 'name' => 'CNRPS — régime général', 'category' => '1', 'is_default' => true,
                'components' => json_encode([$c('Retraite', 9.2, 14.5, 'permanent'), $c('Assurance maladie (CNAM)', 2.75, 4.0, 'permanent'), $c('Capital décès', 1.0, 0.0)]),
                'source' => 'CNRPS, tableau d’évolution des cotisations (loi 2019-37)']),
            $row(['code' => 'cnrps_special', 'fund' => 'cnrps', 'name' => 'CNRPS — régime spécial', 'category' => '2', 'to_confirm' => true,
                'components' => json_encode([$c('Retraite', 13.2, 20.5, 'permanent'), $c('Assurance maladie (CNAM)', 2.75, 4.0, 'permanent'), $c('Capital décès', 1.0, 0.0)]),
                'source' => 'CNRPS, tableau d’évolution des cotisations (dernier taux publié : 2011)']),
        ];
        // Self-employed classes 1 to 10: a fixed quarterly base, 14.71 % paid by the person.
        foreach ([1524, 2286, 3048, 4572, 6096, 9144, 13716, 18288, 22860, 27432] as $i => $quarter) {
            $rows[] = $row(['code' => 'cnss_rtns_'.($i + 1), 'fund' => 'cnss', 'name' => 'Indépendants (RTNS) — classe '.($i + 1),
                'category' => 'Classe '.($i + 1), 'to_confirm' => true, 'base_mode' => 'fixed', 'fixed_base' => $quarter / 3,
                'components' => json_encode([$c('CNSS indépendants', 14.71, 0.0)]), 'source' => 'CLEISS, travailleurs indépendants, 2e trimestre 2025']);
        }
        DB::table('social_schemes')->insert($rows);

        Schema::table('employees', function (Blueprint $t) {
            $t->string('title', 60)->default('');
            $t->text('qualifications')->nullable();
            $t->string('social_fund', 10)->default('cnss');   // cnss | cnrps | none
            $t->foreignId('social_scheme_id')->nullable()->constrained('social_schemes')->nullOnDelete();
        });

        Schema::table('payroll_settings', function (Blueprint $t) {
            // Job-loss fund, on the salaries declared to the CNSS (finance law 2025, art. 17).
            $t->decimal('job_loss_employee_rate', 6, 4)->default(0.0050);
            $t->decimal('job_loss_employer_rate', 6, 4)->default(0.0050);
            // A month of effective work is 26 working days (Labour Code, art. 114).
            $t->decimal('monthly_days', 5, 2)->default(26);
            $t->json('absence_types')->nullable();
        });
        foreach (DB::table('payroll_settings')->get() as $s) {
            $rates = json_decode($s->overtime_rates ?? '[]', true) ?: [];
            if ($rates && ! in_array('night', array_column($rates, 'code'), true)) {
                $rates[] = ['code' => 'night', 'label' => 'Heures supplémentaires de nuit +75 %', 'rate' => 75];
                DB::table('payroll_settings')->where('id', $s->id)->update(['overtime_rates' => json_encode($rates)]);
            }
        }

        Schema::create('work_time_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $t->string('kind', 10);                        // overtime | late | absence
            $t->date('work_date');
            $t->date('end_date')->nullable();              // absences over several days
            $t->decimal('hours', 6, 2)->default(0);        // overtime and lateness
            $t->decimal('days', 5, 2)->default(0);         // absences, working days
            $t->string('rate_code', 20)->default('');      // overtime
            $t->string('absence_type', 20)->default('');
            $t->boolean('justified')->default(false);
            $t->string('certificate_ref', 120)->default('');
            $t->date('certificate_date')->nullable();      // when the paper was handed in
            $t->string('note')->default('');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['employee_id', 'work_date']);
        });

        Schema::create('payroll_items', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name', 120);
            $t->string('type', 10)->default('earning');    // earning | deduction
            $t->string('calc', 10)->default('fixed');      // fixed | percent | score
            $t->decimal('default_value', 12, 3)->default(0);
            $t->boolean('social')->default(true);          // in the CNSS base
            $t->boolean('permanent')->default(false);      // in the CNRPS base
            $t->boolean('taxable')->default(true);         // in the IRPP base
            $t->string('note', 255)->default('');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        $item = fn (string $code, string $name, string $calc, float $value, array $more = []) => $more + [
            'code' => $code, 'name' => $name, 'type' => 'earning', 'calc' => $calc, 'default_value' => $value,
            'social' => true, 'permanent' => false, 'taxable' => true, 'note' => '', 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ];
        DB::table('payroll_items')->insert([
            $item('RENDEMENT', 'Prime de rendement', 'score', 10, ['note' => 'Salaire de base × taux × note de rendement.']),
            $item('PRESENCE', 'Prime de présence', 'fixed', 0),
            $item('TRANSPORT', 'Prime de transport', 'fixed', 0),
            $item('PANIER', 'Prime de panier', 'fixed', 0),
            $item('ANCIENNETE', "Prime d'ancienneté", 'percent', 0, ['permanent' => true]),
            $item('TREIZIEME', '13e mois', 'percent', 100),
            $item('RETENUE', 'Autre retenue sur le net', 'fixed', 0, ['type' => 'deduction']),
        ]);

        Schema::table('payslips', function (Blueprint $t) {
            $t->decimal('absence_total', 12, 3)->default(0);
            $t->string('social_fund', 10)->default('cnss');
            $t->string('social_label', 160)->default('');
            $t->decimal('social_base', 12, 3)->default(0);
            $t->json('social_detail')->nullable();
        });
        DB::table('payslips')->update(['social_base' => DB::raw('gross_pay')]);

        Schema::table('payslip_lines', function (Blueprint $t) {
            $t->string('item_code', 30)->default('');
            $t->boolean('social')->default(true);
            $t->boolean('permanent')->default(false);
            $t->boolean('taxable')->default(true);
            $t->boolean('auto')->default(false);           // made from time entries and leave
            $t->decimal('days', 6, 2)->nullable();
            $t->decimal('score_percent', 6, 2)->nullable();
        });

        // CNRPS contributions are owed to another body than the CNSS ones.
        if (! DB::table('accounts')->where('code', '4312')->exists()) {
            DB::table('accounts')->insert(['code' => '4312', 'name' => 'CNRPS à payer', 'type' => 'liability',
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('account_mappings')->insertOrIgnore(['key' => 'cnrps_payable', 'account_code' => '4312', 'label' => 'CNRPS payable',
            'description' => 'Payroll statutory withholding', 'created_at' => $now, 'updated_at' => $now]);
    }

    public function down(): void
    {
        DB::table('account_mappings')->where('key', 'cnrps_payable')->delete();
        Schema::table('payslip_lines', fn (Blueprint $t) => $t->dropColumn(['item_code', 'social', 'permanent', 'taxable', 'auto', 'days', 'score_percent']));
        Schema::table('payslips', fn (Blueprint $t) => $t->dropColumn(['absence_total', 'social_fund', 'social_label', 'social_base', 'social_detail']));
        Schema::dropIfExists('payroll_items');
        Schema::dropIfExists('work_time_entries');
        Schema::table('payroll_settings', fn (Blueprint $t) => $t->dropColumn(['job_loss_employee_rate', 'job_loss_employer_rate', 'monthly_days', 'absence_types']));
        Schema::table('employees', function (Blueprint $t) {
            $t->dropConstrainedForeignId('social_scheme_id');
            $t->dropColumn(['title', 'qualifications', 'social_fund']);
        });
        Schema::dropIfExists('social_schemes');
    }
};
