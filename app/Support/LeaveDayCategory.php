<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\LeaveRequest;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Sumber tunggal pemetaan jenis izin/cuti -> kategori, dipakai bersama oleh rekap
 * presensi, API, dan sinkronisasi ke DailyCloseApp.
 *
 * Pembedaan yang menentukan: hanya CUTI dan SAKIT membuat karyawan tidak bekerja
 * sehari penuh. WFH dan izin parsial (datang terlambat / pulang cepat) tetap hari
 * kerja — orangnya tetap masuk, jadi kewajiban laporan harian tetap berlaku dan
 * hari itu tidak boleh dikecualikan dari perhitungan apa pun yang berbasis "kerja".
 *
 * Menyamakan keempat kategori adalah salah hitung yang paling mudah terjadi:
 * orang yang cuma izin terlambat sejam ikut hilang dari daftar "belum lapor".
 */
class LeaveDayCategory
{
    public const CUTI = 'cuti';
    public const SAKIT = 'sakit';
    public const WFH = 'wfh';
    public const IZIN_PARSIAL = 'izin_parsial';

    /** Hanya dari kind(); for() tidak pernah mengembalikannya. */
    public const IZIN = 'izin';

    /**
     * Kategori sebuah pengajuan, atau null kalau tidak ada pengajuan.
     *
     * Urutan pemeriksaan mengikuti rekap presensi: izin parsial diperiksa lebih
     * dulu supaya nama tipe yang mengandung "sakit" sekalipun tidak menutupi fakta
     * bahwa izinnya cuma sebagian hari.
     */
    public static function for(?LeaveRequest $leave): ?string
    {
        if (! $leave) {
            return null;
        }

        if (AttendanceLateExcuse::isPartialDayLeave($leave)) {
            return self::IZIN_PARSIAL;
        }

        if (self::isSick($leave)) {
            return self::SAKIT;
        }

        if (AttendanceLateExcuse::isWfhLeave($leave)) {
            return self::WFH;
        }

        return self::CUTI;
    }

    /**
     * Cuti, izin, atau sakit, untuk memilih ikon dan gambar. Izin parsial dan izin sehari penuh
     * sama-sama "izin" di sini, jadi jangan dipakai untuk menghitung hari kerja — itu tugas for().
     */
    public static function kind(LeaveRequest $leave): string
    {
        $name = Str::lower((string) $leave->leaveType?->name);

        return match (true) {
            AttendanceLateExcuse::isPartialDayLeave($leave) => self::IZIN,
            self::isSick($leave) => self::SAKIT,
            // Jenis yang sudah dihapus ditampilkan sebagai "Izin".
            $name === '', Str::contains($name, ['izin', 'ijin']) && ! Str::contains($name, 'cuti') => self::IZIN,
            default => self::CUTI,
        };
    }

    public static function isSick(?LeaveRequest $leave): bool
    {
        $name = Str::lower((string) ($leave?->leaveType?->name ?? ''));

        return Str::contains($name, ['sakit', 'sick', 'medical']);
    }

    /**
     * Benar hanya kalau karyawan tidak bekerja sehari penuh (cuti atau sakit).
     * WFH dan izin parsial sengaja dijawab false — lihat catatan kelas.
     */
    public static function isFullDayAway(?LeaveRequest $leave): bool
    {
        return in_array(self::for($leave), [self::CUTI, self::SAKIT], true);
    }

    public static function label(?string $category): ?string
    {
        return match ($category) {
            self::CUTI => 'Cuti',
            self::SAKIT => 'Sakit',
            self::WFH => 'WFH',
            self::IZIN_PARSIAL => 'Izin Parsial',
            default => null,
        };
    }

    /**
     * Cuti/sakit sehari penuh yang sudah di-ACC pada satu tanggal, atau null. Kalau ada
     * beberapa yang bertumpuk, diambil yang berakhir paling akhir.
     */
    public static function fullDayAwayOn(Employee|int $employee, CarbonInterface|string $date): ?LeaveRequest
    {
        return self::approvedOn($date)
            ->where('employee_id', $employee instanceof Employee ? $employee->id : $employee)
            ->orderByDesc('end_date')
            ->get()
            ->first(fn (LeaveRequest $leave) => self::isFullDayAway($leave));
    }

    /**
     * ID semua karyawan yang cuti/sakit sehari penuh (sudah di-ACC) pada satu tanggal.
     *
     * @return Collection<int, int>
     */
    public static function fullDayAwayEmployeeIds(CarbonInterface|string $date): Collection
    {
        return self::approvedOn($date)
            ->get()
            ->filter(fn (LeaveRequest $leave) => self::isFullDayAway($leave))
            ->pluck('employee_id')
            ->unique()
            ->values();
    }

    /** Pengajuan yang sudah di-ACC dan mencakup tanggal itu, jenis apa pun. */
    private static function approvedOn(CarbonInterface|string $date): Builder
    {
        $dateString = self::startOfDay($date)->toDateString();

        return LeaveRequest::with('leaveType')
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $dateString)
            ->whereDate('end_date', '>=', $dateString);
    }

    /**
     * Tanggal (Y-m-d) dalam rentang saat karyawan tidak bekerja sehari penuh karena
     * cuti/sakit yang sudah di-ACC. Hasilnya unik dan terurut.
     *
     * @return list<string>
     */
    public static function fullDayAwayDates(
        Employee|int $employee,
        CarbonInterface|string $start,
        CarbonInterface|string $end
    ): array {
        $employeeId = $employee instanceof Employee ? $employee->id : (int) $employee;
        $periodStart = self::startOfDay($start);
        $periodEnd = self::startOfDay($end);

        if ($periodStart->gt($periodEnd)) {
            return [];
        }

        $leaves = LeaveRequest::with('leaveType')
            ->where('employee_id', $employeeId)
            ->where('status', 'approved')
            ->where('start_date', '<=', $periodEnd->toDateString())
            ->where('end_date', '>=', $periodStart->toDateString())
            ->get()
            ->filter(fn (LeaveRequest $leave) => self::isFullDayAway($leave));

        $dates = [];

        foreach ($leaves as $leave) {
            // Jangan pakai max()/min() Carbon di sini: keduanya bisa mengembalikan
            // instance $periodStart/$periodEnd itu sendiri, dan addDay() di bawah
            // akan menggeser tanggal periode milik pemanggil.
            $cursor = self::startOfDay($leave->start_date);
            if ($cursor->lt($periodStart)) {
                $cursor = $periodStart->copy();
            }

            $until = self::startOfDay($leave->end_date);
            if ($until->gt($periodEnd)) {
                $until = $periodEnd->copy();
            }

            while ($cursor->lte($until)) {
                $dates[$cursor->toDateString()] = true;
                $cursor->addDay();
            }
        }

        $dates = array_keys($dates);
        sort($dates);

        return $dates;
    }

    private static function startOfDay(CarbonInterface|string $date): Carbon
    {
        $carbon = $date instanceof CarbonInterface
            ? Carbon::instance($date)
            : Carbon::parse($date);

        return $carbon->copy()->startOfDay();
    }
}
