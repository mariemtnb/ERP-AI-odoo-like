<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Employee;
use App\Models\EmployeeSalaryChange;
use App\Models\SalaryGrid;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Convention collective salary grids: placing an employee on a grid cell
 * (on hiring or by hand) sets the base salary; seniority steps move them to
 * the next échelon once the cell's years are served.
 */
class SalaryGridService
{
    /** Place an employee on a grid cell; the base salary becomes the cell's. */
    public static function assign(Employee $employee, SalaryGrid $grid, string $date, string $reason, ?User $user): Employee
    {
        if (! in_array($reason, EmployeeSalaryChange::REASONS, true)) {
            throw new InvalidTransition("Unknown reason: {$reason}.");
        }

        return DB::transaction(function () use ($employee, $grid, $date, $reason, $user) {
            EmployeeSalaryChange::create([
                'employee_id' => $employee->id,
                'effective_date' => $date,
                'old_salary' => (float) $employee->base_salary,
                'new_salary' => (float) $grid->base_salary,
                'old_grid_id' => $employee->salary_grid_id,
                'new_grid_id' => $grid->id,
                'reason' => $reason,
                'created_by' => $user?->id,
            ]);
            $employee->update([
                'salary_grid_id' => $grid->id,
                'grid_step_since' => $date,
                'base_salary' => $grid->base_salary,
            ]);

            return $employee->refresh();
        });
    }

    /**
     * The convention raised a grid cell: give the new salary to everyone on it
     * from that date. Months already paid give rise to back pay.
     */
    public static function applyRaise(SalaryGrid $grid, string $from, ?User $user): int
    {
        return Employee::where('salary_grid_id', $grid->id)->where('is_active', true)->get()
            ->each(fn ($e) => PayAutomationService::changeSalary($e, (float) $grid->base_salary, $from, $user))->count();
    }

    /** The date an employee reaches the next échelon, or null if none. */
    public static function nextStepDate(Employee $employee): ?Carbon
    {
        $grid = $employee->salaryGrid;
        if (! $grid || ! $grid->step_years || ! $employee->grid_step_since || ! $grid->next()) {
            return null;
        }

        return Carbon::parse($employee->grid_step_since)->addMonths((int) round($grid->step_years * 12));
    }

    /**
     * Active employees whose next échelon is due by a date.
     *
     * @return list<array{employee: array, from: array, to: array, due_date: string}>
     */
    public static function stepsDue(?string $asOf = null): array
    {
        $at = Carbon::parse($asOf ?? now()->toDateString());
        $out = [];
        foreach (Employee::with('salaryGrid')->where('is_active', true)->whereNotNull('salary_grid_id')->get() as $e) {
            $due = self::nextStepDate($e);
            if ($due && $due->lte($at)) {
                $out[] = [
                    'employee' => ['id' => $e->id, 'code' => $e->code, 'full_name' => $e->fullName()],
                    'from' => $e->salaryGrid->toApi(),
                    'to' => $e->salaryGrid->next()->toApi(),
                    'due_date' => $due->toDateString(),
                ];
            }
        }

        return $out;
    }

    /** Move an employee to their next échelon, effective on the due date. */
    public static function applyStep(Employee $employee, ?User $user): Employee
    {
        $due = self::nextStepDate($employee);
        if (! $due || $due->gt(Carbon::parse(now()->toDateString()))) {
            throw new InvalidTransition('No échelon step is due for this employee.');
        }

        return self::assign($employee, $employee->salaryGrid->next(), $due->toDateString(), 'step', $user);
    }
}
