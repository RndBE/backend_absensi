<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeApprover;
use App\Support\ApprovalChainInput;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EmployeeApproverController extends Controller
{
    /**
     * Cuti Tahunan (leave_annual) diproses SEBELUM Izin (leave): menyimpan chain Izin menyusun
     * ulang chain Cuti Tahunan otomatis, jadi isian Cuti Tahunan di form (yang mungkin belum
     * berubah) harus dibandingkan dengan isi lamanya dulu, bukan dengan hasil penyusunan ulang.
     */
    private const TYPES = ['leave_annual', 'leave', 'overtime', 'attendance', 'budget', 'travel_report', 'lpj'];

    public function index($employeeId)
    {
        $admin = Employee::find(session('admin_id'));

        $chains = [];
        foreach (self::TYPES as $type) {
            $chains[$type] = EmployeeApprover::getChain($employeeId, $type);
        }

        return response()->json(['success' => true, 'data' => $chains]);
    }

    public function store(Request $request, $employeeId)
    {
        $admin = Employee::find(session('admin_id'));
        $request->merge([
            'chains' => ApprovalChainInput::chains($request->input('chains')),
        ]);

        $validApprover = Rule::exists('employees', 'id')
            ->where(fn ($query) => $query
                ->where('company_id', $admin->company_id)
                ->where('is_active', true));

        $rules = ['chains' => 'required|array'];
        foreach (self::TYPES as $type) {
            $rules["chains.{$type}"] = 'nullable|array';
            $rules["chains.{$type}.*"] = ['integer', $validApprover];
        }

        $validated = $request->validate($rules);

        $employee = Employee::where('company_id', $admin->company_id)->findOrFail($employeeId);
        $chains = $validated['chains'];

        foreach (self::TYPES as $type) {
            $approverIds = $chains[$type] ?? [];
            EmployeeApprover::saveChain($employee->id, $type, $approverIds);
        }

        return redirect()->route('admin.employees.edit', $employeeId)
            ->with('success', 'Pengaturan approval berhasil disimpan.');
    }
}
