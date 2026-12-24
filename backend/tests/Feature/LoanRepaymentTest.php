<?php

namespace Tests\Feature;

use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\JournalEntry;
use App\Models\Loan;
use App\Models\User;
use App\Services\LoanRepaymentService;
use App\Services\LoanService;
use App\Services\TaxDeclarationService;
use App\Services\VatService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Loans repaid before their term, in full or in part; leasing buy-out. */
class LoanRepaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->travelTo('2026-04-25 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
    }

    /** 12 000 at 12 %, 12 months from 10 February; the first three instalments are paid. */
    private function loan(array $over = [], int $paid = 3): Loan
    {
        $loan = LoanService::create($over + ['kind' => 'loan', 'label' => 'Crédit', 'lender' => 'BIAT', 'principal' => 12000, 'annual_rate' => 12,
            'periods' => 12, 'frequency' => 'monthly', 'method' => 'annuity', 'start_date' => '2026-01-10', 'first_due_date' => '2026-02-10',
            'bank_account_id' => BankAccount::create(['bank_id' => Bank::where('code', 'BIAT')->value('id'), 'label' => 'CC', 'currency' => 'TND'])->id], $this->manager);
        LoanService::activate($loan, $this->manager);
        foreach ($loan->installments()->take($paid)->get() as $i) {
            LoanService::pay($i, $this->manager);
        }

        return $loan->refresh();
    }

    private function api(): static
    {
        return $this->actingAs($this->manager, 'api');
    }

    private function bal(string $key): float
    {
        return (float) DB::table('journal_entry_lines')->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', AccountMap::code($key))->sum(DB::raw('debit - credit'));
    }

    public function test_full_repayment_closes_the_loan(): void
    {
        $loan = $this->loan();
        $owed = (float) $loan->installments->where('status', 'pending')->sum('principal');
        $next = (float) $loan->installments->firstWhere('status', 'pending')->interest;

        // 15 days of the 30 between 10 April and 10 May.
        $q = $this->api()->postJson("/api/v1/loans/{$loan->id}/repayment-quote", ['date' => '2026-04-25', 'penalty' => 90, 'vat' => 17.1])->assertOk()->json();
        $this->assertTrue($q['full']);
        $this->assertEqualsWithDelta($owed, $q['amount'], 0.001);
        $this->assertEqualsWithDelta($next / 2, $q['interest'], 0.001);
        $this->assertEqualsWithDelta($owed + $next / 2 + 107.1, $q['total'], 0.002);

        $interest = $this->bal('loan_interest');
        $r = $this->api()->postJson("/api/v1/loans/{$loan->id}/repay", ['date' => '2026-04-25', 'penalty' => 90, 'vat' => 17.1])->assertOk()
            ->assertJsonPath('status', 'closed')->assertJsonPath('remaining_principal', 0)->json();
        $this->assertCount(4, $r['schedule']);
        $this->assertSame('early', $r['schedule'][3]['kind']);
        $this->assertEqualsWithDelta(0, $this->bal('loans_payable'), 0.001);
        $this->assertEqualsWithDelta($next / 2, $this->bal('loan_interest') - $interest, 0.001);
        $this->assertEqualsWithDelta(90, $this->bal('bank_fees'), 0.001);
        $vat = VatService::forPeriod('2026-04-01', '2026-04-30');
        $this->assertEqualsWithDelta(17.1, $vat['input_vat'], 0.001);
        $this->assertEqualsWithDelta(90, $vat['financing']['base'], 0.001);              // a loan: only the penalty bears TVA
        $this->api()->postJson("/api/v1/loans/{$loan->id}/repay", ['date' => '2026-04-25'])->assertStatus(422);
    }

    public function test_partial_repayment_keeps_the_instalment_and_shortens_the_loan(): void
    {
        $loan = $this->loan();
        $old = $loan->installments->firstWhere('status', 'pending');
        $r = $this->api()->postJson("/api/v1/loans/{$loan->id}/repay", ['date' => '2026-04-25', 'amount' => 4000, 'mode' => 'term'])->assertOk()
            ->assertJsonPath('status', 'active')->json();
        $rows = array_slice($r['schedule'], 4);
        $this->assertLessThan(9, count($rows));
        $this->assertEqualsWithDelta((float) $old->total, $rows[0]['total'], 0.001);
        $this->assertSame('2026-05-10', $rows[0]['due_date']);
        $this->assertSame(range(1, count($r['schedule'])), array_column($r['schedule'], 'sequence'));
        $this->assertEqualsWithDelta(12000, array_sum(array_column($r['schedule'], 'principal')), 0.001);
        $this->assertEqualsWithDelta(0, end($rows)['closing_balance'], 0.0001);

        // The rest is paid normally until the loan closes with nothing owed.
        foreach ($rows as $row) {
            $this->api()->postJson("/api/v1/loan-installments/{$row['id']}/pay")->assertOk();
        }
        $this->assertSame('closed', $loan->fresh()->status);
        $this->assertEqualsWithDelta(0, $this->bal('loans_payable'), 0.001);
        foreach (JournalEntry::with('lines')->get() as $e) {
            $this->assertEqualsWithDelta($e->lines->sum('debit'), $e->lines->sum('credit'), 0.0005);
        }
    }

    public function test_partial_repayment_with_smaller_equal_instalments(): void
    {
        $loan = $this->loan();
        $q = LoanRepaymentService::quote($loan, ['date' => '2026-04-25', 'amount' => 4000, 'mode' => 'instalment']);
        $this->assertCount(9, $q['schedule']);
        $totals = array_column($q['schedule'], 'total');
        $this->assertLessThan(0.02, max($totals) - min($totals));                       // equal, the last absorbs the rounding
        $this->assertEqualsWithDelta($q['balance'], array_sum(array_column($q['schedule'], 'principal')), 0.001);
        $term = LoanRepaymentService::quote($loan, ['date' => '2026-04-25', 'amount' => 4000, 'mode' => 'term']);
        $this->assertGreaterThan($q['saved'], $term['saved']);                          // shorter saves more interest
        $this->assertGreaterThan(0, $q['saved']);
    }

    public function test_other_schedules(): void
    {
        // Constant principal, still in the interest-only period (2 of 4 left).
        $loan = $this->loan(['method' => 'constant_principal', 'deferral_periods' => 5]);
        $q = LoanRepaymentService::quote($loan, ['date' => '2026-04-25', 'amount' => 5000, 'mode' => 'instalment']);
        $this->assertCount(9, $q['schedule']);
        $this->assertEqualsWithDelta(0, $q['schedule'][1]['principal'], 0.001);
        $this->assertEqualsWithDelta(1000, $q['schedule'][2]['principal'], 0.001);      // 7 000 over 7
        $term = LoanRepaymentService::quote($loan, ['date' => '2026-04-25', 'amount' => 5000, 'mode' => 'term']);
        $this->assertEqualsWithDelta(7000, array_sum(array_column($term['schedule'], 'principal')), 0.001);
        $this->assertLessThan(9, count($term['schedule']));

        // No interest at all.
        $free = $this->loan(['annual_rate' => 0]);
        $q = LoanRepaymentService::quote($free, ['date' => '2026-04-25', 'amount' => 4500, 'mode' => 'instalment']);
        $this->assertEqualsWithDelta(500, $q['schedule'][0]['total'], 0.001);
    }

    public function test_refusals(): void
    {
        $loan = $this->loan([], 2);                                                     // the April instalment is unpaid
        $try = fn (array $in) => $this->api()->postJson("/api/v1/loans/{$loan->id}/repay", $in)->assertStatus(422);
        $try(['date' => '2026-04-25']);
        LoanService::pay($loan->installments()->where('status', 'pending')->first(), $this->manager);
        $try(['date' => '2026-04-26']);                                                 // tomorrow
        $try(['date' => '2026-04-01']);                                                 // before the last payment
        $try(['date' => '2026-04-25', 'amount' => 50000]);
        $this->assertSame(9, $loan->installments()->where('status', 'pending')->count());
        $this->manager->update(['role' => 'employee']);
        $this->api()->postJson("/api/v1/loans/{$loan->id}/repay", ['date' => '2026-04-25'])->assertForbidden();
    }

    public function test_leasing_buy_out_and_its_tva(): void
    {
        $l = $this->loan(['kind' => 'leasing', 'principal' => 50000, 'periods' => 36, 'residual_value' => 1000, 'vat_rate' => 19]);
        $first = $l->installments->first();
        // TVA of the rents reaches the TVA report and the monthly declaration.
        $this->assertEqualsWithDelta((float) $first->vat, VatService::forPeriod('2026-02-01', '2026-02-28')['financing']['vat'], 0.001);
        $this->assertEqualsWithDelta((float) $first->vat, TaxDeclarationService::compute('2026-02')['vat']['deductible'], 0.001);
        $this->assertEqualsWithDelta((float) $first->vat, VatService::creditBefore('2026-03-01'), 0.001);

        $this->api()->postJson("/api/v1/loans/{$l->id}/repay", ['date' => '2026-04-25', 'amount' => 1000])->assertStatus(422);
        $q = LoanRepaymentService::quote($l, ['date' => '2026-04-25', 'penalty' => 100]);
        $this->assertEqualsWithDelta(($q['amount'] + $q['interest'] + 100) * 0.19, $q['vat'], 0.001);
        $this->api()->postJson("/api/v1/loans/{$l->id}/repay", ['date' => '2026-04-25', 'penalty' => 100])->assertOk()->assertJsonPath('status', 'closed');
        $this->assertEqualsWithDelta(0, $this->bal('leasing_payable'), 0.001);
    }
}
