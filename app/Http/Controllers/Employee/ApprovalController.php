<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Employee\BudgetRequestController as EmployeeBudgetRequestController;
use App\Models\ApprovalLog;
use App\Models\AttendanceRequest;
use App\Models\BudgetRequest;
use App\Models\Employee;
use App\Models\EmployeeApprover;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\Lpj;
use App\Models\Notification;
use App\Models\OvertimeRequest;
use App\Models\TravelReport;
use App\Services\FcmService;
use App\Services\LpjDisbursementEditor;
use App\Services\LpjExcelExporter;
use App\Services\LpjFinanceEditor;
use App\Support\AssignmentLetterApprovalFlow;
use App\Support\BudgetItemOwners;
use App\Support\BudgetSignatureSlots;
use App\Support\LeaveQuota;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class ApprovalController extends Controller
{
    private array $typeMap = [
        'leave' => LeaveRequest::class,
        'overtime' => OvertimeRequest::class,
        'attendance' => AttendanceRequest::class,
        'budget' => BudgetRequest::class,
        'travel_report' => TravelReport::class,
        'lpj' => Lpj::class,
    ];

    private array $typeLabels = [
        'leave' => 'Cuti',
        'overtime' => 'Lembur',
        'attendance' => 'Absensi',
        'budget' => 'Anggaran',
        'travel_report' => 'LHP',
        'lpj' => 'LPJ',
    ];

    public function index(Request $request)
    {
        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');

        $tab = $request->query('tab') === 'history' ? 'history' : 'pending';
        $items = $this->pendingFor($employee);
        $assignmentApprovals = AssignmentLetterApprovalFlow::pendingFor($employee);

        return view('employee.approvals.index', [
            'employee' => $employee,
            'tab' => $tab,
            'items' => $items,
            'assignmentApprovals' => $assignmentApprovals,
            'pendingCount' => $items->count() + $assignmentApprovals->count(),
            'history' => $tab === 'history' ? $this->historyFor($employee) : null,
            'assignmentHistory' => $tab === 'history' ? AssignmentLetterApprovalFlow::historyFor($employee) : collect(),
            'historyCount' => $this->historyCountFor($employee) + AssignmentLetterApprovalFlow::historyCount($employee),
            'typeLabels' => $this->typeLabels,
        ]);
    }

    /**
     * Riwayat keputusan approver ini: apa yang pernah ia setujui/tolak, di step berapa,
     * beserta catatannya. Diambil dari approval_logs, bukan dari status pengajuan — sebuah
     * pengajuan bisa melewati beberapa approver, dan masing-masing hanya melihat langkahnya.
     */
    private function historyFor(Employee $approver)
    {
        $types = array_values($this->typeMap);

        return ApprovalLog::query()
            ->where('approver_id', $approver->id)
            ->whereIn('approvable_type', $types)
            ->with(['approvable' => fn (MorphTo $morphTo) => $morphTo->morphWith(
                array_fill_keys($types, ['employee:id,full_name,photo,department_id', 'employee.department:id,name'])
            )])
            ->orderByDesc('created_at')
            ->paginate(15)
            ->withQueryString();
    }

    private function historyCountFor(Employee $approver): int
    {
        return ApprovalLog::where('approver_id', $approver->id)
            ->whereIn('approvable_type', array_values($this->typeMap))
            ->count();
    }

    public function printBudget(Request $request, int $id)
    {
        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $budgetRequest = BudgetRequest::with([
            'employee:id,full_name,photo,signature,department_id,position,job_level',
            'employee.department:id,name',
            'items.attachments',
            'attachments',
            'participants:id,full_name,photo',
            'approvalLogs.approver:id,full_name,signature,position,job_level',
            'travelZone',
        ])->findOrFail($id);

        $isCurrentApprover = $this->canActOn($employee, 'budget', $budgetRequest);

        if (! $isCurrentApprover && ! $this->hasApproved($employee, 'budget', $budgetRequest)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', 'Anda tidak memiliki akses untuk mencetak pengajuan ini.');
        }

        return view('budget-requests.print', [
            'budgetRequest' => $budgetRequest,
            'approvalChain' => EmployeeApprover::getChain($budgetRequest->employee_id, 'budget'),
            'backUrl' => route('employee.approvals.index', $isCurrentApprover ? [] : ['tab' => 'history']),
        ]);
    }

    /**
     * Form penyesuaian item anggaran untuk approver step aktif. Dipakai HR/keuangan yang
     * mengisi komponen seperti tunjangan luar kota sebelum menyetujui.
     */
    public function editBudget(Request $request, int $id)
    {
        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $budgetRequest = BudgetRequest::with([
            'employee:id,full_name,position',
            'items.attachments',
            'participants:id,full_name',
            'travelZone',
            'revisions.editor:id,full_name',
        ])->findOrFail($id);

        if (! $this->canActOn($employee, 'budget', $budgetRequest)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', 'Anda bukan approver untuk step ini.');
        }

        return view('employee.approvals.budget-edit', [
            'budgetRequest' => $budgetRequest,
            'itemTypes' => EmployeeBudgetRequestController::ITEM_TYPES,
        ]);
    }

    public function updateBudget(Request $request, int $id)
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.id' => 'nullable|integer',
            'items.*.type' => 'required|in:'.implode(',', array_keys(EmployeeBudgetRequestController::ITEM_TYPES)),
            'items.*.description' => 'nullable|string|max:500',
            'items.*.amount' => 'required|numeric|min:0',
            'items.*.employee_id' => 'nullable|integer',
            'notes' => 'nullable|string|max:1000',
        ]);

        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $budgetRequest = BudgetRequest::with(['employee', 'items.employee:id,full_name'])->findOrFail($id);

        if (! $this->canActOn($employee, 'budget', $budgetRequest)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', 'Anda bukan approver untuk step ini.');
        }

        $itemOwners = BudgetItemOwners::resolve(
            $validated['items'],
            (int) $budgetRequest->employee_id,
            $budgetRequest->participants()->pluck('employees.id')->all(),
        );

        $existing = $budgetRequest->items->keyBy('id');
        $keptIds = collect($validated['items'])->pluck('id')->filter()->map(fn ($itemId) => (int) $itemId);

        if ($keptIds->diff($existing->keys())->isNotEmpty()) {
            return back()->withInput()->with('error', 'Ada item yang bukan milik pengajuan ini.');
        }

        $before = $this->budgetSnapshot($budgetRequest->items);

        DB::transaction(function () use ($budgetRequest, $validated, $existing, $keptIds, $itemOwners) {
            // Item yang dihapus approver ikut membuang catatan lampirannya, sama seperti edit oleh pengaju.
            $existing->except($keptIds->all())->each(function ($item) {
                $item->attachments()->delete();
                $item->delete();
            });

            foreach ($validated['items'] as $index => $data) {
                $values = [
                    'employee_id' => $itemOwners[$index],
                    'type' => $data['type'],
                    'description' => $data['description'] ?? '',
                    'amount' => (float) $data['amount'],
                ];

                // Item lama diperbarui di tempat supaya lampiran & id-nya (dipakai LPJ) tetap.
                filled($data['id'] ?? null)
                    ? $existing->get((int) $data['id'])->update($values)
                    : $budgetRequest->items()->create($values);
            }

            $budgetRequest->recalculateTotal();
        });

        $after = $this->budgetSnapshot($budgetRequest->items()->with('employee:id,full_name')->get());

        if ($before === $after) {
            return redirect()->route('employee.approvals.index')
                ->with('success', 'Tidak ada perubahan pada item anggaran.');
        }

        $budgetRequest->revisions()->create([
            'editor_id' => $employee->id,
            'step_order' => (int) ($budgetRequest->current_step ?? 1),
            'before' => $before,
            'after' => $after,
            'notes' => $validated['notes'] ?? null,
        ]);

        if ($budgetRequest->employee) {
            $format = fn (float $amount) => 'Rp '.number_format($amount, 0, ',', '.');
            $notification = Notification::create([
                'employee_id' => $budgetRequest->employee_id,
                'title' => 'Pengajuan Anggaran Disesuaikan',
                'message' => "{$employee->full_name} menyesuaikan item \"{$budgetRequest->title}\": "
                    .$format($before['total']).' → '.$format($after['total'])
                    .(filled($validated['notes'] ?? null) ? ". Catatan: {$validated['notes']}" : ''),
                'type' => 'info',
                'reference_type' => BudgetRequest::class,
                'reference_id' => $budgetRequest->id,
            ]);

            FcmService::sendToEmployee($budgetRequest->employee, $notification->title, $notification->message);
        }

        return redirect()->route('employee.approvals.index')
            ->with('success', 'Item anggaran disesuaikan. Lanjutkan dengan menyetujui atau menolak pengajuan.');
    }

    /** @return array{total: float, items: array<int, array{id: int, employee_id: int|null, owner: string|null, type: string, description: string, amount: float}>} */
    private function budgetSnapshot(Collection $items): array
    {
        $rows = $items->sortBy('id')->values()->map(fn ($item) => [
            'id' => (int) $item->id,
            'employee_id' => $item->employee_id ? (int) $item->employee_id : null,
            'owner' => $item->employee?->full_name,
            'type' => (string) $item->type,
            'description' => (string) ($item->description ?? ''),
            'amount' => (float) $item->amount,
        ])->all();

        return [
            'total' => (float) array_sum(array_column($rows, 'amount')),
            'items' => $rows,
        ];
    }

    public function printTravelReport(Request $request, int $id)
    {
        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $report = TravelReport::with([
            'employee:id,full_name,photo,signature,department_id,position,job_level',
            'employee.department:id,name',
            'budgetRequest:id,title',
            'activities.documents',
            'documents',
            'approvalLogs.approver:id,full_name,signature',
        ])->findOrFail($id);

        $isCurrentApprover = $this->canActOn($employee, 'travel_report', $report);

        if (! $isCurrentApprover && ! $this->hasApproved($employee, 'travel_report', $report)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', 'Anda tidak memiliki akses untuk mencetak pengajuan ini.');
        }

        return view('admin.travel-reports.print', [
            'report' => $report,
            'backUrl' => route('employee.approvals.index', $isCurrentApprover ? [] : ['tab' => 'history']),
        ]);
    }

    public function printLpj(Request $request, int $id)
    {
        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $lpj = Lpj::with([
            'employee:id,full_name,photo,department_id,position,job_level',
            'employee.department:id,name',
            'budgetRequest:id,employee_id,title,total_amount,surat_tugas_no,surat_tugas_date',
            'travelReport:id,destination_city,departure_date,return_date',
            'items.budgetRequestItem',
            'approvalLogs.approver:id,full_name,photo',
        ])->findOrFail($id);

        $isCurrentApprover = $this->canActOn($employee, 'lpj', $lpj);

        if (! $isCurrentApprover && ! $this->hasApproved($employee, 'lpj', $lpj)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', 'Anda tidak memiliki akses untuk mencetak pengajuan ini.');
        }

        return view('lpj.print', [
            'lpj' => $lpj,
            'backUrl' => route('employee.approvals.index', $isCurrentApprover ? [] : ['tab' => 'history']),
        ]);
    }

    /**
     * Unduh LPJ sebagai Excel (.xlsx) — format yang sama dengan export admin,
     * termasuk foto nota tertanam di kolom bukti.
     */
    public function exportLpjExcel(Request $request, int $id)
    {
        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $lpj = Lpj::with(['employee', 'employee.department', 'budgetRequest.items', 'travelReport', 'items', 'approvalLogs.approver'])
            ->findOrFail($id);

        if (! $this->canActOn($employee, 'lpj', $lpj) && ! $this->hasApproved($employee, 'lpj', $lpj)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', 'Anda tidak memiliki akses untuk mengunduh pengajuan ini.');
        }

        return LpjExcelExporter::download($lpj);
    }

    /**
     * Finance menyimpan tanggal transfer tanpa menyetujui dulu, supaya Excel LPJ sudah
     * memuatnya sebelum keputusan diambil.
     */
    public function saveLpjTransferDate(Request $request, int $id)
    {
        $validated = $request->validate(['transfer_date' => 'required|date'], [
            'transfer_date.required' => 'Isi tanggal transfer dulu.',
        ]);

        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $lpj = Lpj::findOrFail($id);

        if (! $this->canActOn($employee, 'lpj', $lpj) || ! BudgetSignatureSlots::isFinance($employee)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', 'Hanya finance pada step aktif yang bisa mengisi tanggal transfer.');
        }

        $lpj->update(['transfer_date' => $validated['transfer_date']]);

        return redirect()->route('employee.approvals.index')
            ->with('success', 'Tanggal transfer disimpan. Excel LPJ sudah memuatnya.');
    }

    /**
     * Form edit tabel pengeluaran LPJ untuk finance di step aktif: ubah, tambah, atau hapus baris,
     * serta ganti bukti. Anggaran (pemasukan) dan data umum LPJ tidak bisa diubah.
     */
    public function editLpj(Request $request, int $id)
    {
        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $lpj = Lpj::with([
            'employee:id,full_name',
            'budgetRequest:id,title',
            'items',
            'revisions.editor:id,full_name',
        ])->findOrFail($id);

        if (! $this->canActOn($employee, 'lpj', $lpj) || ! BudgetSignatureSlots::isFinance($employee)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', 'Hanya finance pada step aktif yang bisa mengedit realisasi LPJ.');
        }

        return view('employee.approvals.lpj-edit', ['lpj' => $lpj]);
    }

    public function updateLpj(Request $request, int $id)
    {
        $validated = $request->validate(LpjFinanceEditor::rules(), LpjFinanceEditor::messages());

        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $lpj = Lpj::with(['employee', 'items'])->findOrFail($id);

        if (! $this->canActOn($employee, 'lpj', $lpj) || ! BudgetSignatureSlots::isFinance($employee)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', 'Hanya finance pada step aktif yang bisa mengedit realisasi LPJ.');
        }

        try {
            $revision = LpjFinanceEditor::update($lpj, $employee, $validated['items'], $validated['notes'] ?? null);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        if (! $revision) {
            return redirect()->route('employee.approvals.index')
                ->with('success', 'Tidak ada perubahan pada rincian LPJ.');
        }

        return redirect()->route('employee.approvals.index')
            ->with('success', 'Rincian LPJ disimpan. Lanjutkan dengan menyetujui atau menolak.');
    }

    /**
     * Form tabel uang yang ditransfer finance untuk LPJ ini. Terpisah dari realisasi pengaju:
     * finance hanya mencatat, tidak mengubah rincian pengeluaran.
     */
    public function editLpjDisbursements(Request $request, int $id)
    {
        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $lpj = Lpj::with(['employee:id,full_name', 'budgetRequest:id,title', 'disbursements'])->findOrFail($id);

        if (! $this->canActOn($employee, 'lpj', $lpj) || ! BudgetSignatureSlots::isFinance($employee)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', 'Hanya finance pada step aktif yang bisa mengisi dana transfer.');
        }

        return view('employee.approvals.lpj-disbursements', ['lpj' => $lpj]);
    }

    public function updateLpjDisbursements(Request $request, int $id)
    {
        $validated = $request->validate(LpjDisbursementEditor::rules(), LpjDisbursementEditor::messages());

        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $lpj = Lpj::findOrFail($id);

        if (! $this->canActOn($employee, 'lpj', $lpj) || ! BudgetSignatureSlots::isFinance($employee)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', 'Hanya finance pada step aktif yang bisa mengisi dana transfer.');
        }

        try {
            LpjDisbursementEditor::save($lpj, $employee, $validated['disbursements'] ?? []);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('employee.approvals.index')
            ->with('success', 'Dana transfer disimpan. Excel LPJ sudah memuatnya.');
    }

    public function printDecision(Request $request, string $type, int $id)
    {
        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $modelClass = $this->resolveModel($type);
        $item = $modelClass::with($this->printRelationsFor($type))->findOrFail($id);

        $approvalLog = $this->approvedLogFor($employee, $type, $item);

        if (! $approvalLog) {
            return redirect()->route('employee.approvals.index', ['tab' => 'history'])
                ->with('error', 'Anda tidak memiliki persetujuan yang dapat dicetak untuk pengajuan ini.');
        }

        $approvalLog->load('approver:id,full_name,position');

        return view('employee.approvals.print', [
            'item' => $item,
            'type' => $type,
            'typeLabel' => $this->typeLabels[$type],
            'approvalLog' => $approvalLog,
            'backUrl' => route('employee.approvals.index', ['tab' => 'history']),
        ]);
    }

    public function approve(Request $request, string $type, int $id)
    {
        $validated = $request->validate([
            'notes' => 'nullable|string|max:1000',
            'adjusted_duration' => 'nullable|integer|min:0',
            'adjusted_break' => 'nullable|integer|min:0',
            'transfer_date' => 'nullable|date',
        ]);

        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $modelClass = $this->resolveModel($type);
        $item = $modelClass::with('employee')->findOrFail($id);

        if (! $this->canActOn($employee, $type, $item)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', 'Anda bukan approver untuk step ini.');
        }

        $currentStep = (int) ($item->current_step ?? 1);

        // Finance mengisi tanggal transfer dana LPJ; tampil di header Excel LPJ.
        if ($modelClass === Lpj::class && $request->filled('transfer_date') && BudgetSignatureSlots::isFinance($employee)) {
            $item->update(['transfer_date' => $validated['transfer_date']]);
        }

        ApprovalLog::create([
            'approvable_type' => $modelClass,
            'approvable_id' => $item->id,
            'approver_id' => $employee->id,
            'action' => 'approved',
            'step_order' => $currentStep,
            'notes' => $validated['notes'] ?? null,
        ]);

        if ($modelClass === OvertimeRequest::class && $request->filled('adjusted_duration')) {
            $item->update([
                'approved_duration' => (int) $validated['adjusted_duration'],
                'approved_break' => (int) ($validated['adjusted_break'] ?? $item->break_duration),
            ]);
        }

        $nextApprover = EmployeeApprover::getApproverAt($item->employee_id, EmployeeApprover::typeFor($item, $type), $currentStep + 1);

        if ($nextApprover) {
            $item->update([
                'status' => 'in_review',
                'current_step' => $currentStep + 1,
            ]);

            return redirect()->route('employee.approvals.index')
                ->with('success', "Step disetujui. Menunggu: {$nextApprover->full_name}");
        }

        $item->update(['status' => 'approved']);
        $this->onFinalApproval($modelClass, $item);

        return redirect()->route('employee.approvals.index')
            ->with('success', 'Pengajuan disetujui.');
    }

    public function reject(Request $request, string $type, int $id)
    {
        $validated = $request->validate([
            'notes' => 'nullable|string|max:1000',
        ]);

        /** @var Employee $employee */
        $employee = $request->attributes->get('employee');
        $modelClass = $this->resolveModel($type);
        $item = $modelClass::with('employee')->findOrFail($id);

        if (! $this->canActOn($employee, $type, $item)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', 'Anda bukan approver untuk step ini.');
        }

        $notes = $validated['notes'] ?? null;

        // LHP dan LPJ yang ditolak diajukan ulang oleh karyawan, jadi alasannya harus jelas.
        if (in_array($type, ['travel_report', 'lpj'], true) && blank($notes)) {
            return redirect()->route('employee.approvals.index')
                ->with('error', "Alasan penolakan {$this->typeLabels[$type]} wajib diisi supaya karyawan tahu apa yang harus diperbaiki.");
        }

        $currentStep = (int) ($item->current_step ?? 1);
        $item->update(['status' => 'rejected']);

        // Detail LPJ membaca alasan dari kolom ini ("Ditolak karena").
        if ($modelClass === Lpj::class) {
            $item->update(['rejection_reason' => $notes]);
        }

        ApprovalLog::create([
            'approvable_type' => $modelClass,
            'approvable_id' => $item->id,
            'approver_id' => $employee->id,
            'action' => 'rejected',
            'step_order' => $currentStep,
            'notes' => $notes,
        ]);

        if ($item->employee) {
            $typeLabel = $this->typeLabels[$type];
            $notification = Notification::create([
                'employee_id' => $item->employee_id,
                'title' => "Pengajuan {$typeLabel} Ditolak",
                'message' => "Pengajuan {$typeLabel} Anda ditolak oleh {$employee->full_name}".($notes ? ": {$notes}" : ''),
                'type' => 'info',
                'reference_type' => $modelClass,
                'reference_id' => $item->id,
            ]);

            FcmService::sendToEmployee($item->employee, $notification->title, $notification->message);
        }

        return redirect()->route('employee.approvals.index')
            ->with('success', 'Pengajuan berhasil ditolak.');
    }

    private function pendingFor(Employee $approver): Collection
    {
        return collect($this->typeMap)
            ->flatMap(function (string $modelClass, string $type) use ($approver) {
                if (! Schema::hasTable((new $modelClass())->getTable())) {
                    return collect();
                }

                $employeeSteps = EmployeeApprover::where('approver_id', $approver->id)
                    ->whereIn('request_type', EmployeeApprover::typesFor($type))
                    ->get()
                    ->groupBy('employee_id');

                if ($employeeSteps->isEmpty()) {
                    return collect();
                }

                $items = $modelClass::whereIn('status', ['pending', 'in_review'])
                    ->whereIn('employee_id', $employeeSteps->keys())
                    ->with($this->relationsFor($type))
                    ->orderBy('created_at', 'desc')
                    ->get();

                $mine = $items->filter(function ($item) use ($employeeSteps, $type) {
                    $steps = $employeeSteps->get($item->employee_id);
                    if (! $steps) {
                        return false;
                    }

                    // Cuti: hanya step di chain yang dibawa pengajuan itu (Izin atau Cuti Tahunan).
                    $chainType = EmployeeApprover::typeFor($item, $type);

                    return $steps->contains(fn ($step) => $step->request_type === $chainType
                        && (int) $step->step_order === (int) ($item->current_step ?? 1));
                });

                if ($mine->isEmpty()) {
                    return collect();
                }

                $chains = $this->chainsFor($mine->pluck('employee_id')->unique()->all(), $type);
                $balances = $type === 'leave' ? $this->leaveBalancesFor($mine) : collect();

                return $mine->map(function ($item) use ($type, $chains, $balances) {
                    $chain = $chains->get($item->employee_id.'-'.EmployeeApprover::typeFor($item, $type)) ?? collect();
                    $step = (int) ($item->current_step ?? 1);

                    return [
                        'type' => $type,
                        'type_label' => $this->typeLabels[$type],
                        'model' => $item,
                        'step' => $step,
                        'total_steps' => $chain->count(),
                        // Approver berikutnya; null berarti keputusan approver ini yang final.
                        'next_approver' => $chain->firstWhere('step_order', $step + 1)?->approver?->full_name,
                        // Sisa kuota cuti, hanya untuk jenis berkuota (Cuti Tahunan & WFH).
                        'balance' => $balances->get($item->employee_id.'-'.$item->leave_type_id),
                    ];
                });
            })
            ->sortByDesc(fn ($row) => $row['model']->created_at)
            ->values();
    }

    /**
     * Rantai approver lengkap per karyawan — dipakai untuk "step X dari Y" dan siapa berikutnya.
     * Kunci: "{id karyawan}-{tipe chain}", karena cuti bisa memakai chain Izin atau Cuti Tahunan.
     */
    private function chainsFor(array $employeeIds, string $type): Collection
    {
        return EmployeeApprover::whereIn('employee_id', $employeeIds)
            ->whereIn('request_type', EmployeeApprover::typesFor($type))
            ->orderBy('step_order')
            ->with('approver:id,full_name')
            ->get()
            ->groupBy(fn ($step) => $step->employee_id.'-'.$step->request_type);
    }

    /**
     * Saldo cuti tahun berjalan, dikunci ke pasangan karyawan+jenis cuti. Approver perlu tahu
     * sisa kuota SEBELUM menyetujui — bukan setelahnya saat saldo sudah terpotong.
     */
    private function leaveBalancesFor(Collection $items): Collection
    {
        $berkuota = $items->filter(fn ($item) => LeaveQuota::tracksBalance($item->leaveType));

        if ($berkuota->isEmpty()) {
            return collect();
        }

        return LeaveBalance::whereIn('employee_id', $berkuota->pluck('employee_id')->unique()->all())
            ->whereIn('leave_type_id', $berkuota->pluck('leave_type_id')->unique()->all())
            ->where('year', now()->year)
            ->get()
            ->keyBy(fn ($b) => $b->employee_id.'-'.$b->leave_type_id);
    }

    private function canActOn(Employee $approver, string $type, Model $item): bool
    {
        if (! in_array($item->status, ['pending', 'in_review'], true)) {
            return false;
        }

        $expectedApprover = EmployeeApprover::getApproverAt(
            (int) $item->employee_id,
            EmployeeApprover::typeFor($item, $type),
            (int) ($item->current_step ?? 1)
        );

        return $expectedApprover?->id === $approver->id;
    }

    private function hasApproved(Employee $approver, string $type, Model $item): bool
    {
        return (bool) $this->approvedLogFor($approver, $type, $item);
    }

    private function approvedLogFor(Employee $approver, string $type, Model $item): ?ApprovalLog
    {
        return ApprovalLog::query()
            ->where('approvable_type', $this->resolveModel($type))
            ->where('approvable_id', $item->getKey())
            ->where('approver_id', $approver->id)
            ->where('action', 'approved')
            ->latest('created_at')
            ->first();
    }

    private function onFinalApproval(string $modelClass, Model $item): void
    {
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
    }

    private function resolveModel(string $type): string
    {
        return $this->typeMap[$type] ?? abort(404);
    }

    private function relationsFor(string $type): array
    {
        return match ($type) {
            'leave' => ['employee:id,full_name,position,photo', 'leaveType', 'attachments'],
            'overtime' => ['employee:id,full_name,position,photo', 'attachments'],
            'budget' => ['employee:id,full_name,position,photo', 'items', 'attachments', 'revisions.editor:id,full_name'],
            'travel_report' => [
                'employee:id,full_name,position,photo',
                'budgetRequest',
                'attachments',
                'resubmissionOf:id',
                'resubmissionOf.latestRejection.approver:id,full_name',
            ],
            'lpj' => ['employee:id,full_name,position,photo', 'budgetRequest:id,title,total_amount', 'travelReport:id,destination_city', 'revisions.editor:id,full_name', 'disbursements', 'resubmissionOf:id', 'resubmissionOf.latestRejection.approver:id,full_name'],
            default => ['employee:id,full_name,position,photo'],
        };
    }

    private function printRelationsFor(string $type): array
    {
        return match ($type) {
            'leave' => [
                'employee:id,employee_code,full_name,position,department_id',
                'employee.department:id,name',
                'leaveType:id,name',
                'delegate:id,full_name',
            ],
            'overtime', 'attendance' => [
                'employee:id,employee_code,full_name,position,department_id',
                'employee.department:id,name',
            ],
            default => $this->relationsFor($type),
        };
    }
}
