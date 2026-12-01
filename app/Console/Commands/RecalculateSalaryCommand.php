<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Salary;
use App\Services\SalaryBreakdownService;
use App\Services\SalaryCalculationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecalculateSalaryCommand extends Command
{
    protected $signature = 'payroll:recalculate-salary
                            {--employee= : Employee database id}
                            {--month= : Payroll month (1-12)}
                            {--year= : Payroll year}
                            {--expect-allowance-removal= : Require this allowance reduction before applying}
                            {--apply : Recalculate the salary (default is a dry run)}';

    protected $description = 'Recalculate one unpaid salary from current payroll inputs';

    public function handle(
        SalaryBreakdownService $breakdownService,
        SalaryCalculationService $salaryService
    ): int {
        $employeeId = filter_var($this->option('employee'), FILTER_VALIDATE_INT);
        $month = filter_var($this->option('month'), FILTER_VALIDATE_INT);
        $year = filter_var($this->option('year'), FILTER_VALIDATE_INT);
        $expectedAllowanceRemoval = $this->option('expect-allowance-removal');

        if ($employeeId === false || $employeeId < 1
            || $month === false || $month < 1 || $month > 12
            || $year === false || $year < 2020) {
            $this->error('Provide valid --employee, --month (1-12), and --year (2020 or later).');
            return self::INVALID;
        }

        if ($expectedAllowanceRemoval !== null
            && (!is_numeric($expectedAllowanceRemoval) || (float) $expectedAllowanceRemoval < 0)) {
            $this->error('--expect-allowance-removal must be a non-negative number.');
            return self::INVALID;
        }

        $salary = Salary::with(['employee', 'components'])
            ->where('employee_id', $employeeId)
            ->where('month', $month)
            ->where('year', $year)
            ->first();

        if (!$salary) {
            $this->error("No salary found for employee {$employeeId} in {$month}/{$year}.");
            return self::FAILURE;
        }

        if (!$salary->employee) {
            $this->error("Employee {$employeeId} was not found for salary {$salary->id}.");
            return self::FAILURE;
        }

        if (!in_array($salary->status, ['draft', 'pending_approval', 'approved'], true)
            || $salary->payment_date !== null) {
            $this->error('Only an unpaid draft, pending, or approved salary can be recalculated by this command.');
            return self::FAILURE;
        }

        $employeeSnapshot = clone $salary->employee;
        $employeeSnapshot->base_salary = $salary->base_salary;
        $breakdown = $breakdownService->build($employeeSnapshot, $month, $year);
        $totals = $breakdownService->reconcile($breakdown);
        $allowanceRemoval = round(
            (float) $salary->total_allowances - (float) $breakdown['additions']['allowances'],
            2
        );

        $this->table(
            ['Employee', 'Period', 'Status', 'Allowances saved -> current', 'Deductions saved -> current', 'Net saved -> current'],
            [[
                $salary->employee->name,
                sprintf('%04d-%02d', $year, $month),
                $salary->status,
                number_format((float) $salary->total_allowances, 2).' -> '.number_format((float) $breakdown['additions']['allowances'], 2),
                number_format((float) $salary->total_deductions, 2).' -> '.number_format((float) $totals['total_deductions'], 2),
                number_format((float) $salary->net_salary, 2).' -> '.number_format((float) $totals['net_salary'], 2),
            ]]
        );

        if ($expectedAllowanceRemoval !== null
            && abs($allowanceRemoval - (float) $expectedAllowanceRemoval) > 0.01) {
            $this->error(sprintf(
                'Expected allowance reduction %s, but current data produces %s. Nothing was changed.',
                number_format((float) $expectedAllowanceRemoval, 2),
                number_format($allowanceRemoval, 2)
            ));
            return self::FAILURE;
        }

        if (!$this->option('apply')) {
            $this->comment('Dry run. No data was changed. Pass --apply to recalculate this salary.');
            return self::SUCCESS;
        }

        if (!$this->confirm('Recalculate this salary and save it as a draft?', false)) {
            $this->line('Aborted. No data was changed.');
            return self::SUCCESS;
        }

        try {
            $salary = DB::transaction(function () use (
                $salary,
                $month,
                $year,
                $expectedAllowanceRemoval,
                $breakdownService,
                $salaryService
            ) {
                $lockedSalary = Salary::with(['employee', 'components'])
                    ->whereKey($salary->id)
                    ->lockForUpdate()
                    ->first();

                if (!$lockedSalary) {
                    throw new \InvalidArgumentException('Salary no longer exists.');
                }

                if (!in_array($lockedSalary->status, ['draft', 'pending_approval', 'approved'], true)
                    || $lockedSalary->payment_date !== null) {
                    throw new \InvalidArgumentException('Salary is no longer eligible for unpaid recalculation.');
                }

                $employeeSnapshot = clone $lockedSalary->employee;
                $employeeSnapshot->base_salary = $lockedSalary->base_salary;
                $currentBreakdown = $breakdownService->build($employeeSnapshot, $month, $year);
                $allowanceRemoval = round(
                    (float) $lockedSalary->total_allowances - (float) $currentBreakdown['additions']['allowances'],
                    2
                );

                if ($expectedAllowanceRemoval !== null
                    && abs($allowanceRemoval - (float) $expectedAllowanceRemoval) > 0.01) {
                    throw new \InvalidArgumentException(sprintf(
                        'Expected allowance reduction %s, but current data produces %s.',
                        number_format((float) $expectedAllowanceRemoval, 2),
                        number_format($allowanceRemoval, 2)
                    ));
                }

                $trackedFields = [
                    'base_salary', 'gross_salary', 'total_incentives', 'total_allowances',
                    'total_commissions', 'total_deductions', 'total_advances', 'total_violations',
                    'total_points_credit', 'total_points_debit', 'net_salary', 'status',
                    'approved_by_id', 'approval_notes',
                ];
                $oldValues = $lockedSalary->only($trackedFields);
                $oldValues['components'] = $lockedSalary->components->toArray();
                $updated = $salaryService->recalculateUnpaidSalary($lockedSalary);
                $newValues = $updated->only($trackedFields);
                $newValues['components'] = $updated->components->toArray();

                ActivityLog::create([
                    'action' => 'salary_recalculated',
                    'description' => "إعادة احتساب راتب {$updated->employee->name} عن {$updated->month}/{$updated->year} من سطر الأوامر",
                    'model_type' => Salary::class,
                    'model_id' => $updated->id,
                    'old_values' => $oldValues,
                    'new_values' => $newValues,
                ]);

                return $updated;
            });
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage() . ' Nothing was changed.');
            return self::FAILURE;
        }

        $this->info(sprintf(
            'Salary %d recalculated as draft. New net salary: %s.',
            $salary->id,
            number_format((float) $salary->net_salary, 2)
        ));

        return self::SUCCESS;
    }
}
