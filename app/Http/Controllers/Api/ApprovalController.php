<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Employee\BudgetRequestController as EmployeeBudgetRequestController;
use App\Models\ApprovalLog;
use App\Models\AttendanceRequest;
use App\Models\BudgetRequest;
use App\Models\DataChangeRequest;
use App\Models\Employee;
use App\Models\EmployeeApprover;
use App\Models\LeaveRequest;
use App\Models\Lpj;
use App\Models\LpjItem;
use App\Models\Notification;
use App\Models\OvertimeRequest;
use App\Models\TravelReport;
use App\Services\BudgetApproverEditor;
use App\Services\FcmService;
use App\Services\LpjDisbursementEditor;
use App\Services\LpjExcelExporter;
use App\Services\LpjFinanceEditor;
use App\Support\AssignmentLetterApprovalFlow;
use App\Support\AssignmentLetterPresenter;
use App\Support\BudgetSignatureSlots;
use App\Support\LeaveQuota;
use App\Support\LpjPresenter;
use App\Support\ResubmissionInfo;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use App\Support\OvertimeLocationEvidence;

class ApprovalController extends Controller
{
    /** Masa berlaku tautan unduh Excel LPJ untuk app mobile. */
    public const LPJ_EXCEL_LINK_MINUTES = 30;

    private $typeMap = [
        'leave' => LeaveRequest::class,
        'overtime' => OvertimeRequest::class,
        'attendance' => AttendanceRequest::class,
        'data-change' => DataChangeRequest::class,
        'budget' => BudgetRequest::class,
        'travel_report' => TravelReport::class,
        'lpj' => Lpj::class,
    ];

    private $typeLabels = [
        'leave' => 'Cuti',
        'overtime' => 'Lembur',
        'attendance' => 'Presensi',
        'data-change' => 'Perubahan Data',
        'budget' => 'Anggaran',
        'travel_report' => 'LHP',
        'lpj' => 'LPJ',
    ];

