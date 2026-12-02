<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeApprover;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Chain approval Cuti Tahunan: atasan (L3/L2) -> HR -> direktur (L1).
 *
 * Cuti Tahunan punya chain sendiri (employee_approvers.request_type = 'leave_annual') yang
 * terisi otomatis dari chain 'leave' (tab "Izin" di Aturan Approval) ditambah satu langkah HR
 * yang disisipkan sebelum direktur, atau di akhir bila direktur tidak ada di chain. Jenis cuti
 * lain tetap memakai chain 'leave', begitu juga paraf surat tugas.
 *
 * Chain yang dipakai sebuah pengajuan dicatat di leave_requests.approval_type saat dibuat
 * (NULL = 'leave'), jadi mengubah pengaturan HR tidak memindahkan pengajuan yang sedang jalan.
 */
class LeaveApprovalChain
{
    public const TYPE_ANNUAL = 'leave_annual';

    public const KEY_ENABLED = 'leave_annual_hr_enabled';

    public const KEY_HR_APPROVER = 'leave_annual_hr_approver_id';

    public const KEY_START_DATE = 'leave_annual_hr_start_date';

    /** job_level direktur; langkah HR disisipkan tepat sebelumnya. */
    public const DIRECTOR_LEVEL = 1;

    /** employment_status yang tidak memakai alur Cuti Tahunan (tidak ada Cuti Tahunan untuknya). */
    public const NO_ANNUAL_STATUS = 'intern';

    /** Pengaturan dinyalakan DAN approver HR-nya karyawan aktif. */
    public static function enabled(): bool
    {
        return self::switchedOn() && self::hrApprover() !== null;
    }

    public static function switchedOn(): bool
    {
        // Tanpa tabel settings (mis. skema uji) aturan HR dianggap mati, bukan error.
        return Schema::hasTable('settings')
            && Setting::getValue(self::KEY_ENABLED, '0') === '1';
    }

    public static function hrApproverId(): ?int
    {
        $id = (int) Setting::getValue(self::KEY_HR_APPROVER, 0);

        return $id > 0 ? $id : null;
    }

    /** Karyawan aktif yang memegang langkah HR; null bila belum diatur atau sudah nonaktif. */
    public static function hrApprover(): ?Employee
    {
        $id = self::hrApproverId();
        if ($id === null) {
            return null;
        }

        $employee = Employee::find($id);
        if (! $employee || ! $employee->is_active) {
            Log::warning('Approver HR cuti tahunan nonaktif atau tidak ditemukan, langkah HR dilewati.', ['employee_id' => $id]);

            return null;
        }

        return $employee;
    }

    public static function startDate(): ?Carbon
    {
        $value = trim((string) Setting::getValue(self::KEY_START_DATE, ''));

        return $value === '' ? null : Carbon::parse($value)->startOfDay();
    }

    /** Aturan HR berlaku untuk pengajuan yang dibuat pada tanggal ini. */
    public static function appliesOn(?Carbon $when = null): bool
    {
        if (! self::enabled()) {
            return false;
        }

        $start = self::startDate();

        return $start === null || ($when ?? now())->copy()->startOfDay()->gte($start);
    }

    /**
     * Chain yang berlaku untuk pengajuan BARU: TYPE_ANNUAL untuk Cuti Tahunan bila aturan HR
     * berlaku dan karyawannya punya chain Cuti Tahunan, selain itu 'leave'.
     */
    public static function typeForNew(int $employeeId, ?LeaveType $leaveType, ?Carbon $when = null): string
    {
        if (! LeaveQuota::isAnnualLeave($leaveType) || ! self::appliesOn($when)) {
            return 'leave';
        }

        $hasChain = EmployeeApprover::where('employee_id', $employeeId)
            ->where('request_type', self::TYPE_ANNUAL)
            ->exists();

        return $hasChain ? self::TYPE_ANNUAL : 'leave';
    }

    /**
     * Atribut tambahan untuk LeaveRequest::create(). Kosong bila chain-nya 'leave' atau kolomnya
     * belum ada (kode ter-deploy sebelum migrasi).
     *
     * @return array{approval_type?: string}
     */
    public static function newRequestAttributes(int $employeeId, ?LeaveType $leaveType, ?Carbon $when = null): array
    {
        if (! Schema::hasColumn('leave_requests', 'approval_type')) {
            return [];
        }

        $type = self::typeForNew($employeeId, $leaveType, $when);

        return $type === self::TYPE_ANNUAL ? ['approval_type' => $type] : [];
    }

    /**
     * Atribut untuk mengubah pengajuan yang masih pending (jenis cuti bisa diganti): mengatur
     * ulang approval_type dengan aturan yang sama seperti pengajuan baru.
     *
     * @return array{approval_type?: string|null}
     */
    public static function updateAttributes(int $employeeId, ?LeaveType $leaveType, ?Carbon $when = null): array
    {
        if (! Schema::hasColumn('leave_requests', 'approval_type')) {
            return [];
        }

        $type = self::typeForNew($employeeId, $leaveType, $when);

        return ['approval_type' => $type === self::TYPE_ANNUAL ? $type : null];
    }

    /** Chain berlaku untuk pengajuan yang sudah ada. */
    public static function typeFor(LeaveRequest $leave): string
    {
        return $leave->approval_type === self::TYPE_ANNUAL ? self::TYPE_ANNUAL : 'leave';
    }

