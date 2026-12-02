<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeApprover;
use App\Models\Setting;
use App\Support\ApprovalChainInput;
use App\Support\LeaveApprovalChain;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ApprovalRuleController extends Controller
{
    public function index(Request $request)
    {
        $admin = Employee::find(session('admin_id'));
        $activeType = $request->type ?? 'leave_annual';

        // "Cuti" = Cuti Tahunan (chain sendiri, terisi otomatis); "Izin" = chain 'leave' untuk
        // jenis cuti lain dan dasar penyusunan Cuti Tahunan.
        $types = [
            'leave_annual' => 'Cuti',
            'leave' => 'Izin',
            'overtime' => 'Lembur',
            'attendance' => 'Presensi',
            'budget' => 'Anggaran',
            'travel_report' => 'LHP',
            'lpj' => 'LPJ',
        ];

        // Get all employees with their approval chains for the active type
        $employees = Employee::where('company_id', $admin->company_id)
            ->where('is_active', true)
            ->with('department:id,name')
            ->orderBy('department_id')
            ->orderBy('full_name')
            ->get();

        // Get all chains for active type in this company
        $allChains = EmployeeApprover::whereIn('employee_id', $employees->pluck('id'))
            ->where('request_type', $activeType)
            ->with('approver:id,full_name,position,job_level')
            ->orderBy('step_order')
            ->get()
            ->groupBy('employee_id');

        // Stats
        $configured = $allChains->count();
        $unconfigured = $employees->count() - $configured;

        $annual = null;
        if ($activeType === LeaveApprovalChain::TYPE_ANNUAL) {
            // Magang tidak punya alur Cuti Tahunan, jadi bukan "belum diatur".
            $unconfigured = $employees
                ->reject(fn ($emp) => LeaveApprovalChain::excludedFromAnnual($emp) || $allChains->has($emp->id))
                ->count();

            $hrId = LeaveApprovalChain::hrApproverId();
            $hr = $hrId ? Employee::find($hrId) : null;

            $annual = [
                'switchedOn' => LeaveApprovalChain::switchedOn(),
                'hrApproverId' => $hrId,
                'startDate' => LeaveApprovalChain::startDate()?->toDateString(),
                // Aktif tapi HR-nya sudah nonaktif: langkah HR dilewati sampai diganti.
                'hrProblem' => LeaveApprovalChain::switchedOn() && (! $hr || ! $hr->is_active),
                'customIds' => LeaveApprovalChain::hasCustomColumn()
                    ? EmployeeApprover::where('request_type', LeaveApprovalChain::TYPE_ANNUAL)
                        ->where('is_custom', true)
                        ->distinct()
                        ->pluck('employee_id')
                        ->all()
                    : [],
            ];
        }

        return view('admin.approval-rules.index', compact(
            'employees', 'allChains', 'types', 'activeType', 'configured', 'unconfigured', 'annual'
        ));
    }

    /** Simpan panel "Langkah HR untuk Cuti Tahunan" lalu susun ulang chain semua karyawan. */
    public function saveAnnualLeave(Request $request)
    {
        $admin = Employee::find(session('admin_id'));

        $validated = $request->validate([
            'enabled' => 'nullable|boolean',
            'hr_approver_id' => [
                'nullable',
                'integer',
                Rule::exists('employees', 'id')->where(fn ($query) => $query
                    ->where('company_id', $admin->company_id)
                    ->where('is_active', true)),
            ],
            'start_date' => 'nullable|date',
        ]);

        $enabled = (bool) ($validated['enabled'] ?? false);

        if ($enabled && empty($validated['hr_approver_id'])) {
            return back()->withInput()->with('error', 'Pilih approver HR dulu sebelum mengaktifkan langkah HR.');
        }

        Setting::setValue(LeaveApprovalChain::KEY_ENABLED, $enabled ? '1' : '0');
        Setting::setValue(LeaveApprovalChain::KEY_HR_APPROVER, (string) ($validated['hr_approver_id'] ?? ''));
        Setting::setValue(LeaveApprovalChain::KEY_START_DATE, (string) ($validated['start_date'] ?? ''));

        $message = 'Pengaturan langkah HR Cuti Tahunan disimpan.';
        if ($enabled) {
            $count = LeaveApprovalChain::syncAll();
            $message .= " Chain Cuti Tahunan disusun ulang untuk {$count} karyawan (yang diubah manual dilewati).";
        } else {
            $message .= ' Cuti Tahunan memakai chain Izin.';
        }

        return redirect()->route('admin.approval-rules.index', ['type' => LeaveApprovalChain::TYPE_ANNUAL])
            ->with('success', $message);
    }

    /** Tombol "Isi ulang dari Izin": susun ulang semua chain yang tidak diubah manual. */
    public function resyncAnnualLeave()
    {
        if (! LeaveApprovalChain::enabled()) {
            return back()->with('error', 'Aktifkan langkah HR dan pilih approver HR dulu.');
        }

        $count = LeaveApprovalChain::syncAll();

        return redirect()->route('admin.approval-rules.index', ['type' => LeaveApprovalChain::TYPE_ANNUAL])
            ->with('success', "Chain Cuti Tahunan disusun ulang dari Izin untuk {$count} karyawan (yang diubah manual dilewati).");
    }

    /** Kembalikan satu karyawan yang chain Cuti Tahunan-nya diubah manual ke otomatis. */
    public function resetAnnualLeave($employeeId)
    {
        $admin = Employee::find(session('admin_id'));
        $employee = Employee::where('company_id', $admin->company_id)->findOrFail($employeeId);

        LeaveApprovalChain::resetToAuto($employee->id);
        LeaveApprovalChain::syncEmployee($employee->id);

        return redirect()->route('admin.approval-rules.index', ['type' => LeaveApprovalChain::TYPE_ANNUAL])
            ->with('success', "Chain Cuti Tahunan {$employee->full_name} dikembalikan ke otomatis.");
    }

    public function bulkAssign(Request $request)
    {
        $admin = Employee::find(session('admin_id'));
        $request->merge([
            'approver_ids' => ApprovalChainInput::steps($request->input('approver_ids')),
        ]);

        $activeCompanyEmployee = fn () => Rule::exists('employees', 'id')
            ->where(fn ($query) => $query
                ->where('company_id', $admin->company_id)
                ->where('is_active', true));

        $validated = $request->validate([
            'employee_ids' => 'required|array|min:1',
            'employee_ids.*' => ['integer', $activeCompanyEmployee()],
            'apply_types' => 'required|array|min:1',
            'apply_types.*' => 'in:leave,leave_annual,overtime,attendance,budget,travel_report,lpj',
            'approver_ids' => 'required|array|min:1',
            'approver_ids.*' => ['integer', $activeCompanyEmployee()],
        ]);

        $count = 0;
        foreach ($validated['employee_ids'] as $employeeId) {
            foreach ($validated['apply_types'] as $type) {
                EmployeeApprover::saveChain(
                    (int) $employeeId,
                    $type,
                    $validated['approver_ids']
                );
                $count++;
            }
        }

        $empCount = count($validated['employee_ids']);
        $typeCount = count($validated['apply_types']);

        return redirect()->route('admin.approval-rules.index', ['type' => $validated['apply_types'][0] ?? 'leave'])
            ->with('success', "Berhasil menerapkan approval chain ke {$empCount} karyawan × {$typeCount} tipe pengajuan.");
    }
}
