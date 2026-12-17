<?php

namespace App\Support;

use App\Models\Attendance;
use App\Models\AttendanceLocationPing;
use App\Models\OvertimeRequest;
use App\Models\Setting;
use App\Services\TravelDistance;
use Illuminate\Support\Carbon;

/**
 * Bukti lokasi untuk approver lembur: titik Live Location selama jam lembur yang diajukan.
 *
 * Pengajuan lembur biasanya dibuat beberapa hari sesudah lembur, sesudah karyawan clock out saat
 * selesai lembur. Ringkasan ini membantu approver mencocokkan jam yang diajukan dengan lokasi yang
 * benar-benar terekam. Ini bukti pendukung, bukan penentu: karyawan lapangan wajar di luar kantor.
 */
class OvertimeLocationEvidence
{
    /** Tidak ada presensi di tanggal lembur. */
    public const STATUS_NO_ATTENDANCE = 'no_attendance';

    /** Ada presensi tapi tidak ada titik di jam lembur (Live Location mati, app iPhone, HP offline). */
    public const STATUS_NO_POINTS = 'no_points';

    public const STATUS_OK = 'ok';

    /** Batas titik yang dikirim ke peta, supaya halaman tetap ringan. */
    public const MAX_MAP_POINTS = 200;

    /**
     * Null bila tabel Live Location belum dimigrasi.
     *
     * @return array{status: string, show: bool, attendance_id: ?int, window_start: ?string, window_end: ?string,
     *     clock_out: ?string, total: int, inside_office: int, outside_office: int, mocked: int,
     *     first_time: ?string, last_time: ?string, summary: string, office: ?array, points: array}|null
     */
    public static function for(OvertimeRequest $overtime): ?array
    {
        if (! LiveLocation::tableReady()) {
            return null;
        }

        $attendance = Attendance::with('employee')
            ->where('employee_id', $overtime->employee_id)
            ->where('date', $overtime->date->toDateString())
            ->first();

        if (! $attendance || ! $attendance->clock_in) {
            return self::result(self::STATUS_NO_ATTENDANCE, null, null, null, collect(), 'Tidak ada presensi di tanggal lembur ini.');
        }

        [$start, $end] = self::window($overtime, $attendance);

        $points = $attendance->locationPings()
            ->where('recorded_at', '>=', $start)
            ->where('recorded_at', '<=', $end)
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get();

        if ($points->isEmpty()) {
            return self::result(self::STATUS_NO_POINTS, $attendance, $start, $end, $points,
                'Tidak ada titik Live Location antara '.$start->format('H:i').'–'.$end->format('H:i').' (Live Location mati, HP offline, atau aplikasi ditutup).');
        }

        return self::result(self::STATUS_OK, $attendance, $start, $end, $points, '');
    }

