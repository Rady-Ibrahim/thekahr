<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Allowance extends Model
{
    protected $fillable = [
        'employee_id', 'applied_by_id', 'allowance_type', 'amount', 'start_date',
        'end_date', 'recurring', 'status', 'notes', 'reason'
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'start_date' => 'date',
        'end_date' => 'date',
        'recurring' => 'boolean',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'applied_by_id');
    }

    public function scopeForMonth(Builder $query, int $month, int $year): Builder
    {
        $monthStart = Carbon::createFromDate($year, $month, 1)->startOfMonth()->toDateString();
        $monthEnd = Carbon::createFromDate($year, $month, 1)->endOfMonth()->toDateString();

        return $query
            ->where('start_date', '<=', $monthEnd)
            ->where(function (Builder $query) use ($monthStart, $monthEnd) {
                $query
                    ->where(function (Builder $q) use ($monthStart) {
                        $q->where('recurring', true)
                            ->where(fn (Builder $q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $monthStart));
                    })
                    ->orWhere(function (Builder $q) use ($monthStart, $monthEnd) {
                        $q->where('recurring', false)
                            ->where(function (Builder $q) use ($monthStart, $monthEnd) {
                                $q->whereBetween('start_date', [$monthStart, $monthEnd])
                                    ->orWhere(fn (Builder $q) => $q->whereNotNull('end_date')->where('end_date', '>=', $monthStart));
                            });
                    });
            });
    }
}
