<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Early repayment of loans (an "early" row in the schedule, with the bank's
 * penalty), and one barcode per product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loan_installments', function (Blueprint $t) {
            $t->string('kind', 10)->default('scheduled');       // scheduled | early
            $t->decimal('penalty', 14, 3)->default(0);          // indemnité de remboursement anticipé
        });
        Schema::table('products', function (Blueprint $t) {
            $t->string('barcode', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->dropUnique(['barcode']);
            $t->dropColumn('barcode');
        });
        Schema::table('loan_installments', fn (Blueprint $t) => $t->dropColumn(['kind', 'penalty']));
    }
};
