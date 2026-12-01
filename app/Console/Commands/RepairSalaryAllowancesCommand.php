<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Allowance;
use App\Models\Salary;
use App\Models\SalaryComponentLog;
use App\Services\SalaryBreakdownService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RepairSalaryAllowancesCommand extends Command
{
    protected $signature = 'payroll:repair-allowances
                            {--apply : Actually write the changes (default is a dry run)}
                            {--backup= : Directory to dump the affected salary rows into}
                            {--month= : Restrict to a month (1-12)}
                            {--year= : Restrict to a year}
                            {--employee= : Restrict to an employee id}';

    protected $description = 'Repair repeated allowances and missing deductions in unpaid salaries';

    public function handle(SalaryBreakdownService $breakdownService): int
    {
        $apply = (bool) $this->option('apply');
        $month = $this->option('month') !== null ? filter_var($this->option('month'), FILTER_VALIDATE_INT) : null;
        $year = $this->option('year') !== null ? filter_var($this->option('year'), FILTER_VALIDATE_INT) : null;
        $employeeId = $this->option('employee') !== null ? filter_var($this->option('employee'), FILTER_VALIDATE_INT) : null;

        if (($month !== null && ($month === false || $month < 1 || $month > 12))
            || ($year !== null && ($year === false || $year < 2020))
            || ($employeeId !== null && ($employeeId === false || $employeeId < 1))) {
            $this->error('Provide valid filters: --month (1-12), --year (2020 or later), and --employee (positive id).');
            return self::INVALID;
        }

        $allowances = Allowance::query()->get()->keyBy('id');
        $salaries = Salary::query()
            ->with(['employee', 'components'])
            ->orderBy('year')
            ->orderBy('month')
            ->orderBy('id')
            ->get();

        $orphanPeriods = [];
        foreach ($salaries as $salary) {
            $period = ((int) $salary->year * 100) + (int) $salary->month;
            foreach ($salary->components as $component) {
                if ($component->component_type !== 'allowance' || $component->component_id === null) {
                    continue;
                }

                if ($allowances->has($component->component_id)) {
                    continue;
                }

                $key = $salary->employee_id . ':' . $component->component_id;
                $orphanPeriods[$key]['first_period'] = min(
                    $orphanPeriods[$key]['first_period'] ?? $period,
                    $period
                );
                $orphanPeriods[$key]['periods'][$period] = true;
            }
        }

        $rows = [];
        $unresolvedOrphans = [];
        foreach ($salaries as $salary) {
            if (($month !== null && (int) $salary->month !== $month)
                || ($year !== null && (int) $salary->year !== $year)
                || ($employeeId !== null && (int) $salary->employee_id !== $employeeId)) {
                continue;
            }

            $monthStart = Carbon::createFromDate((int) $salary->year, (int) $salary->month, 1)->startOfMonth();
            $repeatedLogs = [];
            $orphanRepeatedLogs = [];

            foreach ($salary->components as $component) {
                if ($component->component_type !== 'allowance' || $component->component_id === null) {
                    continue;
                }

                $allowance = $allowances->get($component->component_id);
                if ($allowance) {
                    if (!$allowance->recurring
                        && $allowance->end_date === null
                        && $allowance->start_date->lt($monthStart)) {
                        $repeatedLogs[] = $component;
                    }
                    continue;
                }

                $key = $salary->employee_id . ':' . $component->component_id;
                $period = ((int) $salary->year * 100) + (int) $salary->month;
                $occurrences = count($orphanPeriods[$key]['periods'] ?? []);

                if ($occurrences > 1 && $period > $orphanPeriods[$key]['first_period']) {
                    $orphanRepeatedLogs[] = $component;
                } elseif ($occurrences === 1) {
                    $unresolvedOrphans[] = [
                        'salary_id' => $salary->id,
                        'employee' => $salary->employee?->name,
                        'period' => sprintf('%04d-%02d', $salary->year, $salary->month),
                        'component_id' => $component->component_id,
                    ];
                }
            }

            $issueLogs = array_merge($repeatedLogs, $orphanRepeatedLogs);
            $remove = round((float) collect($issueLogs)->sum(fn (SalaryComponentLog $log) => (float) $log->amount), 2);
            $oldAllowances = round((float) $salary->total_allowances, 2);
            $oldGross = round((float) $salary->gross_salary, 2);
            $oldNet = round((float) $salary->net_salary, 2);
            $allowanceManualReview = $issueLogs !== [] && (
                $oldAllowances + 0.005 < $remove
                || $oldGross + 0.005 < $remove
                || $oldNet + 0.005 < $remove
            );
            $eligible = $salary->employee !== null
                && in_array($salary->status, ['draft', 'pending_approval', 'approved'], true)
                && $salary->payment_date === null;

            $expectedDeductions = null;
            $missingDeductionComponents = [];
            $deductionManualReview = false;
            if ($eligible && $salary->employee !== null) {
                $employeeSnapshot = clone $salary->employee;
                $employeeSnapshot->base_salary = $salary->base_salary;
                $breakdown = $breakdownService->build(
                    $employeeSnapshot,
                    (int) $salary->month,
                    (int) $salary->year
                );
                $totals = $breakdownService->reconcile($breakdown);
                $expectedDeductions = round((float) $totals['total_deductions'], 2);
                $deductionDeficit = round($expectedDeductions - (float) $salary->total_deductions, 2);

                if ($deductionDeficit > 0.01) {
                    $expectedComponents = array_values(array_filter(
                        $breakdown['components'],
                        fn (array $component) => in_array($component['type'], ['deduction', 'attendance_deduction'], true)
                    ));
                    $savedComponents = $salary->components
                        ->filter(fn (SalaryComponentLog $component) => in_array(
                            $component->component_type,
                            ['deduction', 'attendance_deduction'],
                            true
                        ))
                        ->all();
                    $missingDeductionComponents = $this->missingDeductionComponents(
                        $savedComponents,
                        $expectedComponents
                    );
                    $savedComponentTotal = round(
                        -(float) collect($savedComponents)->sum(fn (SalaryComponentLog $component) => (float) $component->amount),
                        2
                    );
                    $missingComponentTotal = round(
                        -(float) collect($missingDeductionComponents)->sum(fn (array $component) => (float) $component['amount']),
                        2
                    );
                    $deductionManualReview = abs($savedComponentTotal - (float) $salary->total_deductions) > 0.01
                        || abs($missingComponentTotal - $deductionDeficit) > 0.01;
                }
            }

            $repairAllowance = $issueLogs !== [] && !$allowanceManualReview;
            $repairDeductions = $expectedDeductions !== null
                && $expectedDeductions - (float) $salary->total_deductions > 0.01
                && !$deductionManualReview;
            if ($issueLogs === [] && !$repairDeductions && !$deductionManualReview) {
                continue;
            }

            $allowanceRemoval = $repairAllowance ? $remove : 0.0;
            $deductionIncrease = $repairDeductions
                ? round($expectedDeductions - (float) $salary->total_deductions, 2)
                : 0.0;
            $rows[] = [
                'salary_id' => $salary->id,
                'employee_id' => $salary->employee_id,
                'employee' => $salary->employee?->name,
                'period' => sprintf('%04d-%02d', $salary->year, $salary->month),
                'status' => $salary->status,
                'repeated_ids' => collect($repeatedLogs)->pluck('component_id')->unique()->values()->all(),
                'orphan_repeated_ids' => collect($orphanRepeatedLogs)->pluck('component_id')->unique()->values()->all(),
                'log_ids' => collect($issueLogs)->pluck('id')->all(),
                'remove' => $remove,
                'repair_allowance' => $repairAllowance,
                'allowance_manual_review' => $allowanceManualReview,
                'old_allowances' => $oldAllowances,
                'new_allowances' => round($oldAllowances - $allowanceRemoval, 2),
                'old_gross' => $oldGross,
                'new_gross' => round($oldGross - $allowanceRemoval, 2),
                'old_net' => $oldNet,
                'new_net' => max(0, round($oldNet - $allowanceRemoval - $deductionIncrease, 2)),
                'old_deductions' => round((float) $salary->total_deductions, 2),
                'expected_deductions' => $expectedDeductions,
                'new_deductions' => $repairDeductions
                    ? $expectedDeductions
                    : round((float) $salary->total_deductions, 2),
                'deduction_increase' => $deductionIncrease,
                'repair_deductions' => $repairDeductions,
                'deduction_manual_review' => $deductionManualReview,
                'deduction_components' => $repairDeductions ? $missingDeductionComponents : [],
                'old_components' => $salary->components->toArray(),
                'old_salary_fields' => $salary->only([
                    'base_salary', 'gross_salary', 'total_allowances', 'total_deductions',
                    'total_advances', 'total_violations', 'total_points_credit',
                    'total_points_debit', 'net_salary', 'status', 'approved_by_id', 'approval_notes',
                ]),
                'eligible' => $eligible,
            ];
        }

        $this->line('');
        $this->info('Scanning unpaid salaries for repeated allowances and missing deductions');
        $this->line($apply
            ? '  MODE: APPLY (eligible rows will be updated; paid rows are protected)'
            : '  MODE: DRY RUN - pass --apply to write');
        $this->line('');

        if ($rows === []) {
            $this->info('No allowance or deduction corrections were found.');
            $this->reportUnresolvedOrphans($unresolvedOrphans);
            return self::SUCCESS;
        }

        $this->table(
            ['id', 'employee', 'period', 'status', 'source repeats', 'deleted repeats', 'allowance remove', 'allowances was -> now', 'deductions saved -> now', 'current source deductions', 'net was -> now', 'action'],
            array_map(fn ($row) => [
                $row['salary_id'],
                $row['employee'] ?? $row['employee_id'],
                $row['period'],
                $row['status'],
                implode(', ', $row['repeated_ids']) ?: '-',
                implode(', ', $row['orphan_repeated_ids']) ?: '-',
                number_format($row['remove'], 2),
                number_format($row['old_allowances'], 2).' -> '.number_format($row['new_allowances'], 2),
                number_format($row['old_deductions'], 2).' -> '.number_format($row['new_deductions'], 2),
                $row['expected_deductions'] === null ? '-' : number_format($row['expected_deductions'], 2),
                number_format($row['old_net'], 2).' -> '.number_format($row['new_net'], 2),
                $this->rowAction($row),
            ], $rows)
        );

        $safeRows = array_values(array_filter(
            $rows,
            fn ($row) => $row['eligible'] && ($row['repair_allowance'] || $row['repair_deductions'])
        ));
        $skippedRows = count($rows) - count($safeRows);

        $this->line('');
        $this->info(sprintf(
            '%d salary row(s) need review or correction; %d eligible for automatic repair, %d skipped for payment or manual review.',
            count($rows),
            count($safeRows),
            $skippedRows
        ));
        $this->reportUnresolvedOrphans($unresolvedOrphans);

        if (!$apply) {
            $this->line('');
            $this->comment('Dry run. No data was changed. Re-run with --apply to write eligible corrections.');
            return self::SUCCESS;
        }

        if ($safeRows === []) {
            $this->info('Nothing safe to write.');
            return self::SUCCESS;
        }

        if (!$this->confirm('Back up and apply these payroll corrections now?', false)) {
            $this->line('Aborted. No data was changed.');
            return self::SUCCESS;
        }

        $backupPath = $this->backup($safeRows);
        if ($backupPath === null) {
            return self::FAILURE;
        }

        $applied = 0;
        $skipped = 0;

        DB::transaction(function () use ($safeRows, $breakdownService, &$applied, &$skipped) {
            foreach ($safeRows as $row) {
                $salary = Salary::with('components')
                    ->whereKey($row['salary_id'])
                    ->lockForUpdate()
                    ->first();

                if (!$salary
                    || !in_array($salary->status, ['draft', 'pending_approval', 'approved'], true)
                    || $salary->payment_date !== null
                    || !$salary->employee) {
                    $skipped++;
                    continue;
                }

                $issueLogs = $row['repair_allowance']
                    ? $salary->components()->whereIn('id', $row['log_ids'])->get()
                    : collect();
                if ($row['repair_allowance'] && $issueLogs->count() !== count($row['log_ids'])) {
                    $skipped++;
                    continue;
                }

                $remove = $row['repair_allowance']
                    ? round((float) $issueLogs->sum('amount'), 2)
                    : 0.0;
                $oldAllowances = round((float) $salary->total_allowances, 2);
                $oldGross = round((float) $salary->gross_salary, 2);
                $oldNet = round((float) $salary->net_salary, 2);

                if (($row['repair_allowance'] && ($oldAllowances + 0.005 < $remove
                    || $oldGross + 0.005 < $remove
                    || $oldNet + 0.005 < $remove))
                    || abs($oldAllowances - (float) $row['old_allowances']) > 0.01
                    || abs($oldGross - (float) $row['old_gross']) > 0.01
                    || abs($oldNet - (float) $row['old_net']) > 0.01
                    || abs((float) $salary->total_deductions - (float) $row['old_deductions']) > 0.01
                    || $salary->status !== $row['status']) {
                    $skipped++;
                    continue;
                }

                $deductionComponents = [];
                $missingDeductionComponentsToAdd = [];
                $newTotalDeductions = (float) $salary->total_deductions;
                $deductionIncrease = 0.0;
                if ($row['repair_deductions']) {
                    $employeeSnapshot = clone $salary->employee;
                    $employeeSnapshot->base_salary = $salary->base_salary;
                    $breakdown = $breakdownService->build(
                        $employeeSnapshot,
                        (int) $salary->month,
                        (int) $salary->year
                    );
                    $totals = $breakdownService->reconcile($breakdown);
                    $newTotalDeductions = round((float) $totals['total_deductions'], 2);
                    $deductionComponents = array_values(array_filter(
                        $breakdown['components'],
                        fn (array $component) => in_array($component['type'], ['deduction', 'attendance_deduction'], true)
                    ));
                    $existingDeductionComponents = $salary->components
                        ->filter(fn (SalaryComponentLog $component) => in_array(
                            $component->component_type,
                            ['deduction', 'attendance_deduction'],
                            true
                        ))
                        ->all();
                    $missingComponents = $this->missingDeductionComponents(
                        $existingDeductionComponents,
                        $deductionComponents
                    );
                    $deductionIncrease = round($newTotalDeductions - (float) $salary->total_deductions, 2);
                    $savedComponentTotal = round(
                        -(float) collect($existingDeductionComponents)->sum(fn (SalaryComponentLog $component) => (float) $component->amount),
                        2
                    );
                    $missingComponentTotal = round(
                        -(float) collect($missingComponents)->sum(fn (array $component) => (float) $component['amount']),
                        2
                    );

                    if ($missingComponents === null
                        || $deductionIncrease <= 0.01
                        || abs($savedComponentTotal - (float) $salary->total_deductions) > 0.01
                        || abs($missingComponentTotal - $deductionIncrease) > 0.01
                        || abs($deductionIncrease - (float) $row['deduction_increase']) > 0.01
                        || $this->normalizeDeductionComponents($missingComponents)
                            !== $this->normalizeDeductionComponents($row['deduction_components'])) {
                        $skipped++;
                        continue;
                    }
                    $missingDeductionComponentsToAdd = $missingComponents;
                }

                $trackedFields = [
                    'base_salary', 'gross_salary', 'total_allowances', 'total_deductions',
                    'total_advances', 'total_violations', 'total_points_credit',
                    'total_points_debit', 'net_salary', 'status', 'approved_by_id',
                    'approval_notes',
                ];
                $oldValues = $salary->only($trackedFields);
                $oldValues['components'] = $salary->components->toArray();
                $newStatus = in_array($salary->status, ['approved', 'pending_approval'], true)
                    ? 'draft'
                    : $salary->status;

                $salary->update([
                    'total_allowances' => round($oldAllowances - $remove, 2),
                    'gross_salary' => round($oldGross - $remove, 2),
                    'total_deductions' => $newTotalDeductions,
                    'net_salary' => max(0, round($oldNet - $remove - $deductionIncrease, 2)),
                    'status' => $newStatus,
                    'approved_by_id' => $newStatus === 'draft' ? null : $salary->approved_by_id,
                    'approval_notes' => $newStatus === 'draft' ? null : $salary->approval_notes,
                ]);
                if ($row['repair_allowance']) {
                    SalaryComponentLog::whereIn('id', $row['log_ids'])->delete();
                }
                foreach ($missingDeductionComponentsToAdd as $component) {
                    SalaryComponentLog::create([
                        'salary_id' => $salary->id,
                        'component_type' => $component['type'],
                        'component_name' => $component['name'],
                        'component_id' => $component['id'],
                        'amount' => $component['amount'],
                        'notes' => $component['reason'] ?? null,
                    ]);
                }

                $updated = $salary->fresh()->load('components');
                $newValues = $updated->only($trackedFields);
                $newValues['components'] = $updated->components->toArray();
                $employeeName = $updated->employee?->name ?? $updated->employee_id;
                $action = $row['repair_allowance'] && $row['repair_deductions']
                    ? 'salary_payroll_repaired'
                    : ($row['repair_deductions'] ? 'salary_deductions_repaired' : 'salary_allowance_repaired');

                ActivityLog::create([
                    'user_id' => auth()->id(),
                    'action' => $action,
                    'description' => "إصلاح مكونات البدلات والخصومات في راتب {$employeeName} عن {$updated->month}/{$updated->year}",
                    'model_type' => Salary::class,
                    'model_id' => $updated->id,
                    'old_values' => $oldValues,
                    'new_values' => $newValues,
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);

                $applied++;
            }
        });

        $this->line('');
        $this->info(sprintf('Repaired %d salary row(s); skipped %d row(s) that changed or became ineligible.', $applied, $skipped));
        $this->info("Backup written to: {$backupPath}");

        return self::SUCCESS;
    }

    private function reportUnresolvedOrphans(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $this->line('');
        $this->warn('Orphan allowance component(s) found only once; left unchanged for manual review:');
        $this->table(
            ['salary id', 'employee', 'period', 'missing allowance id'],
            array_map(fn ($row) => [
                $row['salary_id'],
                $row['employee'] ?? '-',
                $row['period'],
                $row['component_id'],
            ], $rows)
        );
    }

    private function rowAction(array $row): string
    {
        if (!$row['eligible']) {
            return 'SKIP (paid or ineligible)';
        }

        $actions = [];
        if ($row['repair_allowance']) {
            $actions[] = 'ALLOWANCES';
        } elseif ($row['allowance_manual_review']) {
            $actions[] = 'ALLOWANCE REVIEW';
        }

        if ($row['repair_deductions']) {
            $actions[] = 'DEDUCTIONS';
        } elseif ($row['deduction_manual_review']) {
            $actions[] = 'DEDUCTION REVIEW';
        }

        return $actions === [] ? 'MANUAL REVIEW' : implode(' + ', $actions);
    }

    private function missingDeductionComponents(array $savedComponents, array $expectedComponents): ?array
    {
        $expectedCounts = [];
        foreach ($expectedComponents as $component) {
            $key = $this->deductionComponentKey($component);
            $expectedCounts[$key] = ($expectedCounts[$key] ?? 0) + 1;
        }

        $savedCounts = [];
        foreach ($savedComponents as $component) {
            $key = $this->deductionComponentKey($component);
            $savedCounts[$key] = ($savedCounts[$key] ?? 0) + 1;
            if ($savedCounts[$key] > ($expectedCounts[$key] ?? 0)) {
                return null;
            }
        }

        $missing = [];
        foreach ($expectedComponents as $component) {
            $key = $this->deductionComponentKey($component);
            if (($savedCounts[$key] ?? 0) > 0) {
                $savedCounts[$key]--;
                continue;
            }
            $missing[] = $component;
        }

        return $missing;
    }

    private function deductionComponentKey(array|SalaryComponentLog $component): string
    {
        return json_encode($this->normalizeDeductionComponent($component), JSON_UNESCAPED_UNICODE);
    }

    private function normalizeDeductionComponents(array $components): array
    {
        $normalized = array_map(
            fn (array|SalaryComponentLog $component) => $this->normalizeDeductionComponent($component),
            $components
        );
        usort($normalized, fn (array $left, array $right) => strcmp(
            json_encode($left, JSON_UNESCAPED_UNICODE),
            json_encode($right, JSON_UNESCAPED_UNICODE)
        ));

        return $normalized;
    }

    private function normalizeDeductionComponent(array|SalaryComponentLog $component): array
    {
        $isModel = $component instanceof SalaryComponentLog;

        return [
            'type' => $isModel ? $component->component_type : $component['type'],
            'id' => $isModel ? $component->component_id : $component['id'],
            'name' => $isModel ? $component->component_name : $component['name'],
            'amount' => round((float) ($isModel ? $component->amount : $component['amount']), 2),
            'notes' => $isModel ? $component->notes : ($component['reason'] ?? null),
        ];
    }

    private function backup(array $rows): ?string
    {
        $dir = $this->option('backup') ?: storage_path('backups');

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->error("Could not create backup directory: {$dir}");
            return null;
        }

        $path = rtrim($dir, '/\\').DIRECTORY_SEPARATOR
            .'payroll_repairs_backup_'.now()->format('Ymd_His_u').'.json';
        $json = json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        if ($json === false || file_put_contents($path, $json) === false) {
            $this->error("Could not write salary backup: {$path}");
            return null;
        }

        return $path;
    }
}