    public function monitor(Request $request)
    {
        if ($request->user()->role !== 'superadmin') {
            return response()->json(['success' => false, 'message' => 'Akses ditolak'], 403);
        }

        $statusFilter = $request->query('status', 'all');
        $typeFilter = $request->query('type');
        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');

        $statuses = match ($statusFilter) {
            'active' => ['pending', 'in_review'],
            'approved' => ['approved'],
            'rejected' => ['rejected'],
            default => ['pending', 'in_review', 'approved', 'rejected'],
        };

        $rows = collect();

        foreach ($this->typeMap as $typeKey => $modelClass) {
            if ($typeFilter && $typeFilter !== $typeKey) {
                continue;
            }

            if (! Schema::hasTable((new $modelClass())->getTable())) {
                continue;
            }

            $query = $modelClass::whereIn('status', $statuses)
                ->with(['employee:id,full_name,photo,department_id', 'employee.department:id,name', 'approvalLogs']);
            if ($modelClass === LeaveRequest::class) {
                $query->with('leaveType:id,name');
            }
            if ($dateFrom) {
                $query->whereDate('created_at', '>=', $dateFrom);
            }
            if ($dateTo) {
                $query->whereDate('created_at', '<=', $dateTo);
            }

            foreach ($query->orderByDesc('created_at')->orderByDesc('id')->get() as $item) {
                $rows->push([
                    'type' => $typeKey,
                    'item' => $item,
                    'request_type' => EmployeeApprover::typeFor($item, $this->modelToRequestType($modelClass)),
                ]);
            }
        }

        // Diambil sekali untuk semua pengajuan: mencarinya per langkah menambah query di tiap baris.
        $approverNames = EmployeeApprover::approverNames($rows->pluck('item.employee_id'));

        // Terbaru di atas menurut waktu aslinya, bukan teks 'd/m/Y' yang mengurutkan tanggal lebih dulu.
        $result = $rows
            ->sortByDesc(fn (array $row) => $row['item']->created_at?->getTimestamp() ?? 0)
            ->map(function (array $row) use ($approverNames) {
                $item = $row['item'];
                $names = $approverNames[$item->employee_id][$row['request_type']] ?? [];
                $totalSteps = max(count($names), 1);
                $currentStep = $item->current_step ?? 1;

                // Build full chain with approval status per step
                $chain = [];
                for ($step = 1; $step <= $totalSteps; $step++) {
                    $log = $item->approvalLogs->firstWhere('step_order', $step);

                    $chain[] = [
                        'step' => $step,
                        'approver_name' => $names[$step] ?? '-',
                        'action' => $log?->action ?? ($step < $currentStep ? 'approved' : ($step === $currentStep && in_array($item->status, ['pending', 'in_review']) ? 'waiting' : 'pending')),
                        'notes' => $log?->notes,
                        'acted_at' => $log?->created_at?->format('d/m/Y H:i'),
                    ];
                }

                return [
                    'id' => $item->id,
                    'type' => $row['type'],
                    // Cuti memakai nama jenisnya (Cuti Tahunan, Sakit, ...), bukan hanya "Cuti".
                    'type_label' => ($item instanceof LeaveRequest ? $item->leaveType?->name : null) ?: $this->typeLabels[$row['type']],
                    'status' => $item->status,
                    'current_step' => $currentStep,
                    'total_steps' => $totalSteps,
                    'employee' => [
                        'full_name' => $item->employee?->full_name ?? '-',
                        'department' => $item->employee?->department?->name ?? '-',
                        'photo' => $item->employee?->photo ? asset('storage/'.$item->employee->photo) : null,
                    ],
                    'chain' => $chain,
                    'created_at' => $item->created_at?->format('d/m/Y H:i'),
                ];
            })
            ->values();

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function index(Request $request)
    {
        $employee = $request->user();

        $pending = [];
        $pending['leave'] = $this->getMyPendingItems(LeaveRequest::class, $employee,
            ['employee:id,full_name,photo,department_id,approver_id', 'employee.department:id,name', 'leaveType']);
        $pending['overtime'] = $this->getMyPendingItems(OvertimeRequest::class, $employee,
            ['employee:id,full_name,photo,department_id,approver_id', 'employee.department:id,name']);
        $pending['attendance'] = $this->getMyPendingItems(AttendanceRequest::class, $employee,
            ['employee:id,full_name,photo,department_id,approver_id', 'employee.department:id,name']);
        $pending['data_change'] = $this->getMyPendingItems(DataChangeRequest::class, $employee,
            ['employee:id,full_name,photo,department_id,approver_id', 'employee.department:id,name']);
        $pending['budget'] = $this->getMyPendingItems(BudgetRequest::class, $employee,
            ['employee:id,full_name,photo,department_id,approver_id', 'employee.department:id,name', 'items']);
        $pending['travel_report'] = $this->getMyPendingItems(TravelReport::class, $employee,
            ['employee:id,full_name,photo,department_id,approver_id', 'employee.department:id,name']);
        $pending['lpj'] = $this->getMyPendingItems(Lpj::class, $employee,
            ['employee:id,full_name,photo,department_id,approver_id', 'employee.department:id,name',
                'budgetRequest:id,title,total_amount', 'travelReport:id,destination_city']);
        // Paraf surat tugas yang menunggu: atasan L3/L2 peserta, atau pemegang izin HRD/GA HSE.
        $pending['assignment_letter'] = AssignmentLetterApprovalFlow::pendingFor($employee)
            ->map(fn ($approval) => AssignmentLetterPresenter::queueRow($approval))
            ->values();

        return response()->json(['success' => true, 'data' => $pending]);
    }

    /**
     * Walk the approver chain to find requests where this employee is the expected approver.
     */
    private function getMyPendingItems(string $modelClass, Employee $me, array $relations): Collection
    {
        if (! Schema::hasTable((new $modelClass())->getTable())) {
            return collect([]);
        }

        if ($modelClass === DataChangeRequest::class) {
            if ($me->role !== 'superadmin') {
                return collect([]);
            }

            return $modelClass::whereIn('status', ['pending', 'in_review'])
                ->with($relations)
                ->orderBy('created_at', 'desc')
                ->get();
        }

        $requestType = $this->modelToRequestType($modelClass);
        $employeeSteps = EmployeeApprover::where('approver_id', $me->id)
            ->whereIn('request_type', EmployeeApprover::typesFor($requestType))
            ->get()
            ->groupBy('employee_id');

        $items = $modelClass::whereIn('status', ['pending', 'in_review'])
            ->get();

        $myIds = [];
        foreach ($items as $item) {
            if (isset($employeeSteps[$item->employee_id])) {
                $steps = $employeeSteps[$item->employee_id];
                // Cuti membawa pilihan chain-nya sendiri (Izin atau Cuti Tahunan).
                $chainType = EmployeeApprover::typeFor($item, $requestType);
                foreach ($steps as $stepRecord) {
                    if ($stepRecord->request_type === $chainType
                        && (int) $stepRecord->step_order === (int) ($item->current_step ?? 1)) {
                        $myIds[] = $item->id;
                        break;
                    }
                }
            }
        }

        if (empty($myIds)) {
            return collect([]);
        }

        return $modelClass::whereIn('id', $myIds)
            ->with($relations)
            ->orderBy('created_at', 'desc')
            ->get();
    }

    public function show(Request $request, $type, $id)
    {
        $modelClass = $this->typeMap[$type] ?? null;
        if (! $modelClass) {
            return response()->json(['success' => false, 'message' => 'Tipe tidak valid'], 404);
        }

        if ($modelClass === Lpj::class) {
            return $this->showLpj($request, $id);
        }

        $relations = ['employee', 'attachments', 'approvalLogs.approver'];
        if ($modelClass === LeaveRequest::class) {
            $relations[] = 'leaveType';
        }
        if ($modelClass === BudgetRequest::class) {
            $relations[] = 'items';
            // Pemilik tiap baris biaya (peserta untuk biaya pribadinya), supaya approver melihatnya.
            $relations[] = 'items.employee:id,full_name';
            $relations[] = 'participants';
            $relations[] = 'travelZone';
        }
        if ($modelClass === TravelReport::class) {
            $relations[] = 'activities.documents';
            $relations[] = 'documents';
            $relations[] = 'budgetRequest';
        }

        $item = $modelClass::with($relations)->findOrFail($id);

        if ($modelClass === OvertimeRequest::class) {
            // Bukti lokasi Live Location selama jam lembur (ringkasan + titik untuk peta).
            $item->setAttribute('location_evidence', OvertimeLocationEvidence::for($item));
        }

        if ($modelClass === TravelReport::class) {
            // Pengajuan ulang: approver perlu tahu alasan penolakan sebelumnya.
            $item->setAttribute('resubmission_info', ResubmissionInfo::for($item));
        }

        if ($modelClass === BudgetRequest::class) {
            // Approver step aktif boleh menyesuaikan item sebelum memutuskan (POST /approvals/budget/{id}/items).
            $item->setAttribute('can_edit_items', $this->budgetItemEditor($request->user(), $item) !== null);
            $item->setAttribute('item_types', EmployeeBudgetRequestController::ITEM_TYPES);
            $item->setAttribute('revisions', $this->budgetRevisions($item));
        }

        return response()->json(['success' => true, 'data' => $item]);
    }

    public function approve(Request $request, $type, $id)
    {
        $request->validate([
            'notes' => 'nullable|string',
            'adjusted_duration' => 'nullable|integer|min:0',
            'adjusted_break' => 'nullable|integer|min:0',
            'transfer_date' => 'nullable|date',
        ]);

        $modelClass = $this->typeMap[$type] ?? null;
        $typeLabel = $this->typeLabels[$type] ?? 'Pengajuan';
        if (! $modelClass) {
            return response()->json(['success' => false, 'message' => 'Tipe tidak valid'], 404);
        }

        $item = $modelClass::with('employee')->findOrFail($id);

        if (! in_array($item->status, ['pending', 'in_review'])) {
            return response()->json(['success' => false, 'message' => 'Pengajuan sudah diproses'], 422);
        }

        $currentStep = $item->current_step ?? 1;
        $requestType = EmployeeApprover::typeFor($item, $this->modelToRequestType($modelClass));

        if ($modelClass !== DataChangeRequest::class && $request->user()->role !== 'superadmin') {
            $expectedApprover = EmployeeApprover::getApproverAt($item->employee_id, $requestType, $currentStep);
            if (! $expectedApprover || $expectedApprover->id !== $request->user()->id) {
                return response()->json(['success' => false, 'message' => 'Anda bukan approver untuk step ini.'], 403);
            }
        }

        // Superadmin tidak menggantikan approver dari aplikasi mobile: layarnya mudah tersentuh dua
        // kali dan LPJ/LHP step orang lain ikut terlewat. Penggantian sengaja lewat web admin.
        if ($modelClass !== DataChangeRequest::class && $request->user()->role === 'superadmin') {
            $expectedApprover = EmployeeApprover::getApproverAt($item->employee_id, $requestType, $currentStep);
            if ($expectedApprover && $expectedApprover->id !== $request->user()->id) {
                return response()->json(['success' => false, 'message' => "Step ini jatah {$expectedApprover->full_name}. Penggantian oleh superadmin hanya bisa lewat web admin."], 403);
            }
        }

        // Tentukan atribusi: bila superadmin approve menggantikan approver yang ditugaskan,
        // catat atas nama approver asli dan simpan jejak siapa yang sebenarnya menekan.
        [$attributedApprover, $actedById, $approverName] = $this->resolveAttribution(
            $request->user(),
            $modelClass === DataChangeRequest::class
                ? null
                : EmployeeApprover::getApproverAt($item->employee_id, $requestType, $currentStep)
        );

        // Superadmin yang menggantikan approver tidak boleh langsung memutuskan step berikutnya
        // dari pengajuan yang baru ia proses: itu request ganda, bukan niat menyetujui dua step.
        if ($actedById !== null && ApprovalLog::actedRecently($modelClass, $item->id, $request->user()->id)) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan ini baru saja Anda proses. Step berikutnya bisa disetujui beberapa detik lagi.',
            ], 409);
        }

        // Finance mengisi tanggal transfer dana LPJ; tampil di header Excel LPJ. Dari approver
        // lain, isian ini diabaikan (sama dengan portal).
        if ($modelClass === Lpj::class && $request->filled('transfer_date') && BudgetSignatureSlots::isFinance($attributedApprover)) {
            $item->update(['transfer_date' => Carbon::parse($request->transfer_date)->toDateString()]);
        }

        // Log this approval step
        ApprovalLog::create([
            'approvable_type' => $modelClass,
            'approvable_id' => $item->id,
            'approver_id' => $attributedApprover->id,
            'acted_by_id' => $actedById,
            'action' => 'approved',
            'notes' => $request->notes,
            'step_order' => $currentStep,
        ]);

        // If overtime: approver can adjust duration/break
        if ($modelClass === OvertimeRequest::class && $request->filled('adjusted_duration')) {
            $item->update([
                'approved_duration' => $request->adjusted_duration,
                'approved_break' => $request->adjusted_break ?? $item->break_duration,
            ]);
        }

        // Check if there's a next approver in the configured employee_approvers chain.
        $nextApprover = $modelClass === DataChangeRequest::class
            ? null
            : EmployeeApprover::getApproverAt($item->employee_id, $requestType, $currentStep + 1);

        if ($nextApprover) {
            // There's a next level — forward to next step
            $item->update([
                'status' => 'in_review',
                'current_step' => $currentStep + 1,
            ]);

            // Notify next approver
            $notification = Notification::create([
                'employee_id' => $nextApprover->id,
                'title' => "Pengajuan $typeLabel - Persetujuan Lanjutan",
                'message' => "{$item->employee->full_name} mengajukan {$typeLabel}, menunggu persetujuan Anda (Step ".($currentStep + 1).')',
                'type' => 'approval',
                'reference_type' => $modelClass,
                'reference_id' => $item->id,
            ]);

            // Send push notification
            FcmService::sendToEmployee($nextApprover, $notification->title, $notification->message, [
                'type' => 'approval',
                'reference_type' => $type,
                'reference_id' => (string) $item->id,
            ]);

            // Notify the requesting employee about step progress
            $progressNotif = Notification::create([
                'employee_id' => $item->employee_id,
                'title' => "Pengajuan $typeLabel - Disetujui Step $currentStep",
                'message' => "Pengajuan {$typeLabel} Anda disetujui oleh {$approverName}, menunggu persetujuan selanjutnya",
                'type' => 'info',
                'reference_type' => $modelClass,
                'reference_id' => $item->id,
            ]);

            FcmService::sendToEmployee($item->employee, $progressNotif->title, $progressNotif->message);
        } else {
            // Final approval — no more approvers in chain
            $item->update(['status' => 'approved']);

            // Kurangi saldo untuk jenis berkuota (Cuti Tahunan & WFH). WFH tidak minus.
            if ($modelClass === LeaveRequest::class) {
                LeaveQuota::deduct($item);
                // Beri tahu delegasi (bila ditunjuk) bahwa pengajuan disetujui.
                \App\Services\LeaveDelegateNotifier::notifyApproved($item);
            }

            // Pengajuan presensi: tulis jam yang disetujui ke tabel Attendance.
            if ($modelClass === AttendanceRequest::class) {
                $item->applyToAttendance();
            }

            // Notify the employee - final approval
            $notification = Notification::create([
                'employee_id' => $item->employee_id,
                'title' => "Pengajuan $typeLabel Disetujui",
                'message' => "Pengajuan {$typeLabel} Anda telah disetujui oleh {$approverName}",
                'type' => 'info',
                'reference_type' => $modelClass,
                'reference_id' => $item->id,
            ]);

            FcmService::sendToEmployee($item->employee, $notification->title, $notification->message);
        }

        return response()->json(['success' => true, 'message' => 'Pengajuan disetujui']);
    }

    public function reject(Request $request, $type, $id)
    {
        // LHP yang ditolak diajukan ulang oleh karyawan, jadi alasannya wajib.
        $request->validate(
            ['notes' => [$type === 'travel_report' ? 'required' : 'nullable', 'string']],
            ['notes.required' => 'Alasan penolakan LHP wajib diisi supaya karyawan tahu apa yang harus diperbaiki.'],
        );

        $modelClass = $this->typeMap[$type] ?? null;
        $typeLabel = $this->typeLabels[$type] ?? 'Pengajuan';
        if (! $modelClass) {
            return response()->json(['success' => false, 'message' => 'Tipe tidak valid'], 404);
        }

        $item = $modelClass::with('employee')->findOrFail($id);

        if (! in_array($item->status, ['pending', 'in_review'])) {
            return response()->json(['success' => false, 'message' => 'Pengajuan sudah diproses'], 422);
        }

        $currentStep = $item->current_step ?? 1;
        $requestType = EmployeeApprover::typeFor($item, $this->modelToRequestType($modelClass));

        if ($modelClass !== DataChangeRequest::class && $request->user()->role !== 'superadmin') {
            $expectedApprover = EmployeeApprover::getApproverAt($item->employee_id, $requestType, $currentStep);
            if (! $expectedApprover || $expectedApprover->id !== $request->user()->id) {
                return response()->json(['success' => false, 'message' => 'Anda bukan approver untuk step ini.'], 403);
            }
        }

        // Superadmin tidak menggantikan approver dari aplikasi mobile: layarnya mudah tersentuh dua
        // kali dan LPJ/LHP step orang lain ikut terlewat. Penggantian sengaja lewat web admin.
        if ($modelClass !== DataChangeRequest::class && $request->user()->role === 'superadmin') {
            $expectedApprover = EmployeeApprover::getApproverAt($item->employee_id, $requestType, $currentStep);
            if ($expectedApprover && $expectedApprover->id !== $request->user()->id) {
                return response()->json(['success' => false, 'message' => "Step ini jatah {$expectedApprover->full_name}. Penggantian oleh superadmin hanya bisa lewat web admin."], 403);
            }
        }

        // Atribusi: bila superadmin menolak menggantikan approver asli, catat atas nama
        // approver asli dengan jejak siapa yang sebenarnya menekan.
        [$attributedApprover, $actedById, $approverName] = $this->resolveAttribution(
            $request->user(),
            $modelClass === DataChangeRequest::class
                ? null
                : EmployeeApprover::getApproverAt($item->employee_id, $requestType, $currentStep)
        );

        $item->update(['status' => 'rejected']);

        ApprovalLog::create([
            'approvable_type' => $modelClass,
            'approvable_id' => $item->id,
            'approver_id' => $attributedApprover->id,
            'acted_by_id' => $actedById,
            'action' => 'rejected',
            'notes' => $request->notes,
            'step_order' => $currentStep,
        ]);

        $notification = Notification::create([
            'employee_id' => $item->employee_id,
            'title' => "Pengajuan $typeLabel Ditolak",
            'message' => "Pengajuan {$typeLabel} Anda ditolak oleh {$approverName}",
            'type' => 'info',
            'reference_type' => $modelClass,
            'reference_id' => $item->id,
        ]);

        FcmService::sendToEmployee($item->employee, $notification->title, $notification->message);

        return response()->json(['success' => true, 'message' => 'Pengajuan ditolak']);
    }

    private function modelToRequestType(string $modelClass): string
    {
        return match ($modelClass) {
            LeaveRequest::class => 'leave',
            OvertimeRequest::class => 'overtime',
            AttendanceRequest::class => 'attendance',
            BudgetRequest::class => 'budget',
            TravelReport::class => 'travel_report',
            Lpj::class => 'lpj',
            DataChangeRequest::class => 'data-change',
            default => 'leave',
        };
    }

    /**
     * Detail LPJ untuk approver (dan pemohonnya), dengan bentuk yang sama seperti detail LPJ di
     * daftar milik sendiri. LPJ memuat angka keuangan dan bukti pengeluaran, jadi hanya pemohon,
     * approver pada rantainya, yang pernah memutuskannya, dan superadmin yang boleh membukanya.
     */
    private function showLpj(Request $request, $id)
    {
        $lpj = Lpj::with([
            ...LpjPresenter::DETAIL_RELATIONS,
            'employee:id,full_name,position,department_id',
            'employee.department:id,name',
        ])->findOrFail($id);

        $user = $request->user();

        if (! $this->canViewLpj($user, $lpj)) {
            return response()->json(['success' => false, 'message' => 'Anda tidak punya akses ke LPJ ini.'], 403);
        }

        $isActiveFinance = $this->lpjTransferApprover($user, $lpj) !== null;

        return response()->json([
            'success' => true,
            'data' => [
                ...LpjPresenter::detail($lpj),
                'resubmission_info' => ResubmissionInfo::for($lpj),
                'employee' => [
                    'id' => $lpj->employee?->id,
                    'full_name' => $lpj->employee?->full_name,
                    'position' => $lpj->employee?->position,
                    'department' => $lpj->employee?->department?->name,
                ],
                'current_step' => (int) ($lpj->current_step ?? 1),
                'total_steps' => max(EmployeeApprover::totalSteps($lpj->employee_id, 'lpj'), 1),
                // Hanya finance pada step aktif yang melihat isian tanggal transfer.
                'can_set_transfer_date' => $isActiveFinance,
                // Finance yang sama juga boleh mengedit tabel pengeluaran (POST /approvals/lpj/{id}/items).
                'can_edit_items' => $isActiveFinance,
                // ...dan mencatat dana yang ditransfer (POST /approvals/lpj/{id}/disbursements).
                'can_edit_disbursements' => $isActiveFinance,
                'disbursements' => $isActiveFinance ? $this->lpjDisbursements($lpj) : [],
                // Pilihan kategori untuk form edit rincian finance.
                'categories' => $isActiveFinance ? LpjItem::CATEGORIES : (object) [],
                'revisions' => $lpj->revisions()->with('editor:id,full_name')->get()->map(fn ($revision) => [
                    'editor' => $revision->editor?->full_name,
                    'step_order' => $revision->step_order,
                    'total_before' => $revision->totalBefore(),
                    'total_after' => $revision->totalAfter(),
                    'changes' => $revision->changes(),
                    'notes' => $revision->notes,
                    'created_at' => $revision->created_at?->toIso8601String(),
                ])->values(),
            ],
        ]);
    }

    private function canViewLpj($user, Lpj $lpj): bool
    {
        if ($user->role === 'superadmin') {
            return true;
        }

        // Pembuat, pemilik anggaran, atau peserta anggaran (LPJ tim cukup dilihat peserta).
        return Lpj::visibleTo($user->id)->whereKey($lpj->id)->exists()
            || EmployeeApprover::where('employee_id', $lpj->employee_id)
                ->where('request_type', 'lpj')
                ->where('approver_id', $user->id)
                ->exists()
            || ApprovalLog::where('approvable_type', Lpj::class)
                ->where('approvable_id', $lpj->id)
                ->where('approver_id', $user->id)
                ->exists();
    }

    /**
     * Finance yang sah mengisi tanggal transfer LPJ ini: approver step aktif yang berjabatan
     * finance, atau superadmin yang menggantikannya. Null bila tidak ada, atau LPJ sudah diproses.
     */
    private function lpjTransferApprover($user, Lpj $lpj): ?Employee
    {
        if (! in_array($lpj->status, ['pending', 'in_review'], true)) {
            return null;
        }

        $expected = EmployeeApprover::getApproverAt($lpj->employee_id, 'lpj', (int) ($lpj->current_step ?? 1));

        if ($user->role !== 'superadmin' && $expected?->id !== $user->id) {
            return null;
        }

        [$approver] = $this->resolveAttribution($user, $expected);

        return BudgetSignatureSlots::isFinance($approver) ? $approver : null;
    }

    /**
     * Finance menyimpan tanggal transfer tanpa menyetujui dulu, supaya Excel LPJ sudah
     * memuatnya sebelum keputusan diambil.
     */
    public function saveLpjTransferDate(Request $request, $id)
    {
        $validated = $request->validate(['transfer_date' => 'required|date'], [
            'transfer_date.required' => 'Isi tanggal transfer dulu.',
        ]);

        $lpj = Lpj::findOrFail($id);

        if (! in_array($lpj->status, ['pending', 'in_review'], true)) {
            return response()->json(['success' => false, 'message' => 'Pengajuan sudah diproses'], 422);
        }

        if ($this->lpjTransferApprover($request->user(), $lpj) === null) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya finance pada step aktif yang bisa mengisi tanggal transfer.',
            ], 403);
        }

        $lpj->update(['transfer_date' => Carbon::parse($validated['transfer_date'])->toDateString()]);

        return response()->json([
            'success' => true,
            'message' => 'Tanggal transfer disimpan',
            'data' => ['transfer_date' => $lpj->transfer_date->toDateString()],
        ]);
    }

    /**
     * Finance pada step aktif mengedit tabel pengeluaran LPJ sebelum memutuskan: ubah isi baris, tambah
     * baris (tanpa `id`), hapus baris (tidak dikirim), ganti bukti (`bukti_file`) atau lepas bukti
     * (`remove_bukti`). Anggaran (pemasukan) dan data umum tidak berubah. Yang dikirim adalah daftar
     * lengkap baris; multipart supaya foto nota bisa ikut. Pengaju menerima notifikasi total lama dan baru.
     */
    public function editLpjItems(Request $request, $id)
    {
        $validated = $request->validate(LpjFinanceEditor::rules(), LpjFinanceEditor::messages());

        $lpj = Lpj::with(['employee', 'items'])->findOrFail($id);

        if (! in_array($lpj->status, ['pending', 'in_review'], true)) {
            return response()->json(['success' => false, 'message' => 'Pengajuan sudah diproses'], 422);
        }

        $finance = $this->lpjTransferApprover($request->user(), $lpj);

        if ($finance === null) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya finance pada step aktif yang bisa mengedit realisasi LPJ.',
            ], 403);
        }

        try {
            // Dicatat atas nama finance yang bertugas; bila superadmin menggantikan, tetap atas nama finance itu.
            $revision = LpjFinanceEditor::update($lpj, $finance, $validated['items'], $validated['notes'] ?? null);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $lpj->refresh()->load(LpjPresenter::DETAIL_RELATIONS);

        return response()->json([
            'success' => true,
            'message' => $revision ? 'Rincian LPJ disimpan' : 'Tidak ada perubahan pada rincian LPJ',
            'data' => [
                'changed' => $revision !== null,
                'total_realisasi' => (float) $lpj->total_realisasi,
                'sisa' => (float) $lpj->sisa,
                'items' => $lpj->items->map(fn ($item) => LpjPresenter::item($item))->values(),
            ],
        ]);
    }

    /**
     * Finance pada step aktif mencatat uang yang ditransfer untuk LPJ ini, sama seperti form "Isi dana
     * transfer" di portal. Yang dikirim adalah daftar lengkap baris (multipart supaya bukti transfer bisa
     * ikut): baris dengan `id` diperbarui, baris tanpa `id` ditambahkan, baris lama yang tidak dikirim
     * dihapus. Daftar kosong menghapus semuanya. Realisasi pengaju tidak berubah.
     */
    public function editLpjDisbursements(Request $request, $id)
    {
        $validated = $request->validate(LpjDisbursementEditor::rules(), LpjDisbursementEditor::messages());

        $lpj = Lpj::findOrFail($id);

        if (! in_array($lpj->status, ['pending', 'in_review'], true)) {
            return response()->json(['success' => false, 'message' => 'Pengajuan sudah diproses'], 422);
        }

        $finance = $this->lpjTransferApprover($request->user(), $lpj);

        if ($finance === null) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya finance pada step aktif yang bisa mengisi dana transfer.',
            ], 403);
        }

        try {
            LpjDisbursementEditor::save($lpj, $finance, $validated['disbursements'] ?? []);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $disbursements = $this->lpjDisbursements($lpj);

        return response()->json([
            'success' => true,
            'message' => 'Dana transfer disimpan',
            'data' => [
                'total' => (float) array_sum(array_column($disbursements, 'amount')),
                'disbursements' => $disbursements,
            ],
        ]);
    }

    /** @return array<int, array{id: int, transferred_at: string|null, amount: float, notes: string|null, proof_url: string|null, proof_is_image: bool}> */
    private function lpjDisbursements(Lpj $lpj): array
    {
        return $lpj->disbursements()->orderBy('sort_order')->orderBy('id')->get()->map(function ($row) {
            $extension = strtolower(pathinfo((string) $row->proof_file, PATHINFO_EXTENSION));

            return [
                'id' => (int) $row->id,
                'transferred_at' => $row->transferred_at?->toDateString(),
                'amount' => (float) $row->amount,
                'notes' => $row->notes,
                'proof_url' => $row->proof_file ? asset('storage/'.$row->proof_file) : null,
                'proof_is_image' => $row->proof_file ? in_array($extension, LpjPresenter::PROOF_IMAGE_EXTENSIONS, true) : false,
            ];
        })->values()->all();
    }

    /**
     * Approver step aktif menyesuaikan item anggaran sebelum memutuskan, sama seperti form "Sesuaikan
     * item" di portal (mis. HR mengisi tunjangan luar kota). Yang dikirim adalah daftar lengkap item:
     * item dengan `id` diperbarui, item tanpa `id` ditambahkan, item lama yang tidak dikirim dihapus.
     * Pengaju menerima notifikasi total lama dan baru.
     */
    public function editBudgetItems(Request $request, $id)
    {
        $validated = $request->validate(BudgetApproverEditor::rules(), BudgetApproverEditor::messages());

        $budgetRequest = BudgetRequest::with(['employee', 'items.employee:id,full_name'])->findOrFail($id);

        if (! in_array($budgetRequest->status, ['pending', 'in_review'], true)) {
            return response()->json(['success' => false, 'message' => 'Pengajuan sudah diproses'], 422);
        }

        $editor = $this->budgetItemEditor($request->user(), $budgetRequest);

        if ($editor === null) {
            return response()->json(['success' => false, 'message' => 'Anda bukan approver untuk step ini.'], 403);
        }

        try {
            $revision = BudgetApproverEditor::update($budgetRequest, $editor, $validated['items'], $validated['notes'] ?? null);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $budgetRequest->refresh()->load('items.employee:id,full_name');

        return response()->json([
            'success' => true,
            'message' => $revision ? 'Item anggaran disesuaikan' : 'Tidak ada perubahan pada item anggaran',
            'data' => [
                'changed' => $revision !== null,
                'total_amount' => (float) $budgetRequest->total_amount,
                'items' => $budgetRequest->items->values(),
                'revisions' => $this->budgetRevisions($budgetRequest),
            ],
        ]);
    }

    /**
     * Approver yang sah menyesuaikan item anggaran ini: approver step aktif sendiri. Superadmin tidak
     * menggantikan dari app (sama dengan approve). Null bila tidak ada, atau anggaran sudah diproses.
     */
    private function budgetItemEditor($user, BudgetRequest $budgetRequest): ?Employee
    {
        if (! in_array($budgetRequest->status, ['pending', 'in_review'], true)) {
            return null;
        }

        $expected = EmployeeApprover::getApproverAt(
            (int) $budgetRequest->employee_id,
            EmployeeApprover::typeFor($budgetRequest, 'budget'),
            (int) ($budgetRequest->current_step ?? 1),
        );

        return $expected && $expected->id === $user->id ? $expected : null;
    }

    /** Riwayat penyesuaian item anggaran oleh approver, terbaru lebih dulu. */
    private function budgetRevisions(BudgetRequest $budgetRequest): array
    {
        return $budgetRequest->revisions()->with('editor:id,full_name')->get()->map(fn ($revision) => [
            'editor' => $revision->editor?->full_name,
            'step_order' => $revision->step_order,
            'total_before' => $revision->totalBefore(),
            'total_after' => $revision->totalAfter(),
            'changes' => $revision->changes(),
            'notes' => $revision->notes,
            'created_at' => $revision->created_at?->toIso8601String(),
        ])->values()->all();
    }

    /**
     * Tautan unduh Excel LPJ untuk app mobile. Berkasnya dibuka di browser HP yang tidak membawa token
     * API, jadi app meminta tautan bertanda tangan yang berlaku sebentar tepat saat tombol diketuk.
     * Yang boleh meminta sama dengan yang boleh membuka detail LPJ-nya (canViewLpj): pemohon, approver
     * di rantainya, yang pernah memutuskannya, dan superadmin.
     */
    public function lpjExcelLink(Request $request, $id)
    {
        $lpj = Lpj::findOrFail($id);

        if (! $this->canViewLpj($request->user(), $lpj)) {
            return response()->json(['success' => false, 'message' => 'Anda tidak punya akses ke LPJ ini.'], 403);
        }

        // Tanda tangan dihitung dari path saja (relative) supaya tetap sah di balik proxy yang mengubah
        // skema/host; host diambil dari request yang sedang berjalan.
        $url = url(URL::temporarySignedRoute(
            'lpj.link.excel',
            now()->addMinutes(self::LPJ_EXCEL_LINK_MINUTES),
            ['id' => $lpj->id],
            false,
        ));

        return response()->json([
            'success' => true,
            'data' => ['url' => $url, 'expires_in_minutes' => self::LPJ_EXCEL_LINK_MINUTES],
        ]);
    }

    /** Excel LPJ, dibuka dari tautan bertanda tangan (isinya selalu yang terbaru, termasuk tanggal transfer). */
    public function lpjExcelFromLink(int $id)
    {
        return LpjExcelExporter::download(Lpj::findOrFail($id));
    }

    /**
     * Tentukan atribusi pencatatan approval.
     *
     * Bila $expectedApprover ada dan berbeda dari user yang menekan (kasus superadmin
     * approve menggantikan approver asli), approval dicatat atas nama approver asli
     * dan acted_by_id merekam pelaku sebenarnya. Selain itu, pelaku = approver.
     *
     * @return array{0: Employee, 1: int|null, 2: string} [approver, acted_by_id, nama approver]
     */
    private function resolveAttribution($actingUser, ?Employee $expectedApprover): array
    {
        $attributedApprover = $expectedApprover ?? $actingUser;
        $actedById = $attributedApprover->id !== $actingUser->id ? $actingUser->id : null;

        return [$attributedApprover, $actedById, $attributedApprover->full_name];
    }
}
