<?php

namespace Tests\Feature;

use App\Models\Deduction;
use App\Models\Employee;
use App\Services\SalaryCalculationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AuditStaleSalariesCommandTest extends TestCase
{
    use DatabaseTransactions;

    public function test_audit_reports_stale_salary_without_changing_it(): void
    {
        $employee = Employee::create([
            'employee_code' => 'AUDIT_' . uniqid(),
            'name' => 'Payroll Audit Employee',
            'phone' => '010' . substr(uniqid(), -8),
            'position' => 'Test',
            'department' => 'Test',
            'joining_date' => '2026-01-01',
            'base_salary' => 5000,
            'status' => 'active',
        ]);
        $salary = app(SalaryCalculationService::class)->calculate($employee, 9, 2026);
        $salary->update(['status' => 'approved']);

        Deduction::create([
            'employee_id' => $employee->id,
            'month' => 9,
            'year' => 2026,
            'amount' => 400,
            'deduction_type' => 'late',
            'reason' => 'Added after calculation',
            'status' => 'approved',
        ]);

        $exitCode = Artisan::call('salaries:audit-stale', ['--month' => 9, '--year' => 2026]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Payroll Audit Employee', $output);
        $this->assertStringContainsString('400.00', $output);
        $this->assertStringContainsString('1 of 1 salary record(s)', $output);
        $this->assertSame('approved', $salary->fresh()->status);
        $this->assertSame(0.0, (float) $salary->fresh()->total_deductions);
        $this->assertSame(5000.0, (float) $salary->fresh()->net_salary);
    }
}
