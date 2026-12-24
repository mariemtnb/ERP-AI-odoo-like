<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Budgets, and income or expenses spread over the period they cover.
 *
 * It also puts the chart in line with the Tunisian nomenclature: 471 is
 * "Charges constatées d'avance" and the suspense account is 461. The account
 * row that was called 471 keeps its postings and takes the code 461.
 */
return new class extends Migration
{
    private const MAPPINGS = [
        ['key' => 'prepaid_expenses', 'account_code' => '471', 'label' => 'Prepaid expenses', 'description' => "Charges constatées d'avance"],
        ['key' => 'deferred_income', 'account_code' => '472', 'label' => 'Deferred income', 'description' => "Produits constatés d'avance"],
    ];

    public function up(): void
    {
        Schema::create('budgets', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->date('starts_on');
            $t->date('ends_on');
            $t->string('status', 12)->default('draft');           // draft | approved
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
        });
        Schema::create('budget_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('budget_id')->constrained()->cascadeOnDelete();
            $t->foreignId('account_id')->constrained()->restrictOnDelete();
            $t->date('month');                                    // first day of the month
            $t->decimal('amount', 14, 3);
            $t->unique(['budget_id', 'account_id', 'month']);
        });

        Schema::create('deferrals', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->unique();
            $t->string('kind', 10);                               // expense | income
            $t->string('label', 160);
            $t->string('reference', 80)->default('');
            $t->foreignId('account_id')->constrained()->restrictOnDelete();
            $t->decimal('amount', 14, 3);
            $t->date('recorded_on');
            $t->date('starts_on');
            $t->date('ends_on');
            $t->string('method', 10)->default('months');          // months | days
            $t->string('status', 12)->default('running');         // running | done | stopped
            $t->foreignId('entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('stop_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('deferral_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('deferral_id')->constrained()->cascadeOnDelete();
            $t->date('due_on');                                   // posting date
            $t->decimal('amount', 14, 3);
            $t->string('status', 12)->default('pending');         // pending | posted | cancelled
            $t->foreignId('entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
        });

        Schema::create('delivery_cutoffs', function (Blueprint $t) {
            $t->id();
            $t->date('cutoff_date');
            $t->decimal('amount', 14, 3);
            $t->json('detail');
            $t->string('status', 12)->default('posted');          // posted | cancelled
            $t->foreignId('entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('reversal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        // A credit note for goods that never left, as opposed to a return.
        Schema::table('credit_notes', fn (Blueprint $t) => $t->boolean('undelivered')->default(false));

        $now = now();
        $this->moveSuspense('471', '461');
        foreach ([
            ['code' => '471', 'name' => "Charges constatées d'avance", 'type' => 'asset'],
            ['code' => '472', 'name' => "Produits constatés d'avance", 'type' => 'liability'],
        ] as $a) {
            if (! DB::table('accounts')->where('code', $a['code'])->exists()) {
                DB::table('accounts')->insert($a + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach (self::MAPPINGS as $m) {
            if (! DB::table('account_mappings')->where('key', $m['key'])->exists()) {
                DB::table('account_mappings')->insert($m + ['created_at' => $now, 'updated_at' => $now]);
            }
        }

        // "revenue" is not an account type: exchange gains were missing from the income statement.
        DB::table('accounts')->where('type', 'revenue')->update(['type' => 'income']);
    }

    /** Give the suspense account another code; its postings follow because they point to its id. */
    private function moveSuspense(string $from, string $to): void
    {
        $free = ! DB::table('accounts')->where('code', $to)->exists();
        if ($free && DB::table('account_mappings')->where('key', 'suspense')->where('account_code', $from)->exists()) {
            DB::table('accounts')->where('code', $from)->update(['code' => $to]);
            DB::table('account_mappings')->where('account_code', $from)->update(['account_code' => $to]);
        }
    }

    public function down(): void
    {
        Schema::table('credit_notes', fn (Blueprint $t) => $t->dropColumn('undelivered'));
        Schema::dropIfExists('delivery_cutoffs');
        Schema::dropIfExists('deferral_lines');
        Schema::dropIfExists('deferrals');
        Schema::dropIfExists('budget_lines');
        Schema::dropIfExists('budgets');
        DB::table('account_mappings')->whereIn('key', array_column(self::MAPPINGS, 'key'))->delete();
        // The accounts may carry postings: 471 is freed for the suspense account only when empty.
        $id = DB::table('accounts')->where('code', '471')->value('id');
        if ($id && ! DB::table('journal_entry_lines')->where('account_id', $id)->exists()) {
            DB::table('accounts')->where('id', $id)->delete();
            $this->moveSuspense('461', '471');
        }
    }
};
