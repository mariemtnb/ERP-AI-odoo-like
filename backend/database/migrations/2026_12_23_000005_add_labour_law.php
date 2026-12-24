<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Labour law in payroll and HR.
 *
 *  - public_holidays: fixed national holidays repeat every year (seeded);
 *    Islamic holidays move with the lunar calendar and are typed each year
 *  - payroll settings: leave accrual per month, whether Saturday counts as a
 *    leave day (jours ouvrables), weekly hours regime and overtime rates
 *  - salary_grids: convention collective grids (category × échelon), with the
 *    years spent in an échelon before the next one
 *  - employees: grid, date of the current échelon, opening leave balance
 *  - employee_salary_changes: history of grid assignments and steps
 *  - payslip lines: overtime hours and rate; payslips: leave balance snapshot
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_holidays', function (Blueprint $t) {
            $t->id();
            $t->date('date');
            $t->string('name', 120);
            $t->string('kind', 10)->default('fixed');   // fixed | islamic | other
            $t->boolean('recurring')->default(false);   // same day every year
            $t->boolean('paid')->default(false);        // chômé et payé
            $t->timestamps();
            $t->index('date');
        });

        $now = now();
        $fixed = [
            ['01-01', "Jour de l'an", false],
            ['03-20', "Fête de l'indépendance", true],
            ['04-09', 'Journée des martyrs', false],
            ['05-01', 'Fête du travail', true],
            ['07-25', 'Fête de la République', true],
            ['08-13', 'Fête de la femme', false],
            ['10-15', "Fête de l'évacuation", false],
            ['12-17', 'Fête de la révolution', true],
        ];
        DB::table('public_holidays')->insert(array_map(fn ($h) => [
            'date' => '2000-'.$h[0], 'name' => $h[1], 'kind' => 'fixed', 'recurring' => true,
            'paid' => $h[2], 'created_at' => $now, 'updated_at' => $now,
        ], $fixed));

        Schema::table('payroll_settings', function (Blueprint $t) {
            $t->decimal('leave_days_per_month', 5, 2)->default(1);
            $t->boolean('leave_count_saturday')->default(true);
            $t->decimal('weekly_hours', 5, 2)->default(48);
            $t->json('overtime_rates')->nullable();
        });
        DB::table('payroll_settings')->update(['overtime_rates' => json_encode(self::defaultRates())]);

        Schema::create('salary_grids', function (Blueprint $t) {
            $t->id();
            $t->string('convention', 120);
            $t->string('category', 40);
            $t->unsignedSmallInteger('echelon');
            $t->decimal('base_salary', 14, 3);
            $t->decimal('step_years', 4, 1)->nullable();  // years before the next échelon
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['convention', 'category', 'echelon']);
        });

        Schema::table('employees', function (Blueprint $t) {
            $t->foreignId('salary_grid_id')->nullable()->constrained('salary_grids')->nullOnDelete();
            $t->date('grid_step_since')->nullable();
            $t->decimal('leave_opening_balance', 6, 2)->default(0);
            $t->date('leave_opening_date')->nullable();
        });

        Schema::create('employee_salary_changes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->date('effective_date');
            $t->decimal('old_salary', 14, 3)->default(0);
            $t->decimal('new_salary', 14, 3);
            $t->foreignId('old_grid_id')->nullable()->constrained('salary_grids')->nullOnDelete();
            $t->foreignId('new_grid_id')->nullable()->constrained('salary_grids')->nullOnDelete();
            $t->string('reason', 20);  // hire | step | manual
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::table('payslip_lines', function (Blueprint $t) {
            $t->string('kind', 20)->default('');
            $t->decimal('hours', 7, 2)->nullable();
            $t->decimal('rate_percent', 6, 2)->nullable();
        });
        Schema::table('payslips', function (Blueprint $t) {
            $t->decimal('leave_accrued', 7, 2)->default(0);
            $t->decimal('leave_taken', 7, 2)->default(0);
            $t->decimal('leave_balance', 7, 2)->default(0);
        });
    }

    public static function defaultRates(): array
    {
        return [
            ['code' => 'ot25', 'label' => 'Heures supplémentaires +25 %', 'rate' => 25],
            ['code' => 'ot50', 'label' => 'Heures supplémentaires +50 %', 'rate' => 50],
            ['code' => 'ot75', 'label' => 'Heures supplémentaires +75 %', 'rate' => 75],
            ['code' => 'holiday', 'label' => 'Jour férié ou de repos +100 %', 'rate' => 100],
        ];
    }

    public function down(): void
    {
        Schema::table('payslips', fn (Blueprint $t) => $t->dropColumn(['leave_accrued', 'leave_taken', 'leave_balance']));
        Schema::table('payslip_lines', fn (Blueprint $t) => $t->dropColumn(['kind', 'hours', 'rate_percent']));
        Schema::dropIfExists('employee_salary_changes');
        Schema::table('employees', function (Blueprint $t) {
            $t->dropConstrainedForeignId('salary_grid_id');
            $t->dropColumn(['grid_step_since', 'leave_opening_balance', 'leave_opening_date']);
        });
        Schema::dropIfExists('salary_grids');
        Schema::table('payroll_settings', fn (Blueprint $t) => $t->dropColumn(['leave_days_per_month', 'leave_count_saturday', 'weekly_hours', 'overtime_rates']));
        Schema::dropIfExists('public_holidays');
    }
};
