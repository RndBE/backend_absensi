<?php

namespace App\Support;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Notification;
use App\Models\OvertimeRequest;
use App\Models\Setting;
use App\Services\FcmService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Live Location: setelah clock in, aplikasi Android mengirim titik lokasi karyawan secara berkala
 * sampai clock out. HR melihat posisi terakhir dan jejaknya di halaman Realtime Presensi.
 *
 * Hanya berjalan selama jam kerja: titik hanya diterima untuk presensi yang sudah clock in dan
 * belum clock out.
 */
class LiveLocation
{
    public const KEY_ENABLED = 'live_location_enabled';

    public const KEY_INTERVAL = 'live_location_interval_minutes';

    public const DEFAULT_INTERVAL = 10;

    public const MIN_INTERVAL = 5;

    public const MAX_INTERVAL = 60;

    /** Batas titik per kiriman (aplikasi biasanya mengirim satu). */
    public const MAX_POINTS_PER_REQUEST = 50;

    /** Jam HP boleh meleset sedikit dari jam server. */
    public const CLOCK_TOLERANCE_MINUTES = 5;

    public const STATUS_LIVE = 'live';

    public const STATUS_STALE = 'stale';

    public const STATUS_ENDED = 'ended';

    public const STATUS_NONE = 'none';

    /**
     * Belum clock out padahal sudah lewat jam pulang + GRACE_HOURS: bisa lembur (pengajuannya
     * biasanya menyusul) atau lupa clock out. Titik tetap diterima sampai batas MAX_SESSION_HOURS.
     */
    public const STATUS_OFF_HOURS = 'off_hours';

    /** Pengingat clock out dikirim sekian jam sesudah jam pulang jadwal. */
    public const GRACE_HOURS = 2;

    /** Jam pengingat bila jadwal pulangnya tidak diketahui: clock in + sekian jam. */
    public const FALLBACK_HOURS = 12;

    /**
     * Batas keras pelacakan sejak clock in, untuk yang lupa clock out. 16 jam = dobel shift.
     * Lembur yang diajukan di muka dan lebih panjang dari ini tetap diikuti.
     */
    public const MAX_SESSION_HOURS = 16;

    /** Pengajuan lembur yang ikut menggeser jam pengingat dan batas (yang ditolak tidak). */
    public const OVERTIME_STATUSES = ['pending', 'approved'];

    /** Jenis notifikasi pengingat clock out (satu per presensi). */
    public const REMINDER_TYPE = 'clockout_reminder';

    private static ?bool $tableReady = null;

    /** Tabel titik sudah dimigrasi; halaman admin tetap jalan sebelum migrasi dijalankan. */
    public static function tableReady(): bool
    {
        return self::$tableReady ??= Schema::hasTable('attendance_location_pings');
    }

    public static function enabled(): bool
    {
        return Setting::getValue(self::KEY_ENABLED, '0') === '1';
    }

    /** Interval kirim titik dalam menit, selalu di antara batas bawah dan atas. */
    public static function intervalMinutes(): int
    {
        $value = (int) Setting::getValue(self::KEY_INTERVAL, (string) self::DEFAULT_INTERVAL);
        if ($value <= 0) {
            $value = self::DEFAULT_INTERVAL;
        }

        return max(self::MIN_INTERVAL, min(self::MAX_INTERVAL, $value));
    }

    /**
     * Semua karyawan dilacak kecuali role superadmin dan job level 1 (Direktur, lihat
     * LeaveApprovalChain::DIRECTOR_LEVEL).
     */
    public static function tracksEmployee(?Employee $employee): bool
    {
        if (! $employee) {
            return false;
        }

        return $employee->role !== self::EXCLUDED_ROLE
            && (int) $employee->job_level !== self::EXCLUDED_JOB_LEVEL;
    }

    public const EXCLUDED_ROLE = 'superadmin';

    public const EXCLUDED_JOB_LEVEL = LeaveApprovalChain::DIRECTOR_LEVEL;

    /**
     * Pengaturan yang dibaca aplikasi (dari attendance/settings dan dashboard). Untuk karyawan
     * yang tidak dilacak, Live Location selalu tampil mati supaya aplikasinya tidak menyala.
     */
    public static function appSettings(?Employee $employee): array
    {
        return [
            'live_location_enabled' => self::enabled() && self::tracksEmployee($employee),
            'live_location_interval_minutes' => self::intervalMinutes(),
        ];
    }

    /**
     * Presensi yang sedang berjalan (sudah clock in, belum clock out). Presensi kemarin ikut
     * dihitung untuk shift malam; yang lebih lama dianggap lupa clock out dan tidak dilacak.
     */
    public static function openAttendanceFor(Employee $employee, ?Carbon $now = null): ?Attendance
    {
        $now ??= now();

        return Attendance::where('employee_id', $employee->id)
            ->whereNotNull('clock_in')
            ->whereNull('clock_out')
            ->where('date', '>=', $now->copy()->subDay()->toDateString())
            ->where('date', '<=', $now->toDateString())
            ->latest('date')
            ->first();
    }

    public static function clockInAt(Attendance $attendance): Carbon
    {
        return Carbon::parse($attendance->date->toDateString().' '.$attendance->clock_in);
    }

    /**
     * Batas keras pelacakan: clock in + MAX_SESSION_HOURS, atau jam pengingat bila lebih lambat
     * (lembur panjang yang diajukan di muka). Sesudah ini titik ditolak dan aplikasi berhenti.
     */
    public static function sessionDeadline(Attendance $attendance): Carbon
    {
        return self::clockInAt($attendance)->addHours(self::MAX_SESSION_HOURS)->max(self::reminderAt($attendance));
    }

