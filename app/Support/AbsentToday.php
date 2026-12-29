<?php

namespace App\Support;

use App\Models\Employee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Siapa yang "tidak hadir" hari ini di beranda aplikasi. Dashboard admin sengaja tidak memakai
 * aturan ini: di sana semua karyawan aktif yang belum clock-in tetap dihitung.
 *
 * Yang dihitung hanya karyawan aktif yang dijadwalkan MASUK hari ini tetapi belum clock-in,
 * termasuk yang sedang cuti, izin, atau sakit: daftarnya menjawab siapa yang tidak ada di tempat.
 * Tidak dihitung:
 * - akun sistem (superadmin, akun demo Apple) dan komisaris/direksi;
 * - yang jadwalnya OFF, tanggal merah tanpa jadwal khusus, atau belum punya jadwal sama sekali.
 */
class AbsentToday
{
    /**
     * @param  Builder<Employee>  $employees  Cakupan karyawan (perusahaan, departemen).
     * @param  Collection<int, int>  $attendedIds  Yang sudah tercatat hadir menurut pemanggil.
     * @return Collection<int, int>
     */
    public static function ids(Builder $employees, Collection $attendedIds, Carbon $today): Collection
    {
        $expected = $employees
            ->where('is_active', true)
            ->expectedToClockIn()
            ->whereNotIn('id', $attendedIds)
            ->get();

        return ScheduledWorkingDays::workingOn($expected, $today)->pluck('id')->values();
    }
}
