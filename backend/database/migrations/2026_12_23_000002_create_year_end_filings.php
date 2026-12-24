<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Year-end filings.
 *
 *  - company_profiles.liasse_amount_unit: the liasse fiscale carries whole
 *    numbers; millimes (default) or dinars
 *  - financial_statement_notes: the written parts of the notes to the
 *    financial statements, per year (the figures are generated)
 *  - fiscal_obligations: dépôt des états financiers au RNE, seven months
 *    after closing (31 July for a calendar year)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_profiles', function (Blueprint $t) {
            $t->string('liasse_amount_unit', 10)->default('millimes');
        });

        Schema::create('financial_statement_notes', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('year');
            $t->string('key', 40);
            $t->text('body');
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['year', 'key']);
        });

        $now = now();
        if (! DB::table('fiscal_obligations')->where('code', 'rne_financial_statements')->exists()) {
            DB::table('fiscal_obligations')->insert([
                'code' => 'rne_financial_statements', 'label' => 'Dépôt des états financiers au RNE',
                'months' => json_encode([7]), 'day' => 31, 'alert_days' => 20,
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('fiscal_obligations')->where('code', 'rne_financial_statements')->delete();
        Schema::dropIfExists('financial_statement_notes');
        Schema::table('company_profiles', fn (Blueprint $t) => $t->dropColumn('liasse_amount_unit'));
    }
};
