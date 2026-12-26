<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Employee;
use App\Models\FiscalObligationFiling;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\User;
use App\Services\EmployerDeclarationService;
use App\Services\PaymentService;
use App\Services\PayrollService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Employer charges, CNSS quarterly declaration and file, déclaration de l'employeur. */
class PayrollDeclarationTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private Employee $ali;
    private Employee $sonia;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->travelTo('2026-04-20 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        CompanyProfile::current()->update([
            'legal_name' => 'Société Test SARL', 'tax_id' => '1234567', 'vat_code' => 'A', 'category_code' => 'M',
            'establishment_code' => '000', 'city' => 'Tunis', 'postal_code' => '1001', 'address' => 'Rue de Marseille',
            'activity' => 'Commerce', 'cnss_employer_number' => '123456-78', 'tfp_rate' => 2, 'foprolos_rate' => 1,
        ]);
        $this->ali = Employee::create(['code' => 'E1', 'first_name' => 'Ali', 'last_name' => 'Ben Salah', 'base_salary' => 2000,
            'cin' => '01234567', 'cnss_number' => '12345678-90', 'job_title' => 'Comptable', 'marital_status' => 2, 'dependent_children' => 1]);
        $this->sonia = Employee::create(['code' => 'E2', 'first_name' => 'Sonia', 'last_name' => 'Trabelsi', 'base_salary' => 1500, 'cin' => '07654321']);
        foreach (['2026-01-01', '2026-02-01', '2026-03-01'] as $m) {
            PayrollService::approveRun(PayrollService::createRun($m, $this->manager), $this->manager);
        }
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

    public function test_approval_books_the_employer_charges(): void
    {
        // Per month: gross 3 500 → CNSS employer 16.57 % + 0.5 % = 597.45, TFP 70, FOPROLOS 35.
        $this->assertEqualsWithDelta(3 * 597.45, $this->bal('social_charges_expense'), 0.01);
        $this->assertEqualsWithDelta(-3 * 105, $this->bal('payroll_taxes_payable'), 0.01);
        $run = $this->api()->getJson('/api/v1/payroll/runs')->json('results.0') ?? $this->api()->getJson('/api/v1/payroll/runs')->json('0');
        $this->assertEqualsWithDelta(70, (float) $run['tfp_total'], 0.001);
        foreach (JournalEntry::with('lines')->get() as $e) {
            $this->assertEqualsWithDelta($e->lines->sum('debit'), $e->lines->sum('credit'), 0.0005);
        }
    }

    public function test_cnss_quarter_file_and_payment(): void
    {
        $this->api()->postJson('/api/v1/cnss-declarations', ['year' => 2026, 'quarter' => 2])->assertStatus(422);   // not over

        $d = $this->api()->postJson('/api/v1/cnss-declarations', ['year' => 2026, 'quarter' => 1])->assertCreated()->json();
        $this->assertCount(2, $d['data']['rows']);
        $this->assertEqualsWithDelta(10500, $d['total_salaries'], 0.001);
        $this->assertEqualsWithDelta(10500 * (0.0968 + 0.1707), $d['total_due'], 0.05);
        $this->assertSame('2026-04-15', $d['due_date']);
        $this->assertSame(['Sonia Trabelsi'], $d['data']['missing_cnss_number']);

        // Sonia has no CNSS number: no file.
        $this->api()->get("/api/v1/cnss-declarations/{$d['id']}/download")->assertStatus(422);
        $this->sonia->update(['cnss_number' => '2222222211']);
        $this->api()->postJson("/api/v1/cnss-declarations/{$d['id']}/refresh")->assertOk();

        $res = $this->api()->get("/api/v1/cnss-declarations/{$d['id']}/download")->assertOk();
        $lines = explode("\r\n", rtrim($res->getContent(), "\r\n"));
        $this->assertCount(2, $lines);
        foreach ($lines as $l) {
            $this->assertSame(80, strlen($l));
        }
        // employer 12345678 | code 00 | assuré 1234567890 | T1 | 26 | 6 000 000 millimes | 000000 | ALI BEN SALAH | page 001 | line 01
        $this->assertSame('12345678'.'00'.'1234567890'.'1'.'26'.'06000000'.'000000', substr($lines[0], 0, 37));
        $this->assertSame(str_pad('ALI BEN SALAH', 34), substr($lines[0], 37, 34));
        $this->assertSame('00101    ', substr($lines[0], 71));
        $this->assertSame('00102', substr($lines[1], 71, 5));

        $this->api()->postJson("/api/v1/cnss-declarations/{$d['id']}/file", ['filed_at' => '2026-04-10'])->assertOk();
        $this->api()->postJson("/api/v1/cnss-declarations/{$d['id']}/pay", ['paid_at' => '2026-04-12', 'payment_method' => 'cash', 'receipt_number' => 'CNSS-1'])
            ->assertOk()->assertJsonPath('status', 'paid');
        $this->assertEqualsWithDelta(0, $this->bal('cnss_payable'), 0.05);
        $this->assertTrue(FiscalObligationFiling::where('due_month', '2026-04')->exists());
    }

    public function test_employer_declaration_files_follow_the_dgi_layout(): void
    {
        $sup = Supplier::create(['name' => 'Cabinet Expert', 'tax_id' => '7654321/B/M/000', 'address' => 'Sfax']);
        PaymentService::record(['direction' => 'outbound', 'method' => 'cash', 'payment_date' => '2026-02-10', 'supplier_id' => $sup->id,
            'gross_amount' => 1000, 'withholding_code' => 'fees_real'], $this->manager);                 // 30 → line 9 / annex II
        PaymentService::record(['direction' => 'outbound', 'method' => 'cash', 'payment_date' => '2026-03-10', 'supplier_id' => $sup->id,
            'gross_amount' => 2000, 'withholding_code' => 'purchases'], $this->manager);                 // 30 at 1.5 % → line 32 only

        $d = $this->api()->getJson('/api/v1/employer-declaration/2026')->assertOk()->json();
        $this->assertCount(2, $d['annex1']);
        $this->assertCount(1, $d['annex2']);
        $this->assertEqualsWithDelta(30, $d['summary'][9]['amount'], 0.001);
        $this->assertEqualsWithDelta(30, $d['summary'][32]['amount'], 0.001);

        $files = EmployerDeclarationService::files(2026);
        $this->assertSame(['DECEMP_26', 'ANXEMP_1_26_1', 'ANXEMP_2_26_1'], array_keys($files));

        $dec = explode("\r\n", rtrim($files['DECEMP_26'], "\r\n"));
        $this->assertCount(49, $dec);
        foreach ($dec as $l) {
            $this->assertSame(38, strlen($l));
        }
        $this->assertSame('0001234567AM0002026' . '0011111', substr($dec[0], 0, 26));
        $this->assertSame('030', substr($dec[9], 0, 3));                       // DECEMP09 honoraires régime réel
        $this->assertSame('000000001000000'.'00300'.'000000000030000', substr($dec[9], 3));
        $this->assertSame('999', substr($dec[48], 0, 3));

        $a1 = explode("\r\n", rtrim($files['ANXEMP_1_26_1'], "\r\n"));
        $this->assertCount(4, $a1);                                            // E1, 2 × L1, T1
        foreach ($a1 as $l) {
            $this->assertSame(EmployerDeclarationService::ANNEX_RECORD_LENGTH, strlen($l));
        }
        $this->assertSame('E11234567AM0002026An10000002', substr($a1[0], 0, 28));
        $this->assertSame('L1', substr($a1[1], 0, 2));
        $this->assertSame('2'.str_pad('01234567', 13), substr($a1[1], 24, 14));   // CIN
        $this->assertSame('T1', substr($a1[3], 0, 2));

        $a2 = explode("\r\n", rtrim($files['ANXEMP_2_26_1'], "\r\n"));
        $this->assertSame('1'.str_pad('7654321BM000', 13), substr($a2[1], 24, 14));  // matricule fiscal
        $this->assertSame('1', substr($a2[1], 238, 1));                         // type: honoraires
        $this->assertSame('000000001000000', substr($a2[1], 239, 15));          // gross in millimes

        $this->api()->get('/api/v1/employer-declaration/2026/files')->assertOk();
        $this->api()->get("/api/v1/employer-declaration/2026/certificates/{$this->ali->id}")->assertOk();
        $other = Employee::create(['code' => 'E9', 'first_name' => 'Nouveau', 'base_salary' => 1000]);
        $this->api()->get("/api/v1/employer-declaration/2026/certificates/{$other->id}")->assertNotFound();
    }
}
