<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Salary;
use Illuminate\Validation\ValidationException;

class SalaryDeductionSyncService
{
    public function __construct(private SalaryCalculationService $salaryService) {}

    public function lockSalaryForMutation(int $employeeId, int $month, int $year): ?Salary
    {
        $salary = Salary::where('employee_id', $employeeId)
            ->where('month', $month)
            ->where('year', $year)
            ->lockForUpdate()
            ->first();

        if (!$salary) {
            return null;
        }

        if ($salary->status === 'paid' || $salary->payment_date !== null) {
            throw ValidationException::withMessages([
                'salary' => 'لا يمكن تعديل خصم مرتبط براتب مدفوع. سجّل التسوية في فترة لاحقة.',
            ]);
        }

        if (!in_array($salary->status, ['draft', 'pending_approval', 'approved'], true)) {
            throw ValidationException::withMessages([
                'salary' => 'حالة الراتب لا تسمح بتحديث الخصومات تلقائيًا.',
            ]);
        }

        return $salary;
    }

    public function synchronize(?Salary $salary, string $reason): ?Salary
    {
        if (!$salary) {
            return null;
        }

        $trackedFields = [
            'base_salary', 'gross_salary', 'total_incentives', 'total_allowances',
            'total_commissions', 'total_deductions', 'total_advances', 'total_violations',
            'total_points_credit', 'total_points_debit', 'net_salary', 'status',
            'approved_by_id', 'approval_notes',
        ];
        $previous = $salary->fresh()->load('components');
        $oldValues = $previous->only($trackedFields);
        $oldValues['components'] = $previous->components->toArray();
        $updated = $this->salaryService->recalculateUnpaidSalary($salary);
        $newValues = $updated->only($trackedFields);
        $newValues['components'] = $updated->components->toArray();

        ActivityLog::create([
            'user_id' => auth()->id(),
            'action' => 'salary_recalculated',
            'description' => "إعادة احتساب راتب {$updated->employee->name} عن {$updated->month}/{$updated->year} بعد {$reason}",
            'model_type' => Salary::class,
            'model_id' => $updated->id,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return $updated;
    }
}
