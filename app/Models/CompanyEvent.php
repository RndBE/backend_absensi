<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** Acara kantor di Kalender karyawan. */
class CompanyEvent extends Model
{
    protected $fillable = [
        'company_id', 'title', 'start_date', 'end_date', 'start_time', 'end_time',
        'location', 'description', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    /** Acara yang menyentuh rentang tanggal itu, termasuk yang mulai sebelum atau selesai sesudahnya. */
    public function scopeOverlapping(Builder $query, Carbon $start, Carbon $end): Builder
    {
        return $query
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString());
    }

    public function isMultiDay(): bool
    {
        return ! $this->start_date->isSameDay($this->end_date);
    }

    /** Keterangan jam untuk satu tanggal acara; hari di tengah acara panjang selalu sehari penuh. */
    public function timeLabelOn(Carbon $date): string
    {
        $start = $date->isSameDay($this->start_date) ? self::shortTime($this->start_time) : null;
        $end = $date->isSameDay($this->end_date) ? self::shortTime($this->end_time) : null;

        return match (true) {
            $start !== null && $end !== null => "$start - $end",
            $start !== null => "Mulai $start",
            $end !== null => "Sampai $end",
            default => 'Sepanjang hari',
        };
    }

    public static function shortTime(?string $time): ?string
    {
        return $time ? substr($time, 0, 5) : null;
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }
}
