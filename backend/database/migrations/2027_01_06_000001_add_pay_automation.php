<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bonuses and allowances that repeat by themselves on the payslip, advances
 * taken back over several months, and pay taxed once instead of twelve times.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_pay_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $t->foreignId('payroll_item_id')->constrained('payroll_items')->cascadeOnDelete();
            $t->decimal('value', 12, 3)->default(0);       // amount, or % of the base salary
            $t->decimal('score', 6, 2)->default(100);
            $t->json('months')->nullable();                // [12] = December only; null = every month
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::table('employee_advances', function (Blueprint $t) {
            // acompte: pay already earned, taken back at once. avance: a loan on
            // future pay, taken back by one tenth at most (Labour Code, art. 150).
            $t->string('kind', 10)->default('acompte');
            $t->decimal('monthly_amount', 12, 3)->nullable();
        });

        // Paid once in a while: the tax is that of the year with it, minus without it.
        Schema::table('payroll_items', fn (Blueprint $t) => $t->boolean('one_off')->default(false));
        Schema::table('payslip_lines', fn (Blueprint $t) => $t->boolean('one_off')->default(false));
        DB::table('payroll_items')->where('code', 'TREIZIEME')->update(['one_off' => true]);
    }

    public function down(): void
    {
        Schema::table('payslip_lines', fn (Blueprint $t) => $t->dropColumn('one_off'));
        Schema::table('payroll_items', fn (Blueprint $t) => $t->dropColumn('one_off'));
        Schema::table('employee_advances', fn (Blueprint $t) => $t->dropColumn(['kind', 'monthly_amount']));
        Schema::dropIfExists('employee_pay_items');
    }
};
