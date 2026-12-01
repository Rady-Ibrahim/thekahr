<?php

namespace Tests\Feature;

use App\Models\Allowance;
use App\Models\Deduction;
use App\Models\Employee;
use App\Models\SalaryComponentLog;
use App\Services\SalaryCalculationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class RecalculateSalaryCommandTest extends TestCase
{
    use DatabaseTransactions;

    public function test_dry_run_reports_removal_without_changing_salary(): void
    {
        [$employee, $salary, $allowance] = $this->salaryWithAllowance();
        $allowance->delete();

        $this->artisan('payroll:recalculate-salary', [
            '--employee' => $employee->id,
            '--month' => 11,
            '--year' => 2026,
            '--expect-allowance-removal' => 1000,
        ])
            ->expectsOutputToContain('6,000.00')
            ->expectsOutputToContain('Dry run. No data was changed.')
            ->assertExitCode(0);

        $this->assertSame('approved', $salary->fresh()->status);
        $this->assertSame(1000.0, (float) $salary->fresh()->total_allowances);
        $this->assertSame(7000.0, (float) $salary->fresh()->net_salary);
    }

    public function test_apply_rebuilds_salary_and_returns_it_to_draft(): void
    {
        [$employee, $salary, $allowance] = $this->salaryWithAllowance();
        $allowance->delete();

        $this->artisan('payroll:recalculate-salary', [
            '--employee' => $employee->id,
            '--month' => 11,
            '--year' => 2026,
            '--expect-allowance-removal' => 1000,
            '--apply' => true,
        ])
            ->expectsConfirmation('Recalculate this salary and save it as a draft?', 'yes')
            ->expectsOutputToContain('recalculated as draft')
            ->assertExitCode(0);

        $salary->refresh();
        $this->assertSame('draft', $salary->status);
        $this->assertSame(0.0, (float) $salary->total_allowances);
        $this->assertSame(6000.0, (float) $salary->net_salary);
        $this->assertSame(0, SalaryComponentLog::where('salary_id', $salary->id)
            ->where('component_type', 'allowance')->count());
        $this->assertDatabaseHas('activity_logs', [
            'model_type' => \App\Models\Salary::class,
            'model_id' => $salary->id,
            'action' => 'salary_recalculated',
        ]);
    }

    public function test_apply_repairs_a_draft_salary_with_a_late_approved_deduction(): void
    {
        $employee = Employee::create([
            'employee_code' => 'RD' . uniqid(),
            'name' => 'Draft Recalculate Employee',
            'phone' => '010' . substr(uniqid(), -8),
            'position' => 'Test',
            'department' => 'Test',
            'joining_date' => '2026-01-01',
            'base_salary' => 6000,
            'status' => 'active',
        ]);
        $salary = app(SalaryCalculationService::class)->calculate($employee, 11, 2026);
        Deduction::create([
            'employee_id' => $employee->id,
            'month' => 11,
            'year' => 2026,
            'amount' => 250,
            'deduction_type' => 'تأخير',
            'status' => 'approved',
        ]);

        $this->artisan('payroll:recalculate-salary', [
            '--employee' => $employee->id,
            '--month' => 11,
            '--year' => 2026,
            '--apply' => true,
        ])
            ->expectsConfirmation('Recalculate this salary and save it as a draft?', 'yes')
            ->expectsOutputToContain('recalculated as draft')
            ->assertExitCode(0);

        $salary->refresh();
        $this->assertSame('draft', $salary->status);
        $this->assertSame(250.0, (float) $salary->total_deductions);
        $this->assertSame(5750.0, (float) $salary->net_salary);
    }

    private function salaryWithAllowance(): array
    {
        $employee = Employee::create([
            'employee_code' => 'RC' . uniqid(),
            'name' => 'Recalculate Command Employee',
            'phone' => '010' . substr(uniqid(), -8),
            'position' => 'Test',
            'department' => 'Test',
            'joining_date' => '2026-01-01',
            'base_salary' => 6000,
            'status' => 'active',
        ]);
        $allowance = Allowance::create([
            'employee_id' => $employee->id,
            'allowance_type' => 'One-off test allowance',
            'amount' => 1000,
            'start_date' => '2026-11-01',
            'recurring' => false,
            'status' => 'active',
        ]);
        $salary = app(SalaryCalculationService::class)->calculate($employee, 11, 2026);
        $salary->update(['status' => 'approved', 'approved_by_id' => $employee->id]);

        return [$employee, $salary, $allowance];
    }
}