    /**
     * Rentang jam lembur yang diperiksa.
     * - Hari libur: jam mulai rencana (atau clock in) sampai clock out (atau jam selesai rencana).
     * - Hari kerja: jam pulang jadwal (atau clock in bila tanpa jadwal) sampai clock out.
     * Belum clock out: sampai sekarang.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private static function window(OvertimeRequest $overtime, Attendance $attendance): array
    {
        $date = $attendance->date->toDateString();
        $clockIn = LiveLocation::clockInAt($attendance);

        if ($overtime->overtime_type === 'holiday') {
            $start = $overtime->planned_start ? Carbon::parse($date.' '.$overtime->planned_start) : $clockIn->copy();
        } elseif ((int) $overtime->post_shift_duration === 0 && (int) $overtime->pre_shift_duration > 0) {
            // Lembur sebelum jam masuk saja: dari clock in selama durasinya.
            return [$clockIn->copy(), $clockIn->copy()->addMinutes((int) $overtime->pre_shift_duration)];
        } else {
            $start = ($attendance->employee ? AttendanceOpenShift::scheduledEnd($attendance->employee, $attendance->date) : null)
                ?? $clockIn->copy();
        }

        if ($attendance->clock_out) {
            $end = Carbon::parse($date.' '.$attendance->clock_out);
            // Clock out lewat tengah malam (shift malam, lembur panjang).
            if ($end->lte($clockIn)) {
                $end->addDay();
            }
        } elseif ($overtime->overtime_type === 'holiday' && $overtime->planned_end) {
            $end = Carbon::parse($date.' '.$overtime->planned_end);
            if ($end->lte($start)) {
                $end->addDay();
            }
        } else {
            $end = now()->min(LiveLocation::sessionDeadline($attendance));
        }

        if ($end->lt($start)) {
            $end = $start->copy();
        }

        return [$start, $end];
    }

    private static function result(string $status, ?Attendance $attendance, ?Carbon $start, ?Carbon $end, $points, string $summary): array
    {
        $office = self::office();
        $inside = 0;
        $mocked = 0;

        $mapPoints = $points->map(function (AttendanceLocationPing $ping) use ($office, &$inside, &$mocked) {
            $point = $ping->toMapPoint();
            $point['inside_office'] = $office !== null
                && TravelDistance::haversineKm($office['lat'], $office['lng'], $point['lat'], $point['lng']) * 1000 <= $office['radius'];
            $inside += $point['inside_office'] ? 1 : 0;
            $mocked += $point['is_mocked'] ? 1 : 0;

            return $point;
        });

        $total = $points->count();
        $first = $points->first()?->recorded_at;
        $last = $points->last()?->recorded_at;

        if ($status === self::STATUS_OK) {
            $summary = $first->format('H:i').'–'.$last->format('H:i').' · '.$total.' titik';
            if ($office) {
                $summary .= $inside === $total
                    ? ' · semua dalam radius kantor'
                    : ' · '.($total - $inside).' titik di luar radius kantor';
            }
            if ($mocked > 0) {
                $summary .= ' · '.$mocked.' titik Fake GPS';
            }
        }

        return [
            'status' => $status,
            // Tampilkan bila ada titik, atau Live Location sedang dipakai (supaya "tidak ada titik"
            // tidak memenuhi kartu selama fiturnya belum dinyalakan).
            'show' => $status === self::STATUS_OK || LiveLocation::enabled(),
            'attendance_id' => $attendance?->id,
            'window_start' => $start?->format('H:i'),
            'window_end' => $end?->format('H:i'),
            'clock_out' => $attendance?->clock_out ? substr($attendance->clock_out, 0, 5) : null,
            'total' => $total,
            'inside_office' => $inside,
            'outside_office' => $office ? $total - $inside : 0,
            'mocked' => $mocked,
            'first_time' => $first?->format('H:i'),
            'last_time' => $last?->format('H:i'),
            'summary' => $summary,
            'office' => $office,
            'points' => self::thin($mapPoints->values()->all()),
        ];
    }

    /** Titik kantor dari Pengaturan Presensi; null bila belum diisi. */
    private static function office(): ?array
    {
        $lat = (float) Setting::getValue('office_latitude', '0');
        $lng = (float) Setting::getValue('office_longitude', '0');
        if ($lat == 0.0 && $lng == 0.0) {
            return null;
        }

        return ['lat' => $lat, 'lng' => $lng, 'radius' => (int) Setting::getValue('office_radius_meters', '100')];
    }

    /** Ambil titik merata bila terlalu banyak; titik pertama dan terakhir selalu ikut. */
    private static function thin(array $points): array
    {
        $count = count($points);
        if ($count <= self::MAX_MAP_POINTS) {
            return $points;
        }

        $step = ($count - 1) / (self::MAX_MAP_POINTS - 1);
        $picked = [];
        for ($i = 0; $i < self::MAX_MAP_POINTS; $i++) {
            $picked[] = $points[(int) round($i * $step)];
        }

        return $picked;
    }
}
