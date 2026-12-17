<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu titik Live Location yang dikirim aplikasi selama jam kerja. */
class AttendanceLocationPing extends Model
{
    protected $fillable = [
        'attendance_id', 'employee_id', 'latitude', 'longitude',
        'accuracy_meters', 'is_mocked', 'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'accuracy_meters' => 'decimal:2',
            'is_mocked' => 'boolean',
            'recorded_at' => 'datetime',
        ];
    }

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(Attendance::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** Bentuk ringkas untuk peta di admin. */
    public function toMapPoint(): array
    {
        return [
            'lat' => (float) $this->latitude,
            'lng' => (float) $this->longitude,
            'accuracy' => $this->accuracy_meters !== null ? (float) $this->accuracy_meters : null,
            'is_mocked' => (bool) $this->is_mocked,
            'recorded_at' => $this->recorded_at?->toIso8601String(),
            'time' => $this->recorded_at?->format('H:i'),
        ];
    }
}
