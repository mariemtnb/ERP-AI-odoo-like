<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\PayrollItem;
use App\Models\PayrollSetting;
use App\Models\SocialScheme;
use App\Models\User;
use App\Services\HrService;
use App\Services\PayrollDeclarationService;
use App\Services\PayrollService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Overtime, lateness and absences on the payslip, CNSS / CNRPS / no cover, and pay items. */
class WorkTimeTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Employee $emp;

    protected function setUp(): void
    {
        parent::setUp();
        AccountMap::flush();
        \App\Models\FeatureFlag::flush();
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        // 1040 → 5 an hour (208 h), 40 a day (26 days).
        $this->emp = Employee::create(['code' => 'E-1', 'first_name' => 'Sami', 'base_salary' => 1040, 'hire_date' => '2025-01-01']);
    }

    private function entry(array $d, int $status = 201)
    {
        return $this->actingAs($this->manager, 'api')->postJson('/api/v1/payroll/time', $d + ['employee' => $this->emp->id])->assertStatus($status);
    }

    private function slip(string $month = '2026-02-01')
    {
        return PayrollService::createRun($month, $this->manager)->payslips()->with('lines')->where('employee_id', $this->emp->id)->first();
    }

    public function test_overtime_lateness_and_absences_change_the_gross_and_the_cnss(): void
    {
        $this->entry(['kind' => 'overtime', 'work_date' => '2026-02-03', 'hours' => 4])->assertJsonPath('rate_code', 'ot75');       // weekday, 48 h regime
        $this->entry(['kind' => 'overtime', 'work_date' => '2026-02-08', 'hours' => 2])->assertJsonPath('rate_code', 'holiday');    // Sunday
        $this->entry(['kind' => 'late', 'work_date' => '2026-02-04', 'hours' => 1.5]);
        $this->entry(['kind' => 'late', 'work_date' => '2026-02-05', 'hours' => 3, 'justified' => true]);                            // excused: paid
        // Friday to Monday: Friday, Saturday, Monday are working days.
        $this->entry(['kind' => 'absence', 'work_date' => '2026-02-13', 'end_date' => '2026-02-16', 'absence_type' => 'unjustified', 'justified' => true])
            ->assertJsonPath('days', 3)->assertJsonPath('justified', false);
        $this->entry(['kind' => 'absence', 'work_date' => '2026-02-18', 'absence_type' => 'family', 'justified' => true]);           // paid

        $s = $this->slip();
        // + 4×5×1.75 = 35, + 2×5×2 = 20, − 1.5×5 = 7.5, − 3×40 = 120
        $this->assertEqualsWithDelta(55, (float) $s->earnings_total, 0.001);
        $this->assertEqualsWithDelta(127.5, (float) $s->absence_total, 0.001);
        $this->assertEqualsWithDelta(967.5, (float) $s->gross_pay, 0.001);
        $this->assertEqualsWithDelta(967.5 * 0.0968, (float) $s->cnss_employee, 0.002);
        $this->assertCount(4, $s->lines);
    }

    public function test_an_unjustified_family_absence_is_not_paid_and_a_draft_follows_changes(): void
    {
        $run = PayrollService::createRun('2026-02-01', $this->manager);
        $id = $this->entry(['kind' => 'absence', 'work_date' => '2026-02-18', 'absence_type' => 'family'])->json('id');
        $url = "/api/v1/payroll/runs/{$run->id}";
        $get = fn () => $this->getJson($url)->assertOk()->json('payslips.0');
        $this->assertEqualsWithDelta(1000.000, (float) $get()['gross_pay'], 0.001);
        $line = $get()['lines'][0];
        $this->assertTrue($line['auto']);
        $this->deleteJson("/api/v1/payroll/lines/{$line['id']}")->assertStatus(422);   // changed at its source only
        $this->assertSame($line['id'], $get()['lines'][0]['id']);                      // reading does not rewrite the lines
        $this->patchJson("/api/v1/payroll/time/{$id}", ['employee' => $this->emp->id, 'kind' => 'absence', 'work_date' => '2026-02-18', 'absence_type' => 'family', 'justified' => true])->assertOk();
        $this->assertEqualsWithDelta(1040.000, (float) $get()['gross_pay'], 0.001);

        PayrollService::approveRun($run->refresh(), $this->manager);
        $this->deleteJson("/api/v1/payroll/time/{$id}")->assertStatus(422);            // month closed
        $this->entry(['kind' => 'late', 'work_date' => '2026-02-20', 'hours' => 1], 422);
        $this->entry(['kind' => 'late', 'work_date' => '2026-03-02', 'hours' => 1]);
    }

    public function test_approved_unpaid_leave_is_deducted_once(): void
    {
        HrService::decideLeave(HrService::requestLeave($this->emp, 'unpaid', '2026-02-09', '2026-02-10', ''), true, $this->manager);
        $this->entry(['kind' => 'absence', 'work_date' => '2026-02-10', 'absence_type' => 'unjustified']);
        $this->entry(['kind' => 'absence', 'work_date' => '2026-02-10', 'absence_type' => 'sick'], 422);   // same day twice
        $this->assertEqualsWithDelta(80, (float) $this->slip()->absence_total, 0.001);
    }

    public function test_a_whole_month_absent_never_goes_below_zero_and_an_absence_is_split_by_month(): void
    {
        $this->entry(['kind' => 'absence', 'work_date' => '2026-06-29', 'end_date' => '2026-07-31', 'absence_type' => 'sick', 'justified' => true]);
        $this->assertEqualsWithDelta(80, (float) $this->slip('2026-06-01')->absence_total, 0.001);      // 29 and 30 June
        $july = $this->slip('2026-07-01');
        $this->assertEqualsWithDelta(0, (float) $july->gross_pay, 0.001);
        $this->assertEqualsWithDelta(0, (float) $july->net_pay, 0.001);
    }

    public function test_cnrps_keeps_the_whole_permanent_pay_as_base(): void
    {
        $this->emp->update(['social_fund' => 'cnrps']);
        $this->entry(['kind' => 'absence', 'work_date' => '2026-02-10', 'absence_type' => 'unjustified']);
        $this->entry(['kind' => 'overtime', 'work_date' => '2026-02-11', 'hours' => 8, 'rate_code' => 'ot75']);
        $run = PayrollService::createRun('2026-02-01', $this->manager);
        $s = $run->payslips()->first();
        $this->assertEqualsWithDelta(1070, (float) $s->gross_pay, 0.001);                  // 1040 − 40 + 70
        // Retirement and CNAM on 1040 (law 85-12, art. 10-11), death cover on all pay.
        $this->assertEqualsWithDelta(1040 * 0.1195 + 1070 * 0.01, (float) $s->cnss_employee, 0.002);
        $this->assertEqualsWithDelta(1040 * 0.185, (float) $s->cnss_employer, 0.002);

        PayrollService::approveRun($run, $this->manager);
        $bal = fn ($key) => (float) DB::table('journal_entry_lines')->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', AccountMap::code($key))->sum(DB::raw('credit - debit'));
        $this->assertEqualsWithDelta((float) $s->cnss_employee + (float) $s->cnss_employer, $bal('cnrps_payable'), 0.001);
        $this->assertEqualsWithDelta(0, $bal('cnss_payable'), 0.001);
        $this->assertSame([], PayrollDeclarationService::computeCnss(2026, 1)['rows']);
        foreach (JournalEntry::with('lines')->get() as $e) {
            $this->assertEqualsWithDelta($e->lines->sum('debit'), $e->lines->sum('credit'), 0.0005);
        }
    }

    public function test_no_cover_and_fixed_base_schemes(): void
    {
        $this->emp->update(['social_fund' => 'none']);
        $this->assertEqualsWithDelta(0, (float) $this->slip()->cnss_employee, 0.001);
        $this->emp->update(['social_fund' => 'cnss', 'social_scheme_id' => SocialScheme::where('code', 'cnss_domestic')->value('id')]);
        $s = $this->slip('2026-03-01');
        $this->assertEqualsWithDelta(8.467, (float) $s->cnss_employee, 0.001);    // the amounts printed by the CNSS
        $this->assertEqualsWithDelta(16.933, (float) $s->cnss_employer, 0.001);
        // A scheme of the other fund is ignored: the fund's own default applies.
        $this->emp->update(['social_scheme_id' => SocialScheme::where('code', 'cnrps_general')->value('id')]);
        $this->assertSame('cnss_rsna', $this->emp->toApi()['social_scheme']['code']);
    }

    public function test_performance_bonus_uses_rate_and_score(): void
    {
        $s = $this->slip();
        $item = PayrollItem::where('code', 'RENDEMENT')->first();
        $res = $this->actingAs($this->manager, 'api')->postJson("/api/v1/payroll/payslips/{$s->id}/items", ['item' => $item->id, 'value' => 10, 'score' => 80])->assertOk();
        $this->assertEqualsWithDelta(83.200, (float) $res->json('lines.0.amount'), 0.001);                // 1040 × 10 % × 80 %
        $this->assertEqualsWithDelta(1123.200, (float) $res->json('gross_pay'), 0.001);
        $this->assertTrue($res->json('lines.0.is_bonus'));

        // An item outside the CNSS base raises the gross, not the contribution.
        $x = PayrollItem::create(['code' => 'X', 'name' => 'Remboursement', 'social' => false, 'taxable' => false]);
        $res = $this->postJson("/api/v1/payroll/payslips/{$s->id}/items", ['item' => $x->id, 'value' => 50])->assertOk();
        $this->assertEqualsWithDelta(1173.200, (float) $res->json('gross_pay'), 0.001);
        $this->assertEqualsWithDelta(1123.200, (float) $res->json('social_base'), 0.001);
    }

    public function test_employee_fields_simulator_and_settings(): void
    {
        $api = $this->actingAs($this->manager, 'api');
        $id = SocialScheme::where('code', 'cnrps_general')->value('id');
        $api->patchJson("/api/v1/employees/{$this->emp->id}", ['title' => 'Ing.', 'job_title' => 'Chef de projet', 'qualifications' => 'Diplôme national', 'social_fund' => 'cnrps', 'social_scheme_id' => $id])
            ->assertOk()->assertJsonPath('title', 'Ing.')->assertJsonPath('social_scheme.employee_rate', 12.95);
        $r = $api->postJson('/api/v1/payroll/simulate', ['base_salary' => 2000, 'social_fund' => 'cnss'])->assertOk()->json();
        $this->assertEqualsWithDelta(193.6, $r['cnss_employee'], 0.001);
        $this->assertCount(2, $r['detail']);
        $this->assertGreaterThan($r['gross'], $r['employer_cost']);
        $api->patchJson('/api/v1/payroll/settings', ['monthly_days' => 22])->assertOk()->assertJsonPath('monthly_days', 22);
        $this->assertEquals(22, PayrollSetting::current()->monthly_days);
        // The weekly ceiling of 60 h (art. 93): 13 h above 48 h is flagged.
        foreach (['02', '03', '04', '05'] as $d) {
            $this->entry(['kind' => 'overtime', 'work_date' => "2026-03-{$d}", 'hours' => 3.25]);
        }
        $this->assertTrue($this->getJson('/api/v1/payroll/time/summary?month=2026-03')->assertOk()->json('0.over_weekly_cap'));

        $scheme = SocialScheme::find($id)->toApi();
        $this->patchJson("/api/v1/payroll/schemes/{$id}", ['source' => null, 'to_confirm' => false, 'components' => [['label' => 'Retraite', 'employee_rate' => 10, 'employer_rate' => 15, 'base' => 'permanent']]] + $scheme)
            ->assertOk()->assertJsonPath('employee_rate', 10);

        $clerk = User::create(['email' => 'c@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->actingAs($clerk, 'api')->postJson('/api/v1/payroll/time', ['employee' => $this->emp->id, 'kind' => 'late', 'work_date' => '2026-03-02', 'hours' => 1])->assertForbidden();
    }
}
