<?php

namespace Tests\Feature;

use App\Models\Deduction;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Salary;
use App\Models\User;
use App\Services\SalaryCalculationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class DeductionSalarySyncTest extends TestCase
{
    use DatabaseTransactions;

    private function makeEmployee(): Employee
    {
        return Employee::create([
            'employee_code' => 'DS' . uniqid(),
            'name' => 'Deduction Sync Employee',
            'phone' => '010' . substr(uniqid(), -8),
            'position' => 'Test',
            'department' => 'Test',
            'joining_date' => '2026-01-01',
            'base_salary' => 5000,
            'status' => 'active',
        ]);
    }

    private function makeAdmin(): User
    {
        $user = User::create([
            'name' => 'Deduction Sync Admin',
            'email' => 'deduction_sync_' . uniqid() . '@example.com',
            'password' => bcrypt('secret'),
        ]);

        Role::firstOrCreate(['name' => 'admin'], ['name' => 'admin']);
        $user->giveRole('admin');

        return $user->fresh();
    }

    private function makeSalary(Employee $employee, string $status = 'draft'): Salary
    {
        $salary = app(SalaryCalculationService::class)->calculate($employee, 9, 2026);
        $salary->update([
            'status' => $status,
            'approved_by_id' => $status === 'approved' ? $employee->id : null,
            'approval_notes' => $status === 'approved' ? 'اعتماد سابق' : null,
            'payment_date' => $status === 'paid' ? now() : null,
        ]);

        return $salary;
    }

    public function test_adding_and_deleting_an_approved_deduction_updates_a_draft_salary(): void
    {
        $employee = $this->makeEmployee();
        $salary = $this->makeSalary($employee);
        $this->actingAs($this->makeAdmin());

        $created = $this->postJson('/api/deductions', [
            'employee_id' => $employee->id,
            'month' => 9,
            'year' => 2026,
            'amount' => 300,
            'deduction_type' => 'تأخير',
            'reason' => 'خصم اختبار',
        ])->assertCreated()
            ->assertJsonPath('salary.status', 'draft')
            ->assertJsonPath('salary.net_salary', '4700.00');

        $deductionId = $created->json('data.id');
        $salary->refresh();
        $this->assertSame(300.0, (float) $salary->total_deductions);
        $this->assertSame(4700.0, (float) $salary->net_salary);
        $this->assertSame(1, $salary->components()->where('component_type', 'deduction')->count());

        $this->deleteJson("/api/deductions/{$deductionId}")
            ->assertOk()
            ->assertJsonPath('salary.net_salary', '5000.00');

        $salary->refresh();
        $this->assertSame(0.0, (float) $salary->total_deductions);
        $this->assertSame(5000.0, (float) $salary->net_salary);
        $this->assertSame(0, $salary->components()->where('component_type', 'deduction')->count());
    }

    public function test_changing_a_deduction_reopens_an_approved_salary_for_approval(): void
    {
        $employee = $this->makeEmployee();
        $salary = $this->makeSalary($employee, 'approved');
        $this->actingAs($this->makeAdmin());

        $this->postJson('/api/deductions', [
            'employee_id' => $employee->id,
            'month' => 9,
            'year' => 2026,
            'amount' => 400,
            'deduction_type' => 'تأخير',
            'reason' => 'بعد الاعتماد',
        ])->assertCreated()
            ->assertJsonPath('salary.status', 'draft')
            ->assertJsonPath('salary.net_salary', '4600.00')
            ->assertJsonPath('message', 'تم إضافة الخصم بنجاح وتم إعادة احتساب الراتب كمسودة؛ يجب اعتماده من جديد');

        $salary->refresh();
        $this->assertSame('draft', $salary->status);
        $this->assertNull($salary->approved_by_id);
        $this->assertNull($salary->approval_notes);
        $this->assertSame(400.0, (float) $salary->total_deductions);
    }

    public function test_deduction_change_recalculates_a_salary_pending_approval(): void
    {
        $employee = $this->makeEmployee();
        $salary = $this->makeSalary($employee, 'pending_approval');
        $this->actingAs($this->makeAdmin());

        $this->postJson('/api/deductions', [
            'employee_id' => $employee->id,
            'month' => 9,
            'year' => 2026,
            'amount' => 200,
            'deduction_type' => 'تأخير',
        ])->assertCreated()
            ->assertJsonPath('salary.status', 'draft')
            ->assertJsonPath('salary.net_salary', '4800.00');

        $this->assertSame('draft', $salary->fresh()->status);
        $this->assertSame(200.0, (float) $salary->fresh()->total_deductions);
    }

    public function test_approving_and_rejecting_a_deduction_synchronizes_the_salary(): void
    {
        $employee = $this->makeEmployee();
        $salary = $this->makeSalary($employee);
        $deduction = Deduction::create([
            'employee_id' => $employee->id,
            'month' => 9,
            'year' => 2026,
            'amount' => 250,
            'deduction_type' => 'تأخير',
            'status' => 'pending',
        ]);
        $this->actingAs($this->makeAdmin());

        $this->postJson("/api/deductions/{$deduction->id}/approve")
            ->assertOk()
            ->assertJsonPath('salary.net_salary', '4750.00');
        $this->assertSame(250.0, (float) $salary->fresh()->total_deductions);

        $this->postJson("/api/deductions/{$deduction->id}/reject")
            ->assertOk()
            ->assertJsonPath('salary.net_salary', '5000.00');
        $this->assertSame(0.0, (float) $salary->fresh()->total_deductions);
    }

    public function test_paid_salary_blocks_adding_or_deleting_an_approved_deduction(): void
    {
        $employee = $this->makeEmployee();
        $deduction = Deduction::create([
            'employee_id' => $employee->id,
            'month' => 9,
            'year' => 2026,
            'amount' => 200,
            'deduction_type' => 'تأخير',
            'status' => 'approved',
        ]);
        $salary = $this->makeSalary($employee, 'paid');
        $this->actingAs($this->makeAdmin());

        $this->deleteJson("/api/deductions/{$deduction->id}")
            ->assertUnprocessable();
        $this->postJson('/api/deductions', [
            'employee_id' => $employee->id,
            'month' => 9,
            'year' => 2026,
            'amount' => 100,
            'deduction_type' => 'تأخير',
        ])->assertUnprocessable();

        $this->assertDatabaseHas('deductions', ['id' => $deduction->id]);
        $this->assertSame('paid', $salary->fresh()->status);
        $this->assertSame(200.0, (float) $salary->fresh()->total_deductions);
    }
}
