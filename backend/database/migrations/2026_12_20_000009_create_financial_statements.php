<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Financial statements, lettrage, year-end closing, depreciation postings.
 *
 *  - journal_entry_lines: the customer/supplier a line on a third-party
 *    account belongs to (backfilled from each entry's source document), and
 *    its lettrage code.
 *  - journal CL (clôture) for closing entries.
 *  - accounts 101 capital, 11 réserves, 12 résultats reportés, 13 résultat de
 *    l'exercice, 457 dividendes à payer, 22 immobilisations corporelles,
 *    282 amortissements, 6811 dotations aux amortissements.
 *  - fixed_assets / depreciation_entries: link to their journal entries.
 *  - fiscal_years: closing and result-allocation entries.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        Schema::table('journal_entry_lines', function (Blueprint $t) {
            $t->string('partner_type', 10)->nullable();   // customer | supplier
            $t->unsignedBigInteger('partner_id')->nullable();
            $t->string('lettering', 10)->nullable();
            $t->date('lettered_at')->nullable();
            $t->index(['partner_type', 'partner_id']);
        });

        Schema::table('fixed_assets', function (Blueprint $t) {
            $t->foreignId('acquisition_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
        });
        Schema::table('depreciation_entries', function (Blueprint $t) {
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
        });
        Schema::table('fiscal_years', function (Blueprint $t) {
            $t->foreignId('closing_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('allocation_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
        });

        if (! DB::table('journals')->where('code', 'CL')->exists()) {
            DB::table('journals')->insert(['code' => 'CL', 'name' => 'Year-end closing', 'name_fr' => 'Clôture de l\'exercice',
                'type' => 'misc', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach ([
            ['code' => '101', 'name' => 'Capital social', 'type' => 'equity'],
            ['code' => '11', 'name' => 'Réserves', 'type' => 'equity'],
            ['code' => '12', 'name' => 'Résultats reportés', 'type' => 'equity'],
            ['code' => '13', 'name' => "Résultat de l'exercice", 'type' => 'equity'],
            ['code' => '457', 'name' => 'Associés — dividendes à payer', 'type' => 'liability'],
            ['code' => '22', 'name' => 'Immobilisations corporelles', 'type' => 'asset'],
            ['code' => '282', 'name' => 'Amortissements des immobilisations corporelles', 'type' => 'asset'],
            ['code' => '6811', 'name' => 'Dotations aux amortissements', 'type' => 'expense'],
        ] as $a) {
            if (! DB::table('accounts')->where('code', $a['code'])->exists()) {
                DB::table('accounts')->insert($a + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach ([
            ['key' => 'reserves', 'account_code' => '11', 'label' => 'Reserves', 'description' => 'Réserves'],
            ['key' => 'retained_earnings', 'account_code' => '12', 'label' => 'Retained earnings', 'description' => 'Résultats reportés (report à nouveau)'],
            ['key' => 'year_result', 'account_code' => '13', 'label' => 'Result of the year', 'description' => "Résultat de l'exercice"],
            ['key' => 'dividends_payable', 'account_code' => '457', 'label' => 'Dividends payable', 'description' => 'Dividendes à payer'],
            ['key' => 'fixed_assets', 'account_code' => '22', 'label' => 'Fixed assets', 'description' => 'Immobilisations corporelles'],
            ['key' => 'accumulated_depreciation', 'account_code' => '282', 'label' => 'Accumulated depreciation', 'description' => 'Amortissements cumulés'],
            ['key' => 'depreciation_expense', 'account_code' => '6811', 'label' => 'Depreciation expense', 'description' => 'Dotations aux amortissements'],
        ] as $m) {
            if (! DB::table('account_mappings')->where('key', $m['key'])->exists()) {
                DB::table('account_mappings')->insert($m + ['created_at' => $now, 'updated_at' => $now]);
            }
        }

        // Backfill the customer/supplier on existing lines of third-party accounts.
        \App\Services\LedgerPartnerService::backfill();
    }

    public function down(): void
    {
        DB::table('account_mappings')->whereIn('key', ['reserves', 'retained_earnings', 'year_result', 'dividends_payable', 'fixed_assets',
            'accumulated_depreciation', 'depreciation_expense'])->delete();
        Schema::table('fiscal_years', function (Blueprint $t) {
            $t->dropConstrainedForeignId('closing_entry_id');
            $t->dropConstrainedForeignId('allocation_entry_id');
        });
        Schema::table('depreciation_entries', fn (Blueprint $t) => $t->dropConstrainedForeignId('journal_entry_id'));
        Schema::table('fixed_assets', fn (Blueprint $t) => $t->dropConstrainedForeignId('acquisition_entry_id'));
        Schema::table('journal_entry_lines', function (Blueprint $t) {
            $t->dropIndex(['partner_type', 'partner_id']);
            $t->dropColumn(['partner_type', 'partner_id', 'lettering', 'lettered_at']);
        });
    }
};
