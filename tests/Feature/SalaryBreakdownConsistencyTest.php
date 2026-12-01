<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\Allowance;
use App\Models\Attendance;
use App\Models\Deduction;
use App\Models\Employee;
use App\Models\EmployeePoint;
use App\Models\Incentive;
use App\Models\SalaryComponentLog;
use App\Services\SalaryBreakdownService;
use App\Services\SalaryCalculationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Guards the payroll equation that used to break: the salary cards were computed
 * live while `net_salary` came from a stale stored snapshot, so the statement
 * contradicted itself (e.g. 6000 + 10 - 0 = 5760 for September 2026).
 *
 * The contract locked here:
 *   gross_salary        = base_salary + total_additions
 *   total_deductions    = approved direct deductions + attendance penalties
 *                         (late / early exit / absence days)
 *   total_all_deductions= total_deductions + points_debit + advances + violations
 *   net_salary          = gross_salary - total_all_deductions
 */
class SalaryBreakdownConsistencyTest extends TestCase
{
    use DatabaseTransactions;

    private const MONTH = 9;
    private const YEAR  = 2026;

    private static int $seq = 0;

    private function makeEmployee(float $salary = 6000): Employee
    {
        self::$seq++;

        return Employee::create([
            'employee_code' => 'SB' . self::$seq . '_' . uniqid(),
            'name'          => 'Breakdown Emp ' . self::$seq,
            'phone'         => '010' . str_pad((string) self::$seq, 8, '0', STR_PAD_LEFT) . substr(uniqid(), -4),
            'position'      => 'Test',
            'department'    => 'Test',
            'joining_date'  => now()->subMonth()->toDateString(),
            'base_salary'   => $salary,
            'status'        => 'active',
        ]);
    }

    private function dailyRate(float $baseSalary, int $month, int $year): float
    {
        $start = Carbon::createFromDate($year, $month, 1);
        $end   = $start->copy()->endOfMonth();
        $days  = 0;
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            if (!$d->isWeekend()) $days++;
        }

