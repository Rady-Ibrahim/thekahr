<?php

namespace App\Http\Controllers\Api;

use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\Salary;
use App\Services\AdvanceDeductionService;
use App\Services\SalaryBreakdownService;
use App\Services\SalaryCalculationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalaryController
{
    public function __construct(
        private SalaryCalculationService $salaryService,
        private SalaryBreakdownService $breakdownService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Salary::with('employee');

        if ($request->filled('month'))       $query->where('month', $request->month);
        if ($request->filled('year'))        $query->where('year', $request->year);
        if ($request->filled('status'))      $query->where('status', $request->status);
        if ($request->filled('employee_id')) $query->where('employee_id', $request->employee_id);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('employee', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('employee_code', 'like', "%{$search}%");
            });
        }

        $salaries = $query->orderByDesc('year')->orderByDesc('month')->paginate($request->get('per_page', 15));

        $totals = [
            'total_gross'  => $query->sum('gross_salary'),
            'total_net'    => $query->sum('net_salary'),
            'total_count'  => $query->count(),
        ];

        return response()->json(['success' => true, 'data' => $salaries, 'totals' => $totals]);
    }

    public function calculate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month'        => 'required|integer|min:1|max:12',
            'year'         => 'required|integer|min:2020',
            'employee_ids' => 'nullable|array',
            'employee_ids.*' => 'exists:employees,id',
        ]);

        $results = $this->salaryService->calculateBulk(
            $validated['month'],
            $validated['year'],
            $validated['employee_ids'] ?? null
        );

        $success = array_filter($results, fn($r) => $r['status'] === 'success');
        $failed  = array_filter($results, fn($r) => $r['status'] === 'failed');

        return response()->json([
            'success'        => true,
            'message'        => 'تم احتساب الرواتب: ' . count($success) . ' موظف',
            'data'           => $results,
            'success_count'  => count($success),
            'failed_count'   => count($failed),
        ]);
    }

    public function calculateSingle(Request $request, $employeeId): JsonResponse
    {
        $validated = $request->validate([
            'month' => 'required|integer|min:1|max:12',
            'year'  => 'required|integer|min:2020',
        ]);

        $employee = Employee::findOrFail($employeeId);
        $salary   = $this->salaryService->calculate($employee, $validated['month'], $validated['year']);

        return response()->json([
            'success' => true,
            'message' => 'تم احتساب راتب ' . $employee->name . ' بنجاح',
            'data'    => $salary->load('components'),
        ]);
    }

    public function show($id): JsonResponse
    {
        $salary = Salary::with(['employee', 'components', 'approver'])->findOrFail($id);
        return response()->json(['success' => true, 'data' => $salary]);
    }

    public function recalculate($id): JsonResponse
    {
        $salary = Salary::with('employee')->findOrFail($id);
        if (!in_array($salary->status, ['draft', 'pending_approval', 'approved'], true)
            || $salary->payment_date !== null) {
            return response()->json([
                'success' => false,
                'message' => 'يمكن إعادة احتساب الراتب غير المصروف فقط',
            ], 422);
        }

        $trackedFields = [
            'base_salary', 'gross_salary', 'total_incentives', 'total_allowances',
            'total_commissions', 'total_deductions', 'total_advances', 'total_violations',
            'total_points_credit', 'total_points_debit', 'net_salary', 'status',
            'approved_by_id', 'approval_notes',
        ];
        $oldValues = $salary->only($trackedFields);

        $salary = DB::transaction(function () use ($salary, $trackedFields, $oldValues) {
            $salary = $this->salaryService->recalculateUnpaidSalary($salary);

            ActivityLog::create([
                'user_id'    => auth()->id(),
                'action'     => 'salary_recalculated',
                'description' => "إعادة احتساب راتب {$salary->employee->name} عن {$salary->month}/{$salary->year} وإعادته لمسودة",
                'model_type' => Salary::class,
                'model_id'   => $salary->id,
                'old_values' => $oldValues,
                'new_values' => $salary->only($trackedFields),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $salary;
        });

        return response()->json([
            'success' => true,
            'message' => 'تم إعادة احتساب الراتب كمسودة؛ يجب اعتماده من جديد',
            'data'    => $salary,
        ]);
    }

    public function approve(Request $request, $id): JsonResponse
    {
        $validated = $request->validate(['notes' => 'nullable|string']);

        $result = DB::transaction(function () use ($id, $validated) {
            $salary = Salary::whereKey($id)->lockForUpdate()->firstOrFail();

            if (!in_array($salary->status, ['draft', 'pending_approval'], true)) {
                return ['invalid_status' => true];
            }

            $mismatches = $this->breakdownService->mismatchedFields($salary);
            if ($mismatches !== []) {
                return ['stale_fields' => $mismatches];
            }

            $salary->update([
                'status'         => 'approved',
                'approved_by_id' => auth()->user()->employee_id ?? 1,
                'approval_notes' => $validated['notes'] ?? null,
            ]);

            return ['salary' => $salary->fresh()];
        });

        if (!empty($result['invalid_status'])) {
            return response()->json(['success' => false, 'message' => 'لا يمكن اعتماد هذا الراتب في حالته الحالية'], 422);
        }

        if (!empty($result['stale_fields'])) {
            return response()->json([
                'success' => false,
                'message' => 'تغيّرت بيانات الراتب بعد حسابه. أعد احتسابه ثم اعتمده.',
                'stale_fields' => $result['stale_fields'],
            ], 422);
        }

        return response()->json(['success' => true, 'message' => 'تم اعتماد الراتب بنجاح', 'data' => $result['salary']]);
    }

    public function pay(Request $request, $id): JsonResponse
    {
        // payment_method is genuinely optional: the UI's "صرف" button posts no body.
        // Default it instead of rejecting the disbursement with a 422.
        $validated = $request->validate([
            'payment_method' => 'nullable|in:cash,bank_transfer,check,instapay',
        ]);

        // status flip and advance consumption must be all-or-nothing: previously the
        // salary could end up 'paid' with no installment collected if the deduction
        // threw. The nested transaction becomes a savepoint under this one.
        $result = DB::transaction(function () use ($id, $validated) {
            $salary = Salary::whereKey($id)->lockForUpdate()->firstOrFail();

            if (! in_array($salary->status, ['approved', 'paid'], true)) {
                return ['invalid_status' => true];
            }

            $alreadyPaid = $salary->status === 'paid';
            if (!$alreadyPaid) {
                $mismatches = $this->breakdownService->mismatchedFields($salary);
                if ($mismatches !== []) {
                    return ['stale_fields' => $mismatches];
                }
            }

            $salary->update([
                'status'         => 'paid',
                'payment_method' => $validated['payment_method'] ?? $salary->payment_method ?? 'cash',
                'payment_date'   => $salary->payment_date ?? now(),
            ]);

            return [
                'already_paid' => $alreadyPaid,
                'deduction' => app(AdvanceDeductionService::class)->deductForSalary($salary->fresh()),
                'salary' => $salary->fresh(),
            ];
        });

        if (!empty($result['invalid_status'])) {
            return response()->json(['success' => false, 'message' => 'يجب اعتماد الراتب أولاً قبل الصرف'], 422);
        }

        if (!empty($result['stale_fields'])) {
            return response()->json([
                'success' => false,
                'message' => 'تغيّرت بيانات الراتب بعد حسابه. أعد احتسابه واعتماده قبل الصرف.',
                'stale_fields' => $result['stale_fields'],
            ], 422);
        }

        return response()->json([
            'success'  => true,
            'message'  => $result['already_paid'] ? 'تم صرف الراتب مسبقاً' : 'تم صرف الراتب بنجاح',
            'advances_deducted' => $result['deduction']['deducted'],
            'data'     => $result['salary'],
        ]);
    }

    public function bulkApprove(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'salary_ids' => 'required|array',
            'salary_ids.*' => 'exists:salaries,id',
        ]);

        $result = DB::transaction(function () use ($validated) {
            $salaries = Salary::whereIn('id', $validated['salary_ids'])
                ->whereIn('status', ['draft', 'pending_approval'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $staleIds = [];
            foreach ($salaries as $salary) {
                if ($this->breakdownService->mismatchedFields($salary) !== []) {
                    $staleIds[] = $salary->id;
                }
            }

            if ($staleIds !== []) {
                return ['stale_ids' => $staleIds];
            }

            foreach ($salaries as $salary) {
                $salary->update([
                    'status' => 'approved',
                    'approved_by_id' => auth()->user()->employee_id ?? 1,
                ]);
            }

            return ['count' => $salaries->count()];
        });

        if (!empty($result['stale_ids'])) {
            return response()->json([
                'success' => false,
                'message' => 'تغيّرت بيانات بعض الرواتب بعد حسابها. أعد احتسابها قبل الاعتماد.',
                'stale_salary_ids' => $result['stale_ids'],
            ], 422);
        }

        return response()->json(['success' => true, 'message' => "تم اعتماد {$result['count']} راتب بنجاح"]);
    }

    public function monthlySummary(Request $request): JsonResponse
    {
        $month = $request->get('month', now()->month);
        $year  = $request->get('year', now()->year);

        $salaries = Salary::where('month', $month)->where('year', $year)->with('employee')->get();

        $summary = [
            'month'             => $month,
            'year'              => $year,
            'total_employees'   => $salaries->count(),
            'total_base'        => $salaries->sum('base_salary'),
            'total_gross'       => $salaries->sum('gross_salary'),
            'total_incentives'  => $salaries->sum('total_incentives'),
            'total_allowances'  => $salaries->sum('total_allowances'),
            'total_commissions' => $salaries->sum('total_commissions'),
            'total_deductions'  => $salaries->sum('total_deductions'),
            'total_advances'    => $salaries->sum('total_advances'),
            'total_violations'  => $salaries->sum('total_violations'),
            'total_net'         => $salaries->sum('net_salary'),
            'by_status'         => $salaries->groupBy('status')->map->count(),
        ];

        return response()->json(['success' => true, 'data' => $summary]);
    }
}
