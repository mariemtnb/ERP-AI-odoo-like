<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollSetting;
use App\Models\PublicHoliday;
use App\Models\SalaryGrid;
use App\Models\User;
use App\Services\FiscalCalendarService;
use App\Services\HolidayService;
use App\Services\PayrollService;
use App\Support\AccountMap;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Labour law: public holidays, monthly leave accrual on the payslip, overtime,
 * convention collective grids with seniority steps, and the attestations.
 */
class LabourLawTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();
        AccountMap::flush();
        \App\Models\FeatureFlag::flush();
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->employeeUser = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
    }

    public function test_fixed_holidays_repeat_islamic_ones_are_typed_and_deadlines_move(): void
    {
        $days = HolidayService::forYear(2027);
        $this->assertArrayHasKey('2027-12-17', $days);   // fête de la révolution
        $this->assertArrayNotHasKey('2027-01-14', $days);  // replaced by 17 December
        $this->assertTrue(HolidayService::islamicMissing(2027));

        $this->actingAs($this->employeeUser, 'api')->postJson('/api/v1/hr/holidays', [
            'date' => '2027-03-10', 'name' => 'Aïd el-Fitr', 'kind' => 'islamic',
        ])->assertForbidden();
        $this->actingAs($this->manager, 'api')->postJson('/api/v1/hr/holidays', [
            'date' => '2027-03-10', 'name' => 'Aïd el-Fitr', 'kind' => 'islamic', 'recurring' => true, 'paid' => true,
        ])->assertCreated()->assertJsonPath('recurring', false);  // Islamic dates never repeat

        $res = $this->actingAs($this->employeeUser, 'api')->getJson('/api/v1/hr/holidays?year=2027')->assertOk();
        $this->assertFalse($res->json('islamic_missing'));
        $this->assertContains('2027-03-10', array_column($res->json('days'), 'date'));
        $this->assertFalse(HolidayService::isHoliday('2028-03-10'));

        // Friday 1 May 2026 is Fête du travail: the deadline moves to Monday 4.
        $this->assertSame('2026-05-04', FiscalCalendarService::workingDay(Carbon::parse('2026-05-01'))->toDateString());
    }

    public function test_payslip_shows_the_leave_balance_and_overtime_uses_the_weekly_regime(): void
    {
        $emp = Employee::create([
            'code' => 'E-1', 'first_name' => 'Sami', 'base_salary' => 1040, 'hire_date' => '2026-01-01',
        ]);
        \App\Services\HrService::decideLeave(
            \App\Services\HrService::requestLeave($emp, 'annual', '2026-07-06', '2026-07-08', ''), true, $this->manager);

        $run = PayrollService::createRun('2026-08-01', $this->manager);
        $slip = $run->payslips()->first();
        $this->assertEquals(8.0, (float) $slip->leave_accrued);  // 8 months × 1 day
        $this->assertEquals(3.0, (float) $slip->leave_taken);
        $this->assertEquals(5.0, (float) $slip->leave_balance);

        // 48 h a week → 208 h a month → 5 TND an hour; 10 h at +75 % = 87,500.
        $res = $this->actingAs($this->manager, 'api')
            ->postJson("/api/v1/payroll/payslips/{$slip->id}/overtime", ['hours' => 10, 'rate' => 'ot75'])
            ->assertOk();
        $this->assertSame('87.500', $res->json('lines.0.amount'));
        $this->assertSame('overtime', $res->json('lines.0.kind'));
        $this->assertEquals(1127.5, (float) $res->json('gross_pay'));

        // 40 h regime: 173,33 h a month.
        PayrollSetting::current()->update(['weekly_hours' => 40]);
        $res = $this->actingAs($this->manager, 'api')
            ->postJson("/api/v1/payroll/payslips/{$slip->id}/overtime", ['hours' => 4, 'rate' => 'ot25'])
            ->assertOk();
        $this->assertSame(number_format(round(4 * 1040 / 173.33 * 1.25, 3), 3, '.', ''), $res->json('lines.1.amount'));

        $this->actingAs($this->manager, 'api')
            ->postJson("/api/v1/payroll/payslips/{$slip->id}/overtime", ['hours' => 1, 'rate' => 'nope'])
            ->assertStatus(422);
    }

    public function test_hiring_on_a_grid_sets_the_salary_and_seniority_steps_fall_due(): void
    {
        $this->actingAs($this->employeeUser, 'api')->postJson('/api/v1/payroll/grids', [])->assertForbidden();
        $g1 = $this->actingAs($this->manager, 'api')->postJson('/api/v1/payroll/grids', [
            'convention' => 'Commerce', 'category' => 'B', 'echelon' => 1, 'base_salary' => 900, 'step_years' => 2,
        ])->assertCreated()->json();
        $this->actingAs($this->manager, 'api')->postJson('/api/v1/payroll/grids', [
            'convention' => 'Commerce', 'category' => 'B', 'echelon' => 2, 'base_salary' => 950, 'step_years' => 2,
        ])->assertCreated();
        $this->actingAs($this->manager, 'api')->postJson('/api/v1/payroll/grids', [
            'convention' => 'Commerce', 'category' => 'B', 'echelon' => 2, 'base_salary' => 1, 'step_years' => 2,
        ])->assertStatus(422);  // same cell twice

        $emp = $this->actingAs($this->manager, 'api')->postJson('/api/v1/employees', [
            'first_name' => 'Rim', 'base_salary' => 0, 'hire_date' => '2024-01-01', 'salary_grid_id' => $g1['id'],
        ])->assertCreated();
        $this->assertSame('900.000', $emp->json('base_salary'));
        $id = $emp->json('id');

        $due = $this->actingAs($this->manager, 'api')->getJson('/api/v1/payroll/steps-due?as_of=2026-06-30')->assertOk()->json();
        $this->assertCount(1, $due);
        $this->assertSame('2026-01-01', $due[0]['due_date']);
        $this->assertSame(2, $due[0]['to']['echelon']);
        $this->assertCount(0, $this->actingAs($this->manager, 'api')->getJson('/api/v1/payroll/steps-due?as_of=2025-12-31')->json());

        $this->actingAs($this->manager, 'api')->postJson("/api/v1/employees/{$id}/step")->assertOk()
            ->assertJsonPath('base_salary', '950.000')->assertJsonPath('grid_step_since', '2026-01-01');
        // Last échelon: nothing more is due.
        $this->actingAs($this->manager, 'api')->postJson("/api/v1/employees/{$id}/step")->assertStatus(422);

        $history = $this->actingAs($this->manager, 'api')->getJson("/api/v1/employees/{$id}/salary-history")->json();
        $this->assertSame(['step', 'hire'], array_column($history, 'reason'));

        $this->actingAs($this->manager, 'api')->deleteJson("/api/v1/payroll/grids/{$g1['id']}")->assertNoContent();
        $g2 = SalaryGrid::where('echelon', 2)->first();
        $this->actingAs($this->manager, 'api')->deleteJson("/api/v1/payroll/grids/{$g2->id}")->assertStatus(409);
    }

    public function test_work_and_salary_attestations(): void
    {
        $emp = Employee::create([
            'code' => 'E-9', 'first_name' => 'Ines', 'last_name' => 'Kefi', 'job_title' => 'Comptable',
            'base_salary' => 1200, 'hire_date' => '2025-03-01', 'cin' => '01234567',
        ]);

        $this->actingAs($this->employeeUser, 'api')->get("/api/v1/employees/{$emp->id}/attestation-travail")->assertForbidden();
        $noDate = Employee::create(['code' => 'E-8', 'first_name' => 'Nour', 'base_salary' => 900]);
        $this->actingAs($this->manager, 'api')->getJson("/api/v1/employees/{$noDate->id}/attestation-travail")
            ->assertStatus(422)->assertJsonPath('code', 'no_hire_date');
        $this->actingAs($this->manager, 'api')->get("/api/v1/employees/{$emp->id}/attestation-travail?signatory=Le+g%C3%A9rant")
            ->assertOk()->assertHeader('content-type', 'application/pdf');

        $this->actingAs($this->manager, 'api')->getJson("/api/v1/employees/{$emp->id}/attestation-salaire")
            ->assertNotFound()->assertJsonPath('code', 'no_payslip');

        $run = PayrollService::createRun('2026-11-01', $this->manager);
        PayrollService::approveRun($run, $this->manager, '2026-11-30');
        $this->actingAs($this->manager, 'api')->get("/api/v1/employees/{$emp->id}/attestation-salaire?months=3")
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_holidays_listing_keeps_recurring_rows_and_the_years_dated_ones(): void
    {
        PublicHoliday::create(['date' => '2026-05-27', 'name' => 'Aïd el-Idha', 'kind' => 'islamic', 'paid' => true]);
        $rows = $this->actingAs($this->manager, 'api')->getJson('/api/v1/hr/holidays?year=2027')->json('rows');
        $this->assertNotContains('Aïd el-Idha', array_column($rows, 'name'));
        $this->assertContains('Fête du travail', array_column($rows, 'name'));
    }
}
