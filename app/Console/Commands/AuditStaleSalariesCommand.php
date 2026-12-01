<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\Salary;
use App\Services\SalaryBreakdownService;
use Illuminate\Console\Command;

class AuditStaleSalariesCommand extends Command
{
    protected $signature = 'salaries:audit-stale
                            {--month= : Payroll month (1-12)}
                            {--year= : Payroll year}';

    protected $description = 'Compare saved salaries with the current payroll breakdown without changing data';

    public function handle(SalaryBreakdownService $breakdownService): int
    {
        $month = filter_var($this->option('month'), FILTER_VALIDATE_INT);
        $year = filter_var($this->option('year'), FILTER_VALIDATE_INT);

        if ($month === false || $month < 1 || $month > 12 || $year === false || $year < 2020) {
            $this->error('Provide a valid --month (1-12) and --year (2020 or later).');
            return self::INVALID;
        }

        $salaries = Salary::with('employee')
            ->where('month', $month)
            ->where('year', $year)
            ->orderBy('employee_id')
            ->get();

        if ($salaries->isEmpty()) {
            $this->info("No salaries found for {$month}/{$year}.");
            return self::SUCCESS;
        }

        $rows = [];
        foreach ($salaries as $salary) {
            $employee = $salary->employee ?? Employee::withTrashed()->find($salary->employee_id);
            if (!$employee) {
                $this->warn("Skipping salary {$salary->id}: employee {$salary->employee_id} was not found.");
                continue;
            }

            $employeeSnapshot = clone $employee;
            $employeeSnapshot->base_salary = $salary->base_salary;
            $breakdown = $breakdownService->build($employeeSnapshot, $month, $year);
            $totals = $breakdownService->reconcile($breakdown);
            $current = [
                'base_salary' => $totals['base_salary'],
                'gross_salary' => $totals['gross_salary'],
                'total_incentives' => $breakdown['additions']['incentives'],
                'total_allowances' => $breakdown['additions']['allowances'],
                'total_commissions' => $breakdown['additions']['commissions'],
                'total_deductions' => $totals['total_deductions'],
                'total_advances' => $totals['advances'],
                'total_violations' => $totals['violations'],
                'total_points_credit' => $breakdown['additions']['points_credit'],
                'total_points_debit' => $totals['points_debit'],
                'net_salary' => $totals['net_salary'],
            ];

            $mismatchedFields = [];
            foreach ($current as $field => $amount) {
                if (abs((float) $salary->{$field} - (float) $amount) > 0.01) {
                    $mismatchedFields[] = $field;
                }
            }

            if ($mismatchedFields === []) {
                continue;
            }

            $rows[] = [
                $salary->id,
                $employee->name,
                $salary->status,
                number_format((float) $salary->net_salary, 2),
                number_format((float) $totals['net_salary'], 2),
                number_format((float) $salary->total_deductions, 2),
                number_format((float) $breakdown['deductions']['direct'], 2),
                number_format((float) $breakdown['deductions']['attendance'], 2),
                implode(', ', $mismatchedFields),
            ];
        }

        $this->table(
            ['Salary ID', 'Employee', 'Status', 'Saved net', 'Current net', 'Saved deductions', 'Direct', 'Attendance', 'Fields out of sync'],
            $rows
        );
        $this->info(sprintf(
            '%d of %d salary record(s) differ from the current calculation. No data was changed.',
            count($rows),
            $salaries->count()
        ));

        return self::SUCCESS;
    }
}
