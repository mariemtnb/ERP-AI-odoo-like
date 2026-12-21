<?php

namespace Tests\Feature;

use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Customer;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\Notification;
use App\Models\PaymentInstrument;
use App\Models\User;
use App\Services\InstrumentService;
use App\Services\LoanService;
use App\Services\NotificationScanner;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Loans, leasing, escompte of traites. */
class BankCreditTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->travelTo('2026-01-10 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->bank = BankAccount::create(['bank_id' => Bank::where('code', 'BIAT')->value('id'), 'label' => 'CC', 'currency' => 'TND']);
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

    public function test_annuity_schedule(): void
    {
        $rows = LoanService::schedule(['principal' => 12000, 'annual_rate' => 12, 'periods' => 12, 'frequency' => 'monthly',
            'method' => 'annuity', 'first_due_date' => '2026-02-10']);
        $this->assertCount(12, $rows);
        $this->assertEqualsWithDelta(120, $rows[0]['interest'], 0.001);                 // 1 % of 12 000
        $this->assertEqualsWithDelta(1066.185, $rows[0]['total'], 0.001);               // constant instalment
        $this->assertEqualsWithDelta(1066.185, $rows[5]['total'], 0.002);
        $this->assertEqualsWithDelta(12000, array_sum(array_column($rows, 'principal')), 0.001);
        $this->assertEqualsWithDelta(0, $rows[11]['closing_balance'], 0.0001);
        $this->assertSame('2026-03-10', $rows[1]['due_date']);
    }

    public function test_constant_principal_with_deferral(): void
    {
        $rows = LoanService::schedule(['principal' => 6000, 'annual_rate' => 6, 'periods' => 8, 'frequency' => 'quarterly',
            'method' => 'constant_principal', 'deferral_periods' => 2, 'first_due_date' => '2026-04-01']);
        $this->assertEqualsWithDelta(0, $rows[0]['principal'], 0.001);
        $this->assertEqualsWithDelta(90, $rows[1]['interest'], 0.001);                  // 1.5 % per quarter, interest only
        $this->assertEqualsWithDelta(1000, $rows[2]['principal'], 0.001);               // 6 000 / 6
        $this->assertSame('2026-07-01', $rows[1]['due_date']);
        $this->assertEqualsWithDelta(0, $rows[7]['closing_balance'], 0.0001);
    }

    public function test_loan_disbursement_payments_and_closing(): void
    {
        $loan = $this->api()->postJson('/api/v1/loans', ['kind' => 'loan', 'label' => 'Crédit équipement', 'lender' => 'BIAT',
            'bank_account_id' => $this->bank->id, 'principal' => 12000, 'annual_rate' => 12, 'periods' => 12, 'frequency' => 'monthly',
            'first_due_date' => '2026-02-10', 'start_date' => '2026-01-10'])->assertCreated()->json();
        $this->assertCount(12, $loan['schedule']);

        $this->api()->postJson("/api/v1/loan-installments/{$loan['schedule'][0]['id']}/pay")->assertStatus(422);   // not active
        $this->api()->postJson("/api/v1/loans/{$loan['id']}/activate")->assertOk()->assertJsonPath('status', 'active');
        $this->assertEqualsWithDelta(-12000, $this->bal('loans_payable'), 0.001);

        $this->api()->postJson("/api/v1/loan-installments/{$loan['schedule'][1]['id']}/pay")->assertStatus(422);   // order
        foreach ($loan['schedule'] as $row) {
            $this->api()->postJson("/api/v1/loan-installments/{$row['id']}/pay")->assertOk();
        }
        $this->assertEqualsWithDelta(0, $this->bal('loans_payable'), 0.001);
        $this->assertEqualsWithDelta($loan['total_interest'], $this->bal('loan_interest'), 0.001);
        $this->api()->getJson("/api/v1/loans/{$loan['id']}")->assertJsonPath('status', 'closed');
    }

    public function test_leasing_contract_with_residual_value_and_vat(): void
    {
        $l = $this->api()->postJson('/api/v1/loans', ['kind' => 'leasing', 'label' => 'Camion Isuzu', 'lender' => 'Tunisie Leasing',
            'bank_account_id' => $this->bank->id, 'principal' => 50000, 'annual_rate' => 10, 'periods' => 36, 'frequency' => 'monthly',
            'residual_value' => 1000, 'vat_rate' => 19, 'first_due_date' => '2026-02-01', 'start_date' => '2026-01-10'])->assertCreated()->json();
        $this->assertCount(37, $l['schedule']);                                           // 36 rents + purchase option
        $this->assertEqualsWithDelta(1000, $l['schedule'][35]['closing_balance'], 0.0001);
        $this->assertEqualsWithDelta(1000, $l['schedule'][36]['principal'], 0.0001);
        $this->assertEqualsWithDelta(190, $l['schedule'][36]['vat'], 0.0001);

        $this->api()->postJson("/api/v1/loans/{$l['id']}/activate")->assertOk();
        $this->assertEqualsWithDelta(50000, $this->bal('leased_assets'), 0.001);
        $this->assertEqualsWithDelta(-50000, $this->bal('leasing_payable'), 0.001);
        $this->assertTrue(FixedAsset::where('category', 'leasing')->where('name', 'Camion Isuzu')->exists());

        $first = $l['schedule'][0];
        $this->api()->postJson("/api/v1/loan-installments/{$first['id']}/pay")->assertOk();
        $this->assertEqualsWithDelta(round(($first['principal'] + $first['interest']) * 0.19, 3), $this->bal('vat_deductible'), 0.001);
        foreach (JournalEntry::with('lines')->get() as $e) {
            $this->assertEqualsWithDelta($e->lines->sum('debit'), $e->lines->sum('credit'), 0.0005);
        }
    }

    private function traite(float $amount = 1000): PaymentInstrument
    {
        return InstrumentService::create(['kind' => PaymentInstrument::KIND_TRAITE, 'direction' => PaymentInstrument::DIRECTION_IN,
            'instrument_reference' => 'T-'.uniqid(), 'amount' => $amount, 'issue_date' => '2026-01-05', 'due_date' => '2026-04-05',
            'customer_id' => Customer::firstOrCreate(['name' => 'Client'])->id], $this->manager);
    }

    public function test_escompte_paid_at_maturity(): void
    {
        $t = $this->traite();
        $this->api()->postJson("/api/v1/instruments/{$t->id}/discount", ['bank_account_id' => $this->bank->id,
            'interest' => 12, 'commission' => 5, 'commission_vat' => 0.95])->assertOk()->assertJsonPath('status', 'discounted');
        $this->assertEqualsWithDelta(-1000, $this->bal('notes_discounted'), 0.001);
        $this->assertEqualsWithDelta(12, $this->bal('discount_charges'), 0.001);

        InstrumentService::clear($t->refresh(), $this->manager, '2026-04-05');
        $this->assertEqualsWithDelta(0, $this->bal('notes_discounted'), 0.001);
        $this->assertEqualsWithDelta(0, $this->bal('notes_receivable'), 0.001);

        // A cheque cannot be discounted.
        $cheque = InstrumentService::create(['kind' => PaymentInstrument::KIND_CHEQUE, 'direction' => PaymentInstrument::DIRECTION_IN,
            'instrument_reference' => 'C1', 'amount' => 100, 'issue_date' => '2026-01-05', 'customer_id' => $t->customer_id], $this->manager);
        $this->api()->postJson("/api/v1/instruments/{$cheque->id}/discount", ['bank_account_id' => $this->bank->id, 'interest' => 1])->assertStatus(422);
    }

    public function test_escompte_unpaid_at_maturity(): void
    {
        $t = $this->traite();
        InstrumentService::discount($t, $this->manager, $this->bank->id, 12, 5, 0.95);
        InstrumentService::bounce($t->refresh(), $this->manager, 'Impayé à l\'échéance', 0, '2026-04-06');

        $this->assertEqualsWithDelta(0, $this->bal('notes_discounted'), 0.001);
        // Receiving the traite credited the customer 1 000; the unpaid return debits it back.
        $this->assertEqualsWithDelta(0, $this->bal('receivable'), 0.001);
        $this->assertEqualsWithDelta(0, $this->bal('notes_receivable'), 0.001);
        // The bank credited 982.05 at discount and took 1 000 back: the agios are lost.
        $bank = (float) DB::table('journal_entry_lines')->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', AccountMap::code('bank'))->sum(DB::raw('debit - credit'));
        $this->assertEqualsWithDelta(-17.95, $bank, 0.001);
        $this->assertSame(PaymentInstrument::STATUS_BOUNCED, $t->fresh()->status);
    }

    public function test_instalments_due_soon_are_alerted(): void
    {
        $loan = LoanService::create(['kind' => 'loan', 'label' => 'Crédit', 'lender' => '', 'principal' => 1200, 'annual_rate' => 0,
            'periods' => 12, 'frequency' => 'monthly', 'first_due_date' => '2026-01-15', 'start_date' => '2026-01-01',
            'bank_account_id' => $this->bank->id], $this->manager);
        LoanService::activate($loan, $this->manager);
        \App\Models\FiscalObligation::query()->update(['is_active' => false]);
        NotificationScanner::scan();
        $this->assertTrue(Notification::where('type', 'loan.installment')->exists());
    }
}
