<?php

namespace App\Models;

use App\Support\LeaveApprovalChain;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class EmployeeApprover extends Model
{
    protected $fillable = [
        'employee_id', 'request_type', 'step_order', 'approver_id', 'is_custom',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'approver_id');
    }

    /**
     * Get ordered approval chain for an employee + request type.
     */
    public static function getChain(int $employeeId, string $requestType)
    {
        return static::where('employee_id', $employeeId)
            ->where('request_type', $requestType)
            ->orderBy('step_order')
            ->with('approver:id,full_name,position,job_level,department_id,photo')
            ->get();
    }

    /**
     * Get the approver at a specific step.
     */
    public static function getApproverAt(int $employeeId, string $requestType, int $step): ?Employee
    {
        $record = static::where('employee_id', $employeeId)
            ->where('request_type', $requestType)
            ->where('step_order', $step)
            ->first();

        return $record ? Employee::find($record->approver_id) : null;
    }

    /**
     * Get total steps for an employee + request type.
     */
    public static function totalSteps(int $employeeId, string $requestType): int
    {
        return static::where('employee_id', $employeeId)
            ->where('request_type', $requestType)
            ->count();
    }

    /**
     * Nama approver semua chain milik sekumpulan karyawan dalam sekali ambil, untuk daftar panjang:
     * [employee_id][request_type][step_order] => nama, atau null bila approver-nya sudah tidak ada.
     *
     * @param  iterable<int, int>  $employeeIds
     * @return array<int, array<string, array<int, ?string>>>
     */
    public static function approverNames(iterable $employeeIds): array
    {
        $names = [];
        $records = static::whereIn('employee_id', collect($employeeIds)->unique()->values())
            ->with('approver:id,full_name')
            ->get(['id', 'employee_id', 'request_type', 'step_order', 'approver_id']);

        foreach ($records as $record) {
            $names[$record->employee_id][$record->request_type][$record->step_order] = $record->approver?->full_name;
        }

        return $names;
    }

    /**
     * Chain yang dipakai sebuah pengajuan. Hanya pengajuan cuti yang bisa punya chain lain dari
     * tipe dasarnya (Cuti Tahunan memakai 'leave_annual'); tipe lain dikembalikan apa adanya.
     */
    public static function typeFor(Model $item, string $requestType): string
    {
        if ($requestType === 'leave' && $item instanceof LeaveRequest) {
            return LeaveApprovalChain::typeFor($item);
        }

        return $requestType;
    }

    /**
     * Tipe chain yang perlu dibaca untuk daftar pengajuan satu jenis. Cuti membaca dua chain
     * karena tiap pengajuan membawa pilihannya sendiri.
     *
     * @return array<int, string>
     */
    public static function typesFor(string $requestType): array
    {
        return $requestType === 'leave'
            ? ['leave', LeaveApprovalChain::TYPE_ANNUAL]
            : [$requestType];
    }

    /**
     * Save a full chain (replace all steps for employee + type).
     *
     * - Menyimpan chain 'leave' (tab Izin) menyusun ulang chain Cuti Tahunan orang itu.
     * - Menyimpan chain 'leave_annual' dari form admin hanya menulis bila isinya berubah, dan
     *   menandainya disusun tangan (is_custom); daftar kosong mengembalikannya ke otomatis.
     *   Penyusunan otomatis memanggil ini dengan $custom = false.
     */
    public static function saveChain(int $employeeId, string $requestType, array $approverIds, ?bool $custom = null): void
    {
        $approverIds = array_values(array_filter($approverIds));

        if ($requestType === LeaveApprovalChain::TYPE_ANNUAL) {
            static::saveAnnualChain($employeeId, $approverIds, $custom);

            return;
        }

        DB::transaction(function () use ($employeeId, $requestType, $approverIds) {
            static::replaceRows($employeeId, $requestType, $approverIds, false);
        });

        if ($requestType === 'leave') {
            LeaveApprovalChain::syncEmployee($employeeId);
        }
    }

    private static function saveAnnualChain(int $employeeId, array $approverIds, ?bool $custom): void
    {
        $current = static::where('employee_id', $employeeId)
            ->where('request_type', LeaveApprovalChain::TYPE_ANNUAL)
            ->orderBy('step_order')
            ->pluck('approver_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $new = array_map('intval', $approverIds);

        if ($custom === false) {
            // Penyusunan otomatis: tulis hanya bila berubah, penanda "tangan" dilepas.
            if ($new !== $current || LeaveApprovalChain::isCustom($employeeId)) {
                DB::transaction(fn () => static::replaceRows($employeeId, LeaveApprovalChain::TYPE_ANNUAL, $new, false));
            }

            return;
        }

        if ($new === $current) {
            return;
        }

        if ($new === []) {
            // Dikosongkan admin = kembali ke otomatis.
            DB::transaction(fn () => static::replaceRows($employeeId, LeaveApprovalChain::TYPE_ANNUAL, [], false));
            LeaveApprovalChain::syncEmployee($employeeId);

            return;
        }

        DB::transaction(fn () => static::replaceRows($employeeId, LeaveApprovalChain::TYPE_ANNUAL, $new, true));
    }

    private static function replaceRows(int $employeeId, string $requestType, array $approverIds, bool $custom): void
    {
        static::where('employee_id', $employeeId)
            ->where('request_type', $requestType)
            ->delete();

        $withFlag = $requestType === LeaveApprovalChain::TYPE_ANNUAL && LeaveApprovalChain::hasCustomColumn();

        foreach ($approverIds as $index => $approverId) {
            static::create([
                'employee_id' => $employeeId,
                'request_type' => $requestType,
                'step_order' => $index + 1,
                'approver_id' => $approverId,
            ] + ($withFlag ? ['is_custom' => $custom] : []));
        }
    }
}