    /**
     * Alur persetujuan sebuah pengajuan cuti: tiap step beserta statusnya (approved, rejected,
     * pending, waiting) dan catatan keputusannya. Dipakai portal, admin, dan API mobile.
     *
     * @return array<int, array{step:int, approver:?Employee, is_hr:bool, status:string, notes:?string, acted_at:?Carbon}>
     */
    public static function timeline(LeaveRequest $leave): array
    {
        $leave->loadMissing('approvalLogs');

        $type = self::typeFor($leave);
        $hrId = $type === self::TYPE_ANNUAL ? self::hrApproverId() : null;
        $steps = [];

        foreach (EmployeeApprover::getChain($leave->employee_id, $type) as $row) {
            $log = $leave->approvalLogs->where('step_order', $row->step_order)->first();

            if ($log) {
                $status = $log->action;
            } elseif ($leave->status === 'approved') {
                $status = 'approved';
            } elseif ($leave->status === 'rejected') {
                $status = $row->step_order <= $leave->current_step ? 'rejected' : 'waiting';
            } elseif ($leave->current_step == $row->step_order) {
                $status = 'pending';
            } else {
                $status = 'waiting';
            }

            $steps[] = [
                'step' => (int) $row->step_order,
                'approver' => $row->approver,
                'is_hr' => $hrId !== null && (int) $row->approver_id === $hrId,
                'status' => $status,
                'notes' => $log?->notes,
                'acted_at' => $log?->created_at,
            ];
        }

        return $steps;
    }

    /**
     * Susun chain Cuti Tahunan dari chain dasar: HR disisipkan sebelum direktur (job_level 1),
     * atau di akhir bila tidak ada direktur. Tidak ditambahkan bila HR sudah ada di chain atau
     * HR-nya adalah pemohon sendiri.
     *
     * @param  array<int, int>  $baseApproverIds  approver chain 'leave', berurutan
     * @return array<int, int>
     */
    public static function derive(array $baseApproverIds, int $employeeId, int $hrId): array
    {
        $base = array_values(array_map('intval', $baseApproverIds));

        if ($base === [] || $employeeId === $hrId || in_array($hrId, $base, true)) {
            return $base;
        }

        $levels = Employee::whereIn('id', $base)->pluck('job_level', 'id');

        foreach ($base as $index => $approverId) {
            if ((int) ($levels[$approverId] ?? 0) === self::DIRECTOR_LEVEL) {
                array_splice($base, $index, 0, [$hrId]);

                return $base;
            }
        }

        $base[] = $hrId;

        return $base;
    }

    public static function hasCustomColumn(): bool
    {
        return Schema::hasColumn('employee_approvers', 'is_custom');
    }

    /** Chain Cuti Tahunan karyawan ini disusun tangan oleh admin. */
    public static function isCustom(int $employeeId): bool
    {
        return self::hasCustomColumn()
            && EmployeeApprover::where('employee_id', $employeeId)
                ->where('request_type', self::TYPE_ANNUAL)
                ->where('is_custom', true)
                ->exists();
    }

    /**
     * Karyawan magang tidak mendapat Cuti Tahunan, jadi tidak punya alur Cuti Tahunan. Izin,
     * Sakit, dan WFH mereka tetap lewat chain Izin.
     */
    public static function excludedFromAnnual(?Employee $employee): bool
    {
        return $employee !== null && $employee->employment_status === self::NO_ANNUAL_STATUS;
    }

    /**
     * Susun ulang chain Cuti Tahunan satu karyawan dari chain Izin-nya. Dilewati bila aturan HR
     * mati atau chain-nya disusun tangan. Karyawan magang tidak punya alur Cuti Tahunan: chain
     * otomatisnya dihapus.
     */
    public static function syncEmployee(int $employeeId): void
    {
        $hr = self::enabled() ? self::hrApprover() : null;
        if ($hr === null || self::isCustom($employeeId)) {
            return;
        }

        if (self::excludedFromAnnual(Employee::find($employeeId))) {
            EmployeeApprover::saveChain($employeeId, self::TYPE_ANNUAL, [], custom: false);

            return;
        }

        $base = EmployeeApprover::where('employee_id', $employeeId)
            ->where('request_type', 'leave')
            ->orderBy('step_order')
            ->pluck('approver_id')
            ->all();

        EmployeeApprover::saveChain(
            $employeeId,
            self::TYPE_ANNUAL,
            self::derive($base, $employeeId, $hr->id),
            custom: false,
        );
    }

    /**
     * Susun ulang untuk semua karyawan yang punya chain Izin. Yang disusun tangan dilewati,
     * kecuali $includeCustom (tombol "Isi ulang dari Izin" dengan penimpaan).
     *
     * @return int jumlah karyawan yang diproses
     */
    public static function syncAll(bool $includeCustom = false): int
    {
        $hr = self::enabled() ? self::hrApprover() : null;
        if ($hr === null) {
            return 0;
        }

        $employeeIds = EmployeeApprover::where('request_type', 'leave')
            ->distinct()
            ->pluck('employee_id');

        $count = 0;
        foreach ($employeeIds as $employeeId) {
            if ($includeCustom) {
                self::resetToAuto((int) $employeeId);
            }
            self::syncEmployee((int) $employeeId);
            $count++;
        }

        return $count;
    }

    /** Buang penanda "disusun tangan" supaya chain Cuti Tahunan seseorang kembali otomatis. */
    public static function resetToAuto(int $employeeId): void
    {
        if (self::hasCustomColumn()) {
            EmployeeApprover::where('employee_id', $employeeId)
                ->where('request_type', self::TYPE_ANNUAL)
                ->update(['is_custom' => false]);
        }
    }
}
