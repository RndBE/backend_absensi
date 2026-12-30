<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Acara kantor di Kalender karyawan.
 *
 * Acara bisa berulang (setiap minggu, bulan, atau tahun). Satu baris mewakili semua ulangannya:
 * start_date..end_date adalah ulangan pertama, ulangan berikutnya digeser sejauh periodenya dengan
 * lama acara yang sama. Ulangan mingguan dan bulanan yang jatuh di hari libur dilewati; ulangan
 * tahunan (mis. ulang tahun kantor) tetap tampil.
 */
class CompanyEvent extends Model
{
    public const REPEATS = [
        'weekly' => 'Setiap minggu',
        'monthly' => 'Setiap bulan',
        'yearly' => 'Setiap tahun',
    ];

    /** Lama acara paling panjang (hari) per pengulangan, supaya ulangan tidak saling tumpang tindih. */
    public const MAX_DAYS = ['weekly' => 7, 'monthly' => 28, 'yearly' => 365];

    /** Ulangan yang dilewati bila mulai di hari libur. */
    private const SKIP_ON_HOLIDAY = ['weekly', 'monthly'];

    protected $fillable = [
        'company_id', 'title', 'start_date', 'end_date', 'start_time', 'end_time',
        'repeat', 'repeat_until', 'location', 'description', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'repeat_until' => 'date',
        ];
    }

    /**
     * Acara yang mungkin punya ulangan di rentang itu. Acara berulang disaring kasar di sini;
     * tanggal persisnya dihitung occurrencesBetween().
     */
    public function scopeOverlapping(Builder $query, Carbon $start, Carbon $end): Builder
    {
        return $query
            ->whereDate('start_date', '<=', $end->toDateString())
            ->where(function (Builder $query) use ($start) {
                $query->where(fn (Builder $once) => $once
                    ->whereNull('repeat')
                    ->whereDate('end_date', '>=', $start->toDateString()))
                    ->orWhere(fn (Builder $repeating) => $repeating
                        ->whereNotNull('repeat')
                        ->where(fn (Builder $until) => $until
                            ->whereNull('repeat_until')
                            // Ulangan terakhir bisa mulai sampai setahun sebelum rentang dan masih berlangsung.
                            ->orWhereDate('repeat_until', '>=', $start->copy()->subYear()->toDateString())));
            });
    }

    public function isMultiDay(): bool
    {
        return ! $this->start_date->isSameDay($this->end_date);
    }

    public function isRepeating(): bool
    {
        return isset(self::REPEATS[$this->repeat ?? '']);
    }

    /** Selisih hari antara tanggal mulai dan selesai satu ulangan (0 = acara satu hari). */
    public function lengthInDays(): int
    {
        return (int) round($this->start_date->copy()->startOfDay()->diffInDays($this->end_date->copy()->startOfDay(), true));
    }

    /**
     * Ulangan yang menyentuh rentang tanggal itu, urut dari yang paling awal.
     *
     * @param  array<string, mixed>  $holidayDates  tanggal libur 'Y-m-d' sebagai kunci
     * @return list<array{0: Carbon, 1: Carbon}> pasangan tanggal mulai dan selesai
     */
    public function occurrencesBetween(Carbon $from, Carbon $to, array $holidayDates = []): array
    {
        $result = [];

        foreach ($this->occurrencesFrom($from, $holidayDates) as $occurrence) {
            if ($occurrence[0]->gt($to)) {
                break;
            }
            $result[] = $occurrence;
        }

        return $result;
    }

    /**
     * Ulangan pertama yang belum selesai pada tanggal itu, atau null bila sudah tidak ada lagi.
     *
     * @param  array<string, mixed>  $holidayDates
     * @return array{0: Carbon, 1: Carbon}|null
     */
    public function nextOccurrence(Carbon $today, array $holidayDates = []): ?array
    {
        foreach ($this->occurrencesFrom($today, $holidayDates) as $occurrence) {
            return $occurrence;
        }

        return null;
    }

    /** Acara yang sudah selesai seluruhnya, termasuk semua ulangannya. */
    public function isOver(Carbon $today): bool
    {
        return $this->nextOccurrence($today) === null;
    }

    /**
     * Ulangan yang selesai pada atau sesudah $from, urut maju, berhenti di repeat_until.
     *
     * @param  array<string, mixed>  $holidayDates
     * @return \Generator<int, array{0: Carbon, 1: Carbon}>
     */
    private function occurrencesFrom(Carbon $from, array $holidayDates): \Generator
    {
        $from = $from->copy()->startOfDay();
        $length = $this->lengthInDays();

        if (! $this->isRepeating()) {
            if ($this->end_date->copy()->startOfDay()->gte($from)) {
                yield [$this->start_date->copy()->startOfDay(), $this->end_date->copy()->startOfDay()];
            }

            return;
        }

        $skipHolidays = in_array($this->repeat, self::SKIP_ON_HOLIDAY, true);
        $until = $this->repeat_until?->copy()->startOfDay();

        // Mulai satu periode sebelum $from: ulangan itu bisa masih berlangsung pada $from.
        // Batas putaran hanya pengaman; acara tanpa repeat_until berhenti di pemanggilnya.
        $firstIndex = $this->periodsBefore($from);
        for ($index = $firstIndex; $index < $firstIndex + 2000; $index++) {
            $start = $this->occurrenceStart($index);
            if ($until !== null && $start->gt($until)) {
                return;
            }

            $end = $start->copy()->addDays($length);
            if ($end->lt($from) || ($skipHolidays && isset($holidayDates[$start->toDateString()]))) {
                continue;
            }

            yield [$start, $end];
        }
    }

    /** Nomor ulangan satu periode sebelum tanggal itu (0 = ulangan pertama). */
    private function periodsBefore(Carbon $date): int
    {
        $first = $this->start_date->copy()->startOfDay();
        if ($date->lte($first)) {
            return 0;
        }

        $periods = match ($this->repeat) {
            'weekly' => intdiv((int) round($first->diffInDays($date, true)), 7),
            'monthly' => ($date->year - $first->year) * 12 + $date->month - $first->month,
            default => $date->year - $first->year,
        };

        return max(0, $periods - 1);
    }

    /** Tanggal mulai ulangan ke-n, dihitung dari ulangan pertama supaya tanggal 31 tidak bergeser. */
    private function occurrenceStart(int $index): Carbon
    {
        $first = $this->start_date->copy()->startOfDay();

        return match ($this->repeat) {
            'weekly' => $first->addWeeks($index),
            // Tanggal yang tidak ada di bulan/tahun itu (31, 29 Februari) jatuh di hari terakhirnya.
            'monthly' => $first->addMonthsNoOverflow($index),
            default => $first->addYearsNoOverflow($index),
        };
    }

    /** "Setiap Senin", "Setiap tanggal 15", "Setiap 15 Maret"; null bila tidak berulang. */
    public function repeatLabel(): ?string
    {
        if (! $this->isRepeating()) {
            return null;
        }

        $first = $this->start_date->copy()->locale('id');
        $label = match ($this->repeat) {
            'weekly' => 'Setiap '.$first->translatedFormat('l'),
            'monthly' => 'Setiap tanggal '.$first->format('j'),
            default => 'Setiap '.$first->translatedFormat('j F'),
        };

        return $this->repeat_until
            ? $label.' sampai '.$this->repeat_until->copy()->locale('id')->translatedFormat('j F Y')
            : $label;
    }

    /** Keterangan jam untuk satu tanggal acara; hari di tengah acara panjang selalu sehari penuh. */
    public function timeLabelOn(Carbon $date, ?Carbon $occurrenceStart = null, ?Carbon $occurrenceEnd = null): string
    {
        $start = $date->isSameDay($occurrenceStart ?? $this->start_date) ? self::shortTime($this->start_time) : null;
        $end = $date->isSameDay($occurrenceEnd ?? $this->end_date) ? self::shortTime($this->end_time) : null;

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

    /**
     * Tanggal libur perusahaan di rentang itu, sebagai kunci 'Y-m-d', untuk melewati ulangan.
     *
     * @return array<string, true>
     */
    public static function holidayDates(int $companyId, Carbon $from, Carbon $to): array
    {
        return Holiday::where('company_id', $companyId)
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->pluck('date')
            ->mapWithKeys(fn ($date) => [Carbon::parse($date)->toDateString() => true])
            ->all();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }
}