    /**
     * Saat karyawan yang belum clock out diingatkan dan statusnya di admin jadi "Lewat jam pulang":
     * jam pulang jadwal (atau jam selesai lembur yang diajukan, mana yang lebih lambat) +
     * GRACE_HOURS. Shift malam ikut ke pagi berikutnya. Tanpa jadwal, hari libur, atau jadwal yang
     * sudah lewat saat clock in (lembur di luar jadwal): clock in + FALLBACK_HOURS.
     */
    public static function reminderAt(Attendance $attendance): Carbon
    {
        $clockIn = self::clockInAt($attendance);
        $employee = $attendance->employee;
        $end = $employee ? AttendanceOpenShift::scheduledEnd($employee, $attendance->date) : null;

        $deadline = $end?->copy()->addHours(self::GRACE_HOURS);
        if (! $deadline || $deadline->lte($clockIn)) {
            $deadline = $clockIn->copy()->addHours(self::FALLBACK_HOURS);
        }

        // Lembur memperpanjang batas, kalau selesainya lebih lambat dari batas biasa.
        $overtimeEnd = self::overtimeEnd($attendance, $end);
        if ($overtimeEnd) {
            $deadline = $deadline->max($overtimeEnd->copy()->addHours(self::GRACE_HOURS));
        }

        return $deadline;
    }

    /**
     * Jam selesai lembur yang diajukan untuk tanggal presensi ini, baik yang masih menunggu
     * persetujuan (lembur sering baru disetujui sesudah dikerjakan) maupun yang sudah disetujui.
     * Pengajuan yang ditolak tidak dihitung.
     *
     * - Hari libur: jam selesai yang direncanakan (besoknya bila melewati tengah malam).
     * - Hari kerja: jam pulang jadwal + durasi lembur sesudah jam pulang.
     */
    private static function overtimeEnd(Attendance $attendance, ?Carbon $scheduledEnd): ?Carbon
    {
        if (! Schema::hasTable('overtime_requests')) {
            return null;
        }

        $date = $attendance->date->toDateString();
        $latest = null;

        $requests = OvertimeRequest::where('employee_id', $attendance->employee_id)
            ->where('date', $date)
            ->whereIn('status', self::OVERTIME_STATUSES)
            ->get();

        foreach ($requests as $request) {
            $end = null;

            if ($request->overtime_type === 'holiday') {
                if ($request->planned_end) {
                    $end = Carbon::parse($date.' '.$request->planned_end);
                    if ($request->planned_start && $end->lte(Carbon::parse($date.' '.$request->planned_start))) {
                        $end->addDay();
                    }
                }
            } elseif ($scheduledEnd) {
                $pre = (int) ($request->pre_shift_duration ?? 0);
                $minutes = max(
                    (int) ($request->post_shift_duration ?? 0),
                    (int) ($request->approved_duration ?? $request->total_duration ?? 0) - $pre
                );
                if ($minutes > 0) {
                    $end = $scheduledEnd->copy()->addMinutes($minutes);
                }
            }

            if ($end && (! $latest || $end->gt($latest))) {
                $latest = $end;
            }
        }

        return $latest;
    }

    public static function pastDeadline(Attendance $attendance, ?Carbon $now = null): bool
    {
        return ($now ?? now())->gt(self::sessionDeadline($attendance));
    }

    /**
     * Kirim pengingat clock out sekali per presensi (in-app + push), dipicu kiriman lokasi dari
     * aplikasi, jadi tidak bergantung job terjadwal.
     */
    public static function remindClockOutOnce(Attendance $attendance, Employee $employee): bool
    {
        if (! Schema::hasTable('notifications')) {
            return false;
        }

        $already = Notification::where('employee_id', $employee->id)
            ->where('type', self::REMINDER_TYPE)
            ->where('reference_type', Attendance::class)
            ->where('reference_id', $attendance->id)
            ->exists();
        if ($already) {
            return false;
        }

        $notification = Notification::create([
            'employee_id' => $employee->id,
            'title' => 'Belum clock out',
            'message' => 'Jam kerjamu sudah lewat tapi belum clock out. Kalau masih lembur, abaikan pesan ini dan clock out saat selesai.',
            'type' => self::REMINDER_TYPE,
            'reference_type' => Attendance::class,
            'reference_id' => $attendance->id,
        ]);

        // Push gagal tidak boleh menggagalkan kiriman lokasi; notifikasi in-app sudah tersimpan.
        try {
            FcmService::sendToEmployee($employee, $notification->title, $notification->message, [
                'type' => self::REMINDER_TYPE,
                'reference_type' => 'attendance',
                'reference_id' => (string) $attendance->id,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return true;
    }

    /**
     * Status posisi terakhir untuk HR:
     * - live: titik terakhir masih baru (paling lama 2x interval);
     * - stale: belum clock out tapi lama tidak ada titik (HP offline, GPS mati, app dimatikan);
     * - ended: sudah clock out;
     * - off_hours: belum clock out tapi sudah lewat batas jam kerja (kemungkinan lupa clock out);
     * - none: belum ada titik sama sekali.
     */
    public static function status(?Carbon $lastRecordedAt, bool $clockedOut, ?Carbon $now = null, ?Carbon $deadline = null): string
    {
        if ($clockedOut) {
            return self::STATUS_ENDED;
        }
        if (! $lastRecordedAt) {
            return self::STATUS_NONE;
        }

        $now ??= now();
        if ($deadline && $now->gt($deadline)) {
            return self::STATUS_OFF_HOURS;
        }
        $staleAfter = self::intervalMinutes() * 2;

        return $lastRecordedAt->diffInMinutes($now, false) > $staleAfter
            ? self::STATUS_STALE
            : self::STATUS_LIVE;
    }
}
