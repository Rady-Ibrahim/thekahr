<?php

namespace App\Http\Controllers\Api;

use App\Models\Deduction;
use App\Models\Salary;
use App\Http\Controllers\Api\Traits\RestrictToSubordinates;
use App\Services\SalaryDeductionSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DeductionController
{
    use RestrictToSubordinates;

    public function __construct(private SalaryDeductionSyncService $salarySync) {}

    public function index(Request $request): JsonResponse
    {
        $query = Deduction::with('employee');

        if ($request->filled('employee_id'))   $query->where('employee_id', $request->employee_id);
        if ($request->filled('status'))        $query->where('status', $request->status);
        if ($request->filled('deduction_type')) $query->where('deduction_type', $request->deduction_type);
        if ($request->filled('month'))         $query->where('month', $request->month);
        if ($request->filled('year'))          $query->where('year', $request->year);

        $this->scopeSubordinates($query);

        $deductions = $query->orderByDesc('created_at')->paginate($request->get('per_page', 15));

        return response()->json(['success' => true, 'data' => $deductions]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id'    => 'required|exists:employees,id',
            'month'          => 'required|integer|min:1|max:12',
            'year'           => 'required|integer|min:2020',
            'amount'         => 'required|numeric|min:0',
            'deduction_type' => 'required|string|max:100',
            'reason'         => 'nullable|string',
        ]);

        $this->validateSubordinate((int) $validated['employee_id']);

        $me = $this->getCurrentEmployee();
        $validated['applied_by_id'] = $me?->id;
        $validated['status']        = 'approved';

        [$deduction, $salary, $wasApproved] = DB::transaction(function () use ($validated) {
            $salary = $this->salarySync->lockSalaryForMutation(
                (int) $validated['employee_id'],
                (int) $validated['month'],
                (int) $validated['year']
            );
            $wasApproved = $salary?->status === 'approved';
            $deduction = Deduction::create($validated);
            $salary = $this->salarySync->synchronize($salary, "إضافة الخصم رقم {$deduction->id}");

            return [$deduction, $salary, $wasApproved];
        });

        return response()->json([
            'success' => true,
            'message' => $this->mutationMessage('تم إضافة الخصم بنجاح', $salary, $wasApproved),
            'data'    => $deduction->load('employee'),
            'salary'  => $this->salaryPayload($salary),
        ], 201);
    }

    public function show($id): JsonResponse
    {
        return response()->json(['success' => true, 'data' => Deduction::with(['employee', 'appliedBy'])->findOrFail($id)]);
    }

    public function approve($id): JsonResponse
    {
        [$salary, $wasApproved] = DB::transaction(function () use ($id) {
            $deduction = Deduction::whereKey($id)->lockForUpdate()->firstOrFail();

            if ($deduction->status === 'approved') {
                return [null, false];
            }

            $salary = $this->salarySync->lockSalaryForMutation(
                (int) $deduction->employee_id,
                (int) $deduction->month,
                (int) $deduction->year
            );
            $wasApproved = $salary?->status === 'approved';
            $deduction->update(['status' => 'approved']);
            $salary = $this->salarySync->synchronize($salary, "اعتماد الخصم رقم {$deduction->id}");

            return [$salary, $wasApproved];
        });

        return response()->json([
            'success' => true,
            'message' => $this->mutationMessage('تم اعتماد الخصم بنجاح', $salary, $wasApproved),
            'salary' => $this->salaryPayload($salary),
        ]);
    }

    public function reject($id): JsonResponse
    {
        [$salary, $wasApproved] = DB::transaction(function () use ($id) {
            $deduction = Deduction::whereKey($id)->lockForUpdate()->firstOrFail();
            $salary = null;
            $wasApproved = false;

            if ($deduction->status === 'approved') {
                $salary = $this->salarySync->lockSalaryForMutation(
                    (int) $deduction->employee_id,
                    (int) $deduction->month,
                    (int) $deduction->year
                );
                $wasApproved = $salary?->status === 'approved';
            }

            $deduction->update(['status' => 'rejected']);
            $salary = $this->salarySync->synchronize($salary, "رفض الخصم رقم {$deduction->id}");

            return [$salary, $wasApproved];
        });

        return response()->json([
            'success' => true,
            'message' => $this->mutationMessage('تم رفض الخصم', $salary, $wasApproved),
            'salary' => $this->salaryPayload($salary),
        ]);
    }

    public function destroy($id): JsonResponse
    {
        [$salary, $wasApproved] = DB::transaction(function () use ($id) {
            $deduction = Deduction::whereKey($id)->lockForUpdate()->firstOrFail();
            $salary = null;
            $wasApproved = false;

            if ($deduction->status === 'approved') {
                $salary = $this->salarySync->lockSalaryForMutation(
                    (int) $deduction->employee_id,
                    (int) $deduction->month,
                    (int) $deduction->year
                );
                $wasApproved = $salary?->status === 'approved';
            }

            $deduction->delete();
            $salary = $this->salarySync->synchronize($salary, "حذف الخصم رقم {$deduction->id}");

            return [$salary, $wasApproved];
        });

        return response()->json([
            'success' => true,
            'message' => $this->mutationMessage('تم حذف الخصم بنجاح', $salary, $wasApproved),
            'salary' => $this->salaryPayload($salary),
        ]);
    }

    private function mutationMessage(string $message, ?Salary $salary, bool $wasApproved): string
    {
        if (!$salary) {
            return $message;
        }

        return $wasApproved
            ? $message . ' وتم إعادة احتساب الراتب كمسودة؛ يجب اعتماده من جديد'
            : $message . ' وتم تحديث الراتب فورًا';
    }

    private function salaryPayload(?Salary $salary): ?array
    {
        if (!$salary) {
            return null;
        }

        return [
            'id' => $salary->id,
            'status' => $salary->status,
            'net_salary' => $salary->net_salary,
        ];
    }
}
