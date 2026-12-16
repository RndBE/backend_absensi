<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollRun extends Model
{
    /**
     * Status run yang slipnya bisa dilihat karyawan (kecuali slip yang ditahan), tetapi `locked`
     * hanya bila run itu sudah di-publish: HR sering me-lock run yang baru finalized untuk
     * diperiksa, dan slip tidak boleh muncul sebelum HR menekan Publish. Pakai
     * isVisibleToEmployees() / scopeVisibleToEmployees(), jangan konstanta ini saja.
     */
    public const EMPLOYEE_VISIBLE_STATUSES = ['published', 'locked'];

    /** Status run tempat slip boleh ditahan, dan slip yang ditahan boleh diedit/di-regenerate. */
    public const HOLDABLE_STATUSES = ['draft', 'finalized', 'published'];

    protected $fillable = [
        'company_id', 'period', 'status',
        'total_earning', 'total_deduction', 'total_net',
        'finalized_at', 'published_at', 'locked_at', 'created_by',
    ];

    /** Slip run ini sudah boleh dilihat karyawan: sudah di-publish, dan sesudahnya mungkin di-lock. */
    public function isVisibleToEmployees(): bool
    {
        return $this->status === 'published'
            || ($this->status === 'locked' && $this->published_at !== null);
    }

    public function scopeVisibleToEmployees(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('status', 'published')
            ->orWhere(fn (Builder $locked) => $locked->where('status', 'locked')->whereNotNull('published_at')));
    }

    protected function casts(): array
    {
        return [
            'total_earning' => 'decimal:2',
            'total_deduction' => 'decimal:2',
            'total_net' => 'decimal:2',
            'finalized_at' => 'datetime',
            'published_at' => 'datetime',
            'locked_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }

    public function details(): HasMany
    {
        return $this->hasMany(PayrollRunDetail::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(PayrollLog::class)->orderBy('created_at', 'desc');
    }
}
