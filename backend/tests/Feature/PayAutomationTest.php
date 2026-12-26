<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\PayrollItem;
use App\Models\Payslip;
use App\Models\SalaryGrid;
use App\Models\User;
use App\Services\HrService;
use App\Services\PayAutomationService;
use App\Services\PayrollService;
use App\Services\TunisianPayrollTax;
use App\Support\AccountMap;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Automatic bonuses, raises with back pay, advances over several months, tax details, leave and payroll documents. */
class PayAutomationTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Employee $emp;

    protected function setUp(): void
    {
        parent::setUp();
        AccountMap::flush();
        \App\Models\FeatureFlag::flush();
        Carbon::setTestNow('2026-05-10 09:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->emp = Employee::create(['code' => 'E-1', 'first_name' => 'Sami', 'base_salary' => 1000, 'hire_date' => '2025-01-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(string $method, string $url, array $data = [])
    {
        return $this->actingAs($this->manager, 'api')->json($method, "/api/v1/{$url}", $data);
    }

    private function slip(string $month): Payslip
    {
        return PayrollService::createRun($month, $this->manager)->payslips()->with('lines', 'run')->where('employee_id', $this->emp->id)->first();
    }

    private function approved(string $month): Payslip
    {
        $s = $this->slip($month);
        PayrollService::approveRun($s->run, $this->manager);

        return $s->refresh();
    }

    public function test_repeating_bonuses_come_by_themselves_in_their_months(): void
    {
        $transport = PayrollItem::where('code', 'TRANSPORT')->first();
        $year13 = PayrollItem::where('code', 'TREIZIEME')->first();
        $this->api('POST', 'payroll/employee-items', ['employees' => [$this->emp->id], 'item' => $transport->id, 'value' => 60, 'end_date' => '2026-06-30'])->assertCreated();
        $id = $this->api('POST', 'payroll/employee-items', ['employees' => [$this->emp->id], 'item' => $year13->id, 'value' => 100, 'months' => [6]])->assertCreated()->json('0.id');

        $this->assertEqualsWithDelta(1060, (float) $this->slip('2026-05-01')->gross_pay, 0.001);
        $june = $this->slip('2026-06-01');
        $this->assertEqualsWithDelta(2060, (float) $june->gross_pay, 0.001);
        $this->assertEqualsWithDelta(1000, (float) $this->slip('2026-07-01')->gross_pay, 0.001);

        // The 13th month is taxed once: the year with it, minus the year without it.
        $c = $june->social_detail;
        $rate = array_sum(array_column($c, 'employee_rate')) / 100;
        $year = TunisianPayrollTax::annual(1060 * (1 - $rate) * 12, false, 0)['irpp'];
        $with = TunisianPayrollTax::annual(1060 * (1 - $rate) * 12 + 1000 * (1 - $rate), false, 0)['irpp'];
        $this->assertEqualsWithDelta($year / 12 + $with - $year, (float) $june->irpp, 0.002);

        // Removing it brings the draft up to date; approved months do not move.
        $this->api('DELETE', "payroll/employee-items/{$id}")->assertNoContent();
        $this->api('GET', "payroll/runs/{$june->payroll_run_id}")->assertOk();
        $this->assertEqualsWithDelta(1060, (float) $june->refresh()->gross_pay, 0.001);
        $this->api('POST', 'payroll/employee-items', ['employees' => [$this->emp->id], 'item' => $transport->id, 'value' => 0])->assertUnprocessable();
    }

    public function test_a_raise_that_reaches_back_gives_back_pay_once(): void
    {
        $this->approved('2026-02-01');
        $this->approved('2026-03-01');
        $this->approved('2026-04-01');
        Carbon::setTestNow('2026-05-11 09:00:00');
        // From 16 March: March owes 16 days of 31, April all of it.
        $this->api('PATCH', "employees/{$this->emp->id}", ['base_salary' => 1100, 'salary_from' => '2026-03-16'])->assertOk()->assertJsonPath('base_salary', '1100.000');
        $march = round(100 * 16 / 31, 3);

        $rows = $this->api('GET', 'payroll/back-pay')->assertOk()->json();
        $this->assertSame(['2026-03', '2026-04'], array_column($rows, 'month'));
        $may = $this->slip('2026-05-01');
        $this->assertEqualsWithDelta(1100, (float) $may->base_salary, 0.001);
        $this->assertEqualsWithDelta($march + 100, (float) $may->lines->where('kind', 'backpay')->sum('amount'), 0.002);
        PayrollService::approveRun($may->run, $this->manager);

        $this->assertSame([], $this->api('GET', 'payroll/back-pay')->json());
        $this->assertCount(0, $this->slip('2026-06-01')->lines);
    }

    public function test_back_pay_follows_percentages_and_a_second_raise_only_adds_the_rest(): void
    {
        $item = PayrollItem::where('code', 'ANCIENNETE')->first();
        $this->api('POST', 'payroll/employee-items', ['employees' => [$this->emp->id], 'item' => $item->id, 'value' => 10])->assertCreated();
        $this->approved('2026-04-01');
        Carbon::setTestNow('2026-05-11 09:00:00');
        $this->api('POST', 'payroll/raise', ['percent' => 5, 'from' => '2026-04-01'])->assertOk()->assertJsonPath('changed', 1);
        // 50 of salary and 10 % of it.
        $this->assertEqualsWithDelta(55, (float) $this->slip('2026-05-01')->lines->where('kind', 'backpay')->sum('amount'), 0.002);
        $this->assertEqualsWithDelta(1050, (float) $this->emp->refresh()->base_salary, 0.001);
        // Another one for April while May is still a draft: the draft follows.
        $this->api('POST', 'payroll/raise', ['amount' => 50, 'from' => '2026-04-01'])->assertOk();
        $run = Payslip::latest('id')->first()->run;
        PayrollService::syncTime($run);
        $may = $run->payslips()->with('lines')->first();
        $this->assertEqualsWithDelta(1100, (float) $may->base_salary, 0.001);
        $this->assertEqualsWithDelta(110, (float) $may->lines->where('kind', 'backpay')->sum('amount'), 0.002);
        $this->api('POST', 'payroll/raise', ['from' => '2026-04-01'])->assertUnprocessable();
    }

    public function test_a_raised_grid_cell_raises_its_employees(): void
    {
        $grid = SalaryGrid::create(['convention' => 'Commerce', 'category' => '3', 'echelon' => 1, 'base_salary' => 1000]);
        $this->emp->update(['salary_grid_id' => $grid->id]);
        $this->approved('2026-04-01');
        Carbon::setTestNow('2026-05-11 09:00:00');
        $this->api('PATCH', "payroll/grids/{$grid->id}", ['convention' => 'Commerce', 'category' => '3', 'echelon' => 1, 'base_salary' => 1070, 'apply_from' => '2026-04-01'])->assertOk();
        $this->assertEqualsWithDelta(70, (float) $this->slip('2026-05-01')->lines->where('kind', 'backpay')->sum('amount'), 0.002);
    }

    public function test_an_acompte_is_recovered_at_once_and_an_advance_by_one_tenth(): void
    {
        $this->api('POST', 'advances', ['employee_id' => $this->emp->id, 'amount' => 250, 'kind' => 'avance', 'monthly_amount' => 150])->assertUnprocessable();
        foreach ([['amount' => 200, 'kind' => 'acompte'], ['amount' => 250, 'kind' => 'avance'], ['amount' => 90, 'kind' => 'avance']] as $a) {
            $id = $this->api('POST', 'advances', $a + ['employee_id' => $this->emp->id])->assertCreated()->json('id');
            $this->api('POST', "advances/{$id}/pay")->assertOk();
        }
        $may = $this->approved('2026-05-01');
        $this->assertEqualsWithDelta(300, (float) $may->advance_recovered, 0.001);   // 200 + one tenth of 1000 for both advances
        $rows = collect($this->api('GET', 'advances')->json('results'))->keyBy('amount');
        $this->assertSame('recovered', $rows['200.000']['status']);
        $this->assertSame('150.000', $rows['250.000']['remaining']);
        $this->assertSame(2, $rows['250.000']['months_left']);
        $this->assertSame('100.000', $rows['250.000']['recoveries'][0]['amount']);

        // Paid after the payroll was opened: added on request, once.
        $june = $this->slip('2026-06-01');
        $a = EmployeeAdvance::create(['number' => 'ADV-X', 'employee_id' => $this->emp->id, 'amount' => 40, 'request_date' => '2026-06-02', 'status' => 'paid', 'created_by' => $this->manager->id]);
        $this->api('POST', "payroll/payslips/{$june->id}/advances")->assertOk()->assertJsonPath('added', 1);
        $this->api('POST', "payroll/payslips/{$june->id}/advances")->assertOk()->assertJsonPath('added', 0);
        $this->assertEqualsWithDelta(140, (float) $june->refresh()->advance_recovered, 0.001);
    }

    public function test_tax_is_shown_step_by_step_and_for_the_year(): void
    {
        $month = $this->api('GET', 'payroll/taxes?from=2026-05-01&to=2026-05-31')->assertOk()->assertJsonPath('estimated', true)->json();
        $slip = $this->approved('2026-05-01');
        $this->assertEqualsWithDelta((float) $slip->irpp, $month['rows'][0]['irpp'], 0.001);   // the estimate is the payslip to come
        $this->assertEqualsWithDelta((float) $slip->net_pay, $month['rows'][0]['net'], 0.001);

        $d = $this->api('GET', "payroll/taxes/{$this->emp->id}?month=2026-05")->assertOk()->assertJsonPath('estimated', false)->assertJsonPath('changed', false)->json();
        $this->assertEqualsWithDelta((float) $slip->irpp, array_sum(array_column($d['steps']['year']['brackets'], 'tax')) / 12, 0.002);
        $this->assertEqualsWithDelta((float) $slip->cnss_employee, array_sum(array_column($d['detail'], 'employee')), 0.002);

        $year = $this->api('GET', 'payroll/taxes?from=2026-01-01&to=2026-12-31')->assertOk()->json();
        $row = $year['rows'][0];
        $this->assertSame(1, $row['months']);
        $this->assertEqualsWithDelta($row['tax_due'] - $row['irpp'] - $row['css'], $row['difference'], 0.002);
        $this->assertEqualsWithDelta($slip->cnss_employee + $slip->cnss_employer, $year['to_pay']['cnss'], 0.002);
    }

    public function test_leave_of_the_staff(): void
    {
        $l = HrService::requestLeave($this->emp, 'annual', '2026-05-07', '2026-05-12', '');
        $this->api('GET', "hr/leave/{$l->id}/slip")->assertUnprocessable();
        $this->assertEqualsWithDelta((float) $l->days, $this->api('GET', 'hr/leave/overview')->json('rows.0.pending'), 0.001);
        HrService::decideLeave($l, true, $this->manager);
        $r = $this->api('GET', 'hr/leave/overview?as_of=2026-05-10')->assertOk()->assertJsonPath('rows.0.away_until', '2026-05-12')->json('rows.0');
        $this->assertEqualsWithDelta($r['accrued'] - (float) $l->days, $r['remaining'], 0.001);
        $this->assertEqualsWithDelta($r['remaining'] * 1000 / 26, $r['value'], 0.002);
        $this->assertStringStartsWith('%PDF', $this->api('GET', "hr/leave/{$l->id}/slip")->assertOk()->getContent());
        $this->assertStringStartsWith('%PDF', $this->api('GET', 'hr/leave/overview?export=pdf')->assertOk()->getContent());
    }

    public function test_payroll_documents_are_for_managers(): void
    {
        $this->api('GET', "employees/{$this->emp->id}/pay-record/2026")->assertNotFound();
        $s = $this->approved('2026-05-01');
        $urls = ["payroll/payslips/{$s->id}/pdf", "payroll/runs/{$s->payroll_run_id}/payslips", 'payroll/journal?from=2026-05-01&to=2026-05-31&export=pdf', "employees/{$this->emp->id}/pay-record/2026"];
        foreach ($urls as $u) {
            $this->assertStringStartsWith('%PDF', $this->api('GET', $u)->assertOk()->getContent(), $u);
        }
        $this->emp->update(['first_name' => '=SUM(A1)']);
        $csv = $this->api('GET', 'payroll/journal?from=2026-01-01&to=2026-12-31&export=csv')->assertOk()->getContent();
        $this->assertStringContainsString("'=SUM(A1)", $csv);
        $this->assertStringContainsString('1000,000', $csv);

        $worker = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        foreach ([...$urls, 'payroll/taxes?from=2026-05-01&to=2026-05-31', 'payroll/employee-items', 'hr/leave/overview'] as $u) {
            $this->actingAs($worker, 'api')->getJson("/api/v1/{$u}")->assertForbidden();
        }
    }
}
