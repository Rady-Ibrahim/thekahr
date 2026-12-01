<?php

namespace Tests\Feature;

use App\Models\Allowance;
use App\Models\Deduction;
use App\Models\Employee;
use App\Models\Salary;
use App\Models\SalaryComponentLog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class RepairSalaryAllowancesCommandTest extends TestCase
{
    use DatabaseTransactions;

    private static int $seq = 0;

    private function makeEmployee(): Employee
    {
        self::$seq++;

        return Employee::create([
            'employee_code' => 'RA'.self::$seq.'_'.uniqid(),
            'name' => 'Repair Allowance Emp '.self::$seq,
            'phone' => '011'.str_pad((string) self::$seq, 8, '0', STR_PAD_LEFT).substr(uniqid(), -4),
            'position' => 'Test',
            'department' => 'Test',
            'joining_date' => '2026-01-01',
            'base_salary' => 5000,
            'status' => 'active',
        ]);
    }

    private function makeAllowance(Employee $employee, array $overrides = []): Allowance
    {
        $defaults = [
            'employee_id' => $employee->id,
            'allowance_type' => 'بدل لمرة واحدة',
            'amount' => 250.0,
            'start_date' => '2026-09-01',
            'end_date' => null,
            'recurring' => false,
            'status' => 'active',
        ];

        return Allowance::create(array_merge($defaults, $overrides));
    }

    private function makeSalary(Employee $employee, int $month, Allowance $allowance, array $overrides = []): Salary
    {
        $logAmount = $overrides['log_amount'] ?? 250.0;
        unset($overrides['log_amount']);

        $defaults = [
            'employee_id' => $employee->id,
            'month' => $month,
            'year' => 2026,
            'base_salary' => 5000,
            'gross_salary' => 5250,
            'total_allowances' => 250,
            'total_deductions' => 0,
            'net_salary' => 5250,
            'status' => 'approved',
        ];

        $salary = Salary::create(array_merge($defaults, $overrides));

        SalaryComponentLog::create([
            'salary_id' => $salary->id,
            'component_type' => 'allowance',
            'component_name' => $allowance->allowance_type,
            'component_id' => $allowance->id,
            'amount' => $logAmount,
        ]);

        return $salary;
    }

    private function runRepair(bool $apply = true, array $options = [], ?string $confirmation = null): void
    {
        $params = array_merge([
            '--apply' => $apply,
            '--backup' => sys_get_temp_dir(),
        ], $options);

        $command = $this->artisan('payroll:repair-allowances', array_filter($params, fn ($v) => $v !== false));
        if ($apply && $confirmation !== null) {
            $command->expectsConfirmation('Back up and apply these payroll corrections now?', $confirmation);
        }

        $command->assertExitCode(0);
    }

    public function test_dry_run_is_safe_apply_rebuilds_unpaid_rows_and_paid_rows_are_untouched(): void
    {
        $employee = $this->makeEmployee();
        $allowance = $this->makeAllowance($employee);
        $september = $this->makeSalary($employee, 9, $allowance);
        $october = $this->makeSalary($employee, 10, $allowance);
        $november = $this->makeSalary($employee, 11, $allowance, ['status' => 'paid']);

        $this->runRepair(false);

        $this->assertSame(250.0, (float) $october->fresh()->total_allowances);
        $this->assertSame(1, SalaryComponentLog::where('salary_id', $october->id)->count());
        $this->assertSame(250.0, (float) $november->fresh()->total_allowances);

        $this->runRepair(true, [], 'no');
        $this->assertSame(250.0, (float) $october->fresh()->total_allowances);

        $this->runRepair(true, [], 'yes');

        $september->refresh();
        $october->refresh();
        $november->refresh();

        $this->assertSame(250.0, (float) $september->total_allowances);
        $this->assertSame(5250.0, (float) $september->gross_salary);
        $this->assertSame(1, SalaryComponentLog::where('salary_id', $september->id)->count());

        $this->assertSame(0.0, (float) $october->total_allowances);
        $this->assertSame(5000.0, (float) $october->gross_salary);
        $this->assertSame(5000.0, (float) $october->net_salary);
        $this->assertSame('draft', $october->status);
        $this->assertSame(0, SalaryComponentLog::where('salary_id', $october->id)->count());

        $this->assertSame(250.0, (float) $november->total_allowances);
        $this->assertSame(5250.0, (float) $november->net_salary);
        $this->assertSame('paid', $november->status);
        $this->assertSame(1, SalaryComponentLog::where('salary_id', $november->id)->count());
    }

    public function test_recurring_allowance_is_left_untouched(): void
    {
        $employee = $this->makeEmployee();
        $allowance = $this->makeAllowance($employee, ['recurring' => true]);
        $october = $this->makeSalary($employee, 10, $allowance);

        $this->runRepair(true);

        $this->assertSame(250.0, (float) $october->fresh()->total_allowances);
        $this->assertSame(1, SalaryComponentLog::where('salary_id', $october->id)->count());
    }

    public function test_fixed_term_allowance_is_left_untouched(): void
    {
        $employee = $this->makeEmployee();
        $allowance = $this->makeAllowance($employee, ['end_date' => '2026-10-31']);
        $october = $this->makeSalary($employee, 10, $allowance);

        $this->runRepair(true);

        $this->assertSame(250.0, (float) $october->fresh()->total_allowances);
        $this->assertSame(1, SalaryComponentLog::where('salary_id', $october->id)->count());
    }

    public function test_employee_filter_limits_the_repair(): void
    {
        $employeeA = $this->makeEmployee();
        $employeeB = $this->makeEmployee();
        $allowanceA = $this->makeAllowance($employeeA);
        $allowanceB = $this->makeAllowance($employeeB);
        $salaryA = $this->makeSalary($employeeA, 10, $allowanceA);
        $salaryB = $this->makeSalary($employeeB, 10, $allowanceB);

        $this->runRepair(true, ['--employee' => $employeeA->id], 'yes');

        $this->assertSame(0.0, (float) $salaryA->fresh()->total_allowances);
        $this->assertSame(250.0, (float) $salaryB->fresh()->total_allowances);
    }

    public function test_inconsistent_salary_is_flagged_and_left_untouched(): void
    {
        $employee = $this->makeEmployee();
        $allowance = $this->makeAllowance($employee);
        $salary = $this->makeSalary($employee, 10, $allowance, [
            'gross_salary' => 5100,
            'total_allowances' => 100,
            'net_salary' => 5100,
        ]);

        $this->runRepair(true);

        $this->assertSame(100.0, (float) $salary->fresh()->total_allowances);
        $this->assertSame(1, SalaryComponentLog::where('salary_id', $salary->id)->count());
    }

    public function test_deleted_repeated_allowance_is_removed_and_other_snapshot_fields_are_preserved(): void
    {
        $employee = $this->makeEmployee();
        $allowance = $this->makeAllowance($employee, [
            'amount' => 1000,
            'start_date' => '2026-09-01',
        ]);
        $september = $this->makeSalary($employee, 9, $allowance, [
            'gross_salary' => 6000,
            'total_allowances' => 1000,
            'net_salary' => 6000,
            'log_amount' => 1000,
            'status' => 'paid',
        ]);
        $salary = $this->makeSalary($employee, 10, $allowance, [
            'gross_salary' => 6000,
            'total_allowances' => 1000,
            'total_deductions' => 100,
            'net_salary' => 5900,
            'log_amount' => 1000,
            'status' => 'approved',
        ]);
        $allowance->delete();

        $this->runRepair(false);
        $this->assertSame(1000.0, (float) $salary->fresh()->total_allowances);
        $this->assertSame(1, SalaryComponentLog::where('salary_id', $september->id)->count());

        $this->runRepair(true, [], 'yes');

        $salary->refresh();
        $september->refresh();
        $this->assertSame('draft', $salary->status);
        $this->assertSame(0.0, (float) $salary->total_allowances);
        $this->assertSame(100.0, (float) $salary->total_deductions);
        $this->assertSame(4900.0, (float) $salary->net_salary);
        $this->assertSame(0, $salary->components()->where('component_type', 'allowance')->count());
        $this->assertSame(1000.0, (float) $september->total_allowances);
        $this->assertSame('paid', $september->status);
        $this->assertSame(1, $september->components()->where('component_type', 'allowance')->count());
        $this->assertDatabaseHas('activity_logs', [
            'model_type' => Salary::class,
            'model_id' => $salary->id,
            'action' => 'salary_allowance_repaired',
        ]);
    }

    public function test_single_orphan_allowance_is_reported_but_not_removed_automatically(): void
    {
        $employee = $this->makeEmployee();
        $allowance = $this->makeAllowance($employee, ['amount' => 1000]);
        $salary = $this->makeSalary($employee, 10, $allowance, [
            'gross_salary' => 6000,
            'total_allowances' => 1000,
            'net_salary' => 6000,
            'log_amount' => 1000,
        ]);
        $allowance->delete();

        $this->runRepair(true);

        $this->assertSame(1000.0, (float) $salary->fresh()->total_allowances);
        $this->assertSame(1, $salary->components()->where('component_type', 'allowance')->count());
    }

    public function test_missing_approved_deduction_is_added_without_rebuilding_earnings(): void
    {
        $employee = $this->makeEmployee();
        $allowance = $this->makeAllowance($employee, ['recurring' => true]);
        $salary = $this->makeSalary($employee, 10, $allowance);
        Deduction::create([
            'employee_id' => $employee->id,
            'month' => 10,
            'year' => 2026,
            'amount' => 250,
            'deduction_type' => 'تأخير',
            'reason' => 'خصم متأخر',
            'status' => 'approved',
        ]);

        $this->runRepair(false);
        $this->assertSame(0.0, (float) $salary->fresh()->total_deductions);
        $this->assertSame(5250.0, (float) $salary->fresh()->net_salary);
        $this->assertSame(0, $salary->components()->where('component_type', 'deduction')->count());

        $this->runRepair(true, [], 'yes');

        $salary->refresh();
        $this->assertSame('draft', $salary->status);
        $this->assertSame(250.0, (float) $salary->total_deductions);
        $this->assertSame(5000.0, (float) $salary->net_salary);
        $this->assertSame(5250.0, (float) $salary->gross_salary);
        $this->assertSame(250.0, (float) $salary->total_allowances);
        $this->assertSame(1, $salary->components()->where('component_type', 'deduction')->count());
        $this->assertDatabaseHas('activity_logs', [
            'model_type' => Salary::class,
            'model_id' => $salary->id,
            'action' => 'salary_deductions_repaired',
        ]);
    }

    public function test_deduction_mismatch_with_unmatched_saved_component_is_left_for_manual_review(): void
    {
        $employee = $this->makeEmployee();
        $allowance = $this->makeAllowance($employee, ['recurring' => true]);
        $salary = $this->makeSalary($employee, 10, $allowance, [
            'total_deductions' => 100,
            'net_salary' => 5150,
        ]);
        SalaryComponentLog::create([
            'salary_id' => $salary->id,
            'component_type' => 'deduction',
            'component_name' => 'تسوية قديمة',
            'component_id' => 999,
            'amount' => -100,
        ]);
        Deduction::create([
            'employee_id' => $employee->id,
            'month' => 10,
            'year' => 2026,
            'amount' => 250,
            'deduction_type' => 'تأخير',
            'status' => 'approved',
        ]);

        $this->runRepair(true);

        $salary->refresh();
        $this->assertSame('approved', $salary->status);
        $this->assertSame(100.0, (float) $salary->total_deductions);
        $this->assertSame(5150.0, (float) $salary->net_salary);
        $this->assertSame(1, $salary->components()->where('component_type', 'deduction')->count());
    }
}