        return $days > 0 ? round($baseSalary / $days, 2) : 0.0;
    }

    private function attendance(Employee $employee, string $date, string $status = 'present', float $penalty = 0.0, int $late = 0, int $early = 0): Attendance
    {
        return Attendance::create([
            'employee_id'        => $employee->id,
            'attendance_date'    => $date,
            'check_in_time'      => '08:00:00',
            'check_out_time'     => '17:00:00',
            'status'             => $status,
            'late_minutes'       => $late,
            'early_exit_minutes' => $early,
            'deduction_amount'   => $penalty,
            'hours_status'       => Attendance::HOURS_FULFILLED,
        ]);
    }

    private function advance(Employee $employee, float $total, float $installment, string $date = '2026-09-01'): Advance
    {
        return Advance::create([
            'employee_id'          => $employee->id,
            'amount'               => $total,
            'advance_date'         => $date,
            'installments_count'   => (int) round($total / $installment),
            'installment_amount'   => $installment,
            'paid_installments'    => 0,
            'remaining_installments' => (int) round($total / $installment),
            'remaining_amount'     => $total,
            'status'               => 'active',
            'reason'               => 'سلفة اختبار',
        ]);
    }

    public function test_breakdown_equation_balances_across_every_component_type(): void
    {
        $employee = $this->makeEmployee(6000);
        $rate     = $this->dailyRate(6000, self::MONTH, self::YEAR);

        Incentive::create(['employee_id' => $employee->id, 'month' => self::MONTH, 'year' => self::YEAR, 'amount' => 100, 'incentive_type' => 'أداء', 'status' => 'approved']);
        Allowance::create(['employee_id' => $employee->id, 'allowance_type' => 'بدل', 'amount' => 50, 'start_date' => '2026-09-01', 'status' => 'active']);
        EmployeePoint::create(['employee_id' => $employee->id, 'type' => 'credit', 'points' => 10, 'point_price' => 5, 'total_amount' => 50, 'reason' => 'نقاط أداء', 'month' => self::MONTH, 'year' => self::YEAR]);
        EmployeePoint::create(['employee_id' => $employee->id, 'type' => 'debit', 'points' => 4, 'point_price' => 5, 'total_amount' => 20, 'reason' => 'نقاط مخالفة', 'month' => self::MONTH, 'year' => self::YEAR]);
        Deduction::create(['employee_id' => $employee->id, 'month' => self::MONTH, 'year' => self::YEAR, 'amount' => 300, 'deduction_type' => 'غياب', 'reason' => 'خصم يدوي', 'status' => 'approved']);
        $this->advance($employee, 1000, 100);
        $this->attendance($employee, '2026-09-14', 'present', 50, 30, 0);
        $this->attendance($employee, '2026-09-15', 'absent');

        $breakdown = app(SalaryBreakdownService::class)->build($employee, self::MONTH, self::YEAR);
        $totals    = app(SalaryBreakdownService::class)->reconcile($breakdown);

        $expectedAttendance = round(50 + $rate, 2);
        $expectedDeductions = round(300 + $expectedAttendance, 2);
        $expectedAll        = round($expectedDeductions + 20 + 100, 2);

        $this->assertSame(200.0, $breakdown['additions']['total'], 'additions = incentives + allowances + points credit');
        $this->assertSame(6200.0, $breakdown['gross_salary']);
        $this->assertSame(300.0, $breakdown['deductions']['direct']);
        $this->assertSame($expectedAttendance, $breakdown['deductions']['attendance']);
        $this->assertSame($expectedDeductions, $breakdown['deductions']['total'], 'total_deductions = direct + attendance');
        $this->assertSame($expectedAll, $totals['total_all_deductions'], 'grand total also folds in points debit + advance');
        $this->assertSame(round(6200 - $expectedAll, 2), $totals['net_salary']);
        $this->assertTrue($totals['balances'], 'the statement must add up');
    }

    public function test_saved_salary_row_is_internally_consistent(): void
    {
        $employee = $this->makeEmployee(4800);

        Deduction::create(['employee_id' => $employee->id, 'month' => self::MONTH, 'year' => self::YEAR, 'amount' => 369, 'deduction_type' => 'غياب', 'reason' => 'غياب يدوي', 'status' => 'approved']);
        Deduction::create(['employee_id' => $employee->id, 'month' => self::MONTH, 'year' => self::YEAR, 'amount' => 1000, 'deduction_type' => 'أخرى', 'reason' => 'خصم يدوي', 'status' => 'approved']);
        Incentive::create(['employee_id' => $employee->id, 'month' => self::MONTH, 'year' => self::YEAR, 'amount' => 55, 'incentive_type' => 'أداء', 'status' => 'approved']);
        EmployeePoint::create(['employee_id' => $employee->id, 'type' => 'credit', 'points' => 158, 'point_price' => 5, 'total_amount' => 790, 'reason' => 'نقاط', 'month' => self::MONTH, 'year' => self::YEAR]);
        $this->advance($employee, 10000, 1000, '2026-09-01');
        // mirrors the real September 2026 case: 5 deducted penalty days x 50
        $this->attendance($employee, '2026-09-13', 'present', 50, 20, 0);
        $this->attendance($employee, '2026-09-15', 'present', 50, 0, 20);
        $this->attendance($employee, '2026-09-18', 'present', 50, 10, 0);
        $this->attendance($employee, '2026-09-21', 'present', 50, 25, 0);
        $this->attendance($employee, '2026-09-22', 'present', 50, 0, 15);

        $salary = app(SalaryCalculationService::class)->calculate($employee, self::MONTH, self::YEAR);

        $this->assertEqualsWithDelta(5645.0, (float) $salary->gross_salary, 0.01);
        $this->assertEqualsWithDelta(1619.0, (float) $salary->total_deductions, 0.01);
        $this->assertEqualsWithDelta(1000.0, (float) $salary->total_advances, 0.01);
        $this->assertEqualsWithDelta(3026.0, (float) $salary->net_salary, 0.01);

        $this->assertEqualsWithDelta(
            (float) $salary->net_salary,
            (float) $salary->gross_salary
                - (float) $salary->total_deductions
                - (float) $salary->total_points_debit
                - (float) $salary->total_advances
                - (float) $salary->total_violations,
            0.01,
            'net_salary must equal gross minus every deduction bucket'
        );
    }

    public function test_recalculating_an_approved_salary_refreshes_it_as_a_draft(): void
    {
        $employee = $this->makeEmployee(5000);
        $service = app(SalaryCalculationService::class);
        $salary = $service->calculate($employee, self::MONTH, self::YEAR);
        $salary->update(['status' => 'approved', 'approved_by_id' => $employee->id, 'approval_notes' => 'اعتماد سابق']);

        Deduction::create([
            'employee_id' => $employee->id,
            'month' => self::MONTH,
            'year' => self::YEAR,
            'amount' => 400,
            'deduction_type' => 'تأخير',
            'reason' => 'أضيف بعد الاعتماد',
            'status' => 'approved',
        ]);

        $response = app(\App\Http\Controllers\Api\SalaryController::class)->recalculate($salary->id);
        $payload = json_decode($response->getContent(), true);
        $updated = $salary->fresh()->load('components');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($payload['success']);
        $this->assertSame($salary->id, $updated->id);
        $this->assertSame('draft', $updated->status);
        $this->assertNull($updated->approved_by_id);
        $this->assertNull($updated->approval_notes);
        $this->assertSame(400.0, (float) $updated->total_deductions);
        $this->assertSame(4600.0, (float) $updated->net_salary);
        $this->assertSame(1, $updated->components->where('component_type', 'deduction')->count());
        $this->assertDatabaseHas('activity_logs', [
            'model_type' => \App\Models\Salary::class,
            'model_id' => $salary->id,
            'action' => 'salary_recalculated',
        ]);
    }

    public function test_salary_page_recalculation_refreshes_late_points_and_stale_salaries_cannot_be_approved_or_paid(): void
    {
        $employee = $this->makeEmployee(5000);
        $salary = app(SalaryCalculationService::class)->calculate($employee, self::MONTH, self::YEAR);
        $employee->update(['base_salary' => 6000]);
        EmployeePoint::create([
            'employee_id' => $employee->id,
            'type' => 'credit',
            'points' => 20,
            'point_price' => 5,
            'total_amount' => 100,
            'reason' => 'نقاط أضيفت بعد حساب الراتب',
            'month' => self::MONTH,
            'year' => self::YEAR,
        ]);
        $controller = app(\App\Http\Controllers\Api\SalaryController::class);

        $approve = $controller->approve(Request::create('/api/salaries/'.$salary->id.'/approve', 'POST'), $salary->id);
        $this->assertSame(422, $approve->getStatusCode());
        $this->assertSame('draft', $salary->fresh()->status);
        $bulkApprove = $controller->bulkApprove(Request::create('/api/salaries/bulk-approve', 'POST', [
            'salary_ids' => [$salary->id],
        ]));
        $this->assertSame(422, $bulkApprove->getStatusCode());

        $recalculated = $controller->recalculate($salary->id);
        $this->assertSame(200, $recalculated->getStatusCode());
        $salary->refresh();
        $this->assertSame(5000.0, (float) $salary->base_salary);
        $this->assertSame(100.0, (float) $salary->total_points_credit);
        $this->assertSame(5100.0, (float) $salary->net_salary);
        $this->assertSame('draft', $salary->status);

        EmployeePoint::create([
            'employee_id' => $employee->id,
            'type' => 'debit',
            'points' => 4,
            'point_price' => 5,
            'total_amount' => 20,
            'reason' => 'خصم نقاط بعد إعادة الحساب',
            'month' => self::MONTH,
            'year' => self::YEAR,
        ]);
        $salary->update(['status' => 'approved']);
        $paid = $controller->pay(Request::create('/api/salaries/'.$salary->id.'/pay', 'POST'), $salary->id);
        $this->assertSame(422, $paid->getStatusCode());
        $this->assertNull($salary->fresh()->payment_date);
        $this->assertSame('approved', $salary->fresh()->status);
    }

    public function test_paid_salary_cannot_be_recalculated(): void
    {
        $employee = $this->makeEmployee();
        $salary = app(SalaryCalculationService::class)->calculate($employee, self::MONTH, self::YEAR);
        $salary->update(['status' => 'paid', 'payment_date' => now()]);

        $response = app(\App\Http\Controllers\Api\SalaryController::class)->recalculate($salary->id);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('paid', $salary->fresh()->status);

        $this->expectException(\InvalidArgumentException::class);

        app(SalaryCalculationService::class)->recalculateApproved($salary->fresh());
    }

    public function test_every_deducted_penalty_day_is_logged_as_its_own_row(): void
    {
        $employee = $this->makeEmployee(6000);
        $rate     = $this->dailyRate(6000, self::MONTH, self::YEAR);

        $this->attendance($employee, '2026-09-14', 'present', 50, 30, 0);
        $this->attendance($employee, '2026-09-15', 'present', 100, 60, 0);
        $this->attendance($employee, '2026-09-16', 'absent');

        $salary = app(SalaryCalculationService::class)->calculate($employee, self::MONTH, self::YEAR);

        $rows = SalaryComponentLog::where('salary_id', $salary->id)
            ->where('component_type', 'attendance_deduction')
            ->orderBy('id')->get();

        // one row per charged day (2 penalty days + 1 absence day), never one lump sum
        $this->assertCount(3, $rows);
        $this->assertStringContainsString('2026-09-14', $rows[0]->component_name);
        $this->assertStringContainsString('2026-09-16', $rows[2]->component_name);
        $this->assertEqualsWithDelta((float) $salary->total_deductions, abs((float) $rows->sum('amount')), 0.01);
        $this->assertEqualsWithDelta(round(50 + 100 + $rate, 2), (float) $salary->total_deductions, 0.01);

        // each attendance row keeps its own reason for the statement / modal
        $this->assertStringContainsString('تأخير', (string) $rows[0]->notes);
        $this->assertStringContainsString('غياب', (string) $rows[2]->notes);
    }

    public function test_pending_deductions_are_excluded_from_totals(): void
    {
        $employee = $this->makeEmployee(5000);

        Deduction::create(['employee_id' => $employee->id, 'month' => self::MONTH, 'year' => self::YEAR, 'amount' => 400, 'deduction_type' => 'معتمد', 'reason' => 'معتمد', 'status' => 'approved']);
        Deduction::create(['employee_id' => $employee->id, 'month' => self::MONTH, 'year' => self::YEAR, 'amount' => 999, 'deduction_type' => 'معلق', 'reason' => 'معلق', 'status' => 'pending']);
        Deduction::create(['employee_id' => $employee->id, 'month' => self::MONTH, 'year' => self::YEAR, 'amount' => 777, 'deduction_type' => 'مرفوض', 'reason' => 'مرفوض', 'status' => 'rejected']);

        $breakdown = app(SalaryBreakdownService::class)->build($employee, self::MONTH, self::YEAR);

        $this->assertSame(400.0, $breakdown['deductions']['direct']);
        $this->assertSame(4600.0, $breakdown['net_salary']);
    }

    public function test_zero_penalty_day_is_not_logged_as_a_deduction_row(): void
    {
        $employee = $this->makeEmployee(5000);

        $this->attendance($employee, '2026-09-14', 'present', 0, 0, 0);
        $this->attendance($employee, '2026-09-15', 'present', 0, 30, 0);

        $salary = app(SalaryCalculationService::class)->calculate($employee, self::MONTH, self::YEAR);

        $this->assertSame(0, SalaryComponentLog::where('salary_id', $salary->id)
            ->where('component_type', 'attendance_deduction')->count());
        $this->assertEqualsWithDelta(5000.0, (float) $salary->net_salary, 0.01);
    }

    public function test_one_off_allowance_without_end_date_counts_only_in_its_own_month(): void
    {
        $employee = $this->makeEmployee(5000);

        Allowance::create([
            'employee_id'    => $employee->id,
            'allowance_type' => 'بدل لمرة واحدة',
            'amount'         => 250,
            'start_date'     => '2026-09-01',
            'recurring'      => false,
            'status'         => 'active',
        ]);

        $breakdown = app(SalaryBreakdownService::class);

        $this->assertSame(250.0, $breakdown->build($employee, 9, 2026)['additions']['allowances']);
        $this->assertSame(0.0, $breakdown->build($employee, 10, 2026)['additions']['allowances']);
    }

    public function test_recurring_allowance_counts_in_every_month_after_its_start(): void
    {
        $employee = $this->makeEmployee(5000);

        Allowance::create([
            'employee_id'    => $employee->id,
            'allowance_type' => 'بدل متكرر',
            'amount'         => 250,
            'start_date'     => '2026-09-01',
            'recurring'      => true,
            'status'         => 'active',
        ]);

        $breakdown = app(SalaryBreakdownService::class);

        $this->assertSame(250.0, $breakdown->build($employee, 9, 2026)['additions']['allowances']);
        $this->assertSame(250.0, $breakdown->build($employee, 10, 2026)['additions']['allowances']);
    }

    public function test_fixed_term_allowance_counts_in_each_month_it_covers(): void
    {
        $employee = $this->makeEmployee(5000);

        Allowance::create([
            'employee_id'    => $employee->id,
            'allowance_type' => 'بدل وردية',
            'amount'         => 300,
            'start_date'     => '2026-09-10',
            'end_date'       => '2026-10-05',
            'recurring'      => false,
            'status'         => 'active',
        ]);

        $breakdown = app(SalaryBreakdownService::class);

        $this->assertSame(300.0, $breakdown->build($employee, 9, 2026)['additions']['allowances']);
        $this->assertSame(300.0, $breakdown->build($employee, 10, 2026)['additions']['allowances']);
        $this->assertSame(0.0, $breakdown->build($employee, 11, 2026)['additions']['allowances']);
    }
}
