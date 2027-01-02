<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SendPayslipEmailJob;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\EmployeePayroll;
use App\Models\EmployeePayrollComponent;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LoanRepayment;
use App\Models\LoanRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollAdjustment;
use App\Models\PayrollLog;
use App\Models\PayrollRun;
use App\Models\PayrollRunDetail;
use App\Models\ScheduleAssignment;
use App\Models\TravelReport;
use App\Services\BpjsCalculator;
use App\Services\Pph21Calculator;
use App\Support\LeaveDayCategory;
use App\Support\LoanPayrollComponentSync;
use App\Support\PayrollManualOverrides;
use App\Support\PayrollBpjs;
use App\Support\ScheduledWorkingDays;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PayrollRunController extends Controller
{
    private const ALPHA_PENALTY_PER_DAY = 100000;
    private const BPJS_REGISTRATION_CUTOFF_DAY = 20;

    /**
     * Akun teknis/maintenance yang aksinya TIDAK dicatat di Riwayat Aksi payroll run,
     * agar riwayat yang dilihat HR hanya berisi aksi operasional. Dicocokkan per email
     * (huruf kecil) — bukan per role, sehingga admin HR ber-role superadmin tetap dicatat.
     */
    private const UNLOGGED_ACTOR_EMAILS = ['superadmin@gmail.com'];

    public function index()
    {
        $runs = PayrollRun::with(['creator:id,full_name'])
            ->withCount('details')
            ->orderBy('created_at', 'desc')
            ->paginate(15);

        $admin = Employee::find(session('admin_id'));

        // Karyawan untuk picker: yang aktif (punya payroll aktif), DAN yang sudah resign
        // (payroll-nya sudah nonaktif tapi tetap punya data payroll) agar bisa dipilih untuk
        // payroll bulan mereka resign. Filter per-periode dilakukan di sisi klien.
        $employees = Employee::where('company_id', $admin->company_id)
            ->where(function ($q) {
                $q->where(function ($active) {
                    $active->where('is_active', true)->whereHas('activePayroll');
                })->orWhere(function ($resigned) {
                    $resigned->whereNotNull('resign_date')->whereHas('payroll');
                });
            })
            ->with(['department:id,name'])
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'employee_code', 'department_id', 'is_active', 'resign_date', 'last_working_date']);

        return view('admin.payroll-runs.index', compact('runs', 'employees'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'period' => 'required|date_format:Y-m',
            'employee_ids' => 'required|array|min:1',
            'employee_ids.*' => 'exists:employees,id',
        ]);

        $admin = Employee::find(session('admin_id'));

        $runData = [
            'period' => $request->period,
            'created_by' => $admin->id,
        ];
        if (Schema::hasColumn('payroll_runs', 'company_id')) {
            $runData['company_id'] = $admin->company_id;
        }

        $run = PayrollRun::create($runData);

        $this->generateDetails($run, $request->employee_ids);
        $this->logAction($run, 'created', $admin->id, 'Payroll run dibuat untuk '.count($request->employee_ids).' karyawan');

        return redirect()->route('admin.payroll-runs.show', $run->id)
            ->with('success', 'Payroll run berhasil dibuat untuk '.count($request->employee_ids).' karyawan.');
    }

    public function show($id)
    {
        $run = PayrollRun::with(['creator:id,full_name', 'logs.performer:id,full_name'])->findOrFail($id);

        $details = PayrollRunDetail::where('payroll_run_id', $id)
            ->with(['employee:id,company_id,full_name,email,employee_code,department_id,position,join_date,resign_date,last_working_date', 'employee.department:id,name', 'holder:id,full_name'])
            ->orderBy('net_salary', 'desc')
            ->get();

        $dailyReportLateData = [];
        if ($details->contains(fn (PayrollRunDetail $detail) => $this->needsDailyReportPenaltyLines($detail))) {
            $periodStart = Carbon::parse($run->period.'-01')->startOfMonth();
            $dailyReportLateData = $this->fetchDailyReportLateCounts(
                $details->pluck('employee.email')->filter(),
                $periodStart,
                $periodStart->copy()->endOfMonth()
            );
        }

        $details->each(function (PayrollRunDetail $detail) use ($run, $dailyReportLateData) {
            $this->attachOvertimeLines($detail, $run);
            $this->attachPenaltyLinesForDetail($detail, $run);
            $this->attachDailyReportPenaltyLinesForDetail(
                $detail,
                $dailyReportLateData[strtolower((string) $detail->employee?->email)] ?? []
            );
        });

        return view('admin.payroll-runs.show', compact('run', 'details'));
    }

    public function updateDetail(Request $request, $runId, $detailId)
    {
        $run = PayrollRun::findOrFail($runId);
        $detail = PayrollRunDetail::where('payroll_run_id', $runId)->findOrFail($detailId);

        if (! $detail->isEditableIn($run)) {
            return back()->with('error', 'Payroll hanya bisa diedit saat status draft, atau slipnya sedang ditahan.');
        }

        $request->validate([
            'components' => 'required|array',
            'components.*.name' => 'required|string',
            'components.*.type' => 'required|in:earning,deduction,info',
            // Nilai boleh negatif (mis. refund PPh21 / Tax Allowance karyawan resign).
            'components.*.amount' => 'required|numeric',
        ]);

        $existingComponents = is_array($detail->components)
            ? $detail->components
            : (json_decode((string) $detail->components, true) ?: []);
        $components = $request->components;
        foreach ($components as $index => &$component) {
            foreach (['lines', 'penalty'] as $detailKey) {
                if (empty($component[$detailKey]) && ! empty($existingComponents[$index][$detailKey])) {
                    $component[$detailKey] = $existingComponents[$index][$detailKey];
                }
            }
        }
        unset($component);

        $manualOverrides = app(PayrollManualOverrides::class)->capture(
            $detail->manual_overrides,
            $existingComponents,
            $components,
            (float) $detail->basic_salary,
            (float) $detail->basic_salary
        );

        // Nominal iuran BPJS boleh diedit manual, tapi BPJS karyawan adalah pengurang
        // dasar PPh 21 dan premi perusahaan yang objek pajak menambah brutonya. Begitu
        // angkanya berubah, PPh 21 harus dihitung ulang agar potongan pajaknya konsisten.
        if ($this->bpjsAmountsChanged($existingComponents, $components)) {
            $components = $this->rebuildPph21Components($run, $detail, $components);
        }

        $totalEarning = $detail->basic_salary;
        $totalDeduction = 0;

        foreach ($components as $comp) {
            if ($comp['type'] === 'earning') {
                $totalEarning += (float) $comp['amount'];
            } elseif ($comp['type'] === 'deduction') {
                $totalDeduction += (float) $comp['amount'];
            }
        }

        $detail->update([
            'components' => $components,
            'total_earning' => $totalEarning,
            'total_deduction' => $totalDeduction,
            'net_salary' => $totalEarning - $totalDeduction,
            'is_manual_edited' => true,
            'manual_overrides' => $manualOverrides,
        ]);

        $this->recalculateRunTotals($run);

        return back()->with('success', 'Detail payroll berhasil diperbarui.');
    }

    public function finalize($id)
    {
        $run = PayrollRun::findOrFail($id);
        $admin = Employee::find(session('admin_id'));

        if ($run->status !== 'draft') {
            return back()->with('error', 'Hanya payroll draft yang bisa di-finalize.');
        }

        $run->update(['status' => 'finalized', 'finalized_at' => now()]);
        $this->applyLoanDeductions($run);
        $this->logAction($run, 'finalized', $admin->id);

        return back()->with('success', 'Payroll berhasil di-finalize.');
    }

    public function publish($id)
    {
        $run = PayrollRun::findOrFail($id);
        $admin = Employee::find(session('admin_id'));

        if ($run->status !== 'finalized') {
            return back()->with('error', 'Hanya payroll finalized yang bisa di-publish.');
        }

        $heldCount = $run->details()->where('is_held', true)->count();

        $run->update(['status' => 'published', 'published_at' => now()]);
        $this->logAction($run, 'published', $admin->id, $heldCount > 0 ? "{$heldCount} slip ditahan, tidak ikut dipublish" : null);
        $this->queuePayslipEmails($run);

        $message = 'Payslip berhasil di-publish. Email slip gaji sedang dikirim ke karyawan.';
        if ($heldCount > 0) {
            $message .= " {$heldCount} slip yang ditahan tidak ikut dipublish.";
        }

        return back()->with('success', $message);
    }

    /**
     * Tahan slip beberapa karyawan sekaligus (dari picker cari + centang, atau satu
     * baris). Slipnya disembunyikan dari karyawan dan tidak ikut dikirim email,
     * sementara slip lain di run yang sama tetap bisa di-publish.
     */
    public function holdDetails(Request $request, $id)
    {
        $run = PayrollRun::findOrFail($id);
        $admin = Employee::find(session('admin_id'));

        $request->validate([
            'detail_ids' => 'required|array|min:1',
            'detail_ids.*' => 'integer',
            'reason' => 'required|string|max:500',
        ], [
            'detail_ids.required' => 'Pilih minimal 1 karyawan.',
        ], ['reason' => 'alasan', 'detail_ids' => 'karyawan']);

        if (! in_array($run->status, PayrollRun::HOLDABLE_STATUSES, true)) {
            return back()->with('error', 'Slip tidak bisa ditahan saat payroll sudah locked.');
        }

        $reason = trim($request->reason);
        $details = PayrollRunDetail::with('employee:id,full_name')
            ->where('payroll_run_id', $run->id)
            ->whereIn('id', $request->detail_ids)
            ->where('is_held', false)
            ->get();

        if ($details->isEmpty()) {
            return back()->with('error', 'Tidak ada slip yang bisa ditahan dari pilihan ini.');
        }

        DB::transaction(function () use ($run, $details, $admin, $reason) {
            foreach ($details as $detail) {
                $detail->update([
                    'is_held' => true,
                    'hold_reason' => $reason,
                    'held_at' => now(),
                    'held_by' => $admin->id,
                ]);
                $this->logAction($run, 'held', $admin->id, ($detail->employee->full_name ?? 'karyawan').': '.$reason);
            }
        });

        $message = $this->slipLabel($details).' ditahan dan tidak terlihat oleh karyawan.';
        if ($run->status === 'published') {
            $message .= ' Email slip yang sudah terkirim sebelumnya tidak bisa ditarik.';
        }

        return back()->with('success', $message);
    }

    /**
     * Lepas tahanan beberapa slip sekaligus. Bila run sudah published, slipnya langsung
     * terlihat dan emailnya dikirim sekarang; bila belum, ikut terkirim saat publish.
     */
    public function releaseDetails(Request $request, $id)
    {
        $run = PayrollRun::findOrFail($id);
        $admin = Employee::find(session('admin_id'));

        $request->validate([
            'detail_ids' => 'required|array|min:1',
            'detail_ids.*' => 'integer',
        ], [
            'detail_ids.required' => 'Pilih minimal 1 karyawan.',
        ], ['detail_ids' => 'karyawan']);

        $details = PayrollRunDetail::with('employee:id,full_name,email')
            ->where('payroll_run_id', $run->id)
            ->whereIn('id', $request->detail_ids)
            ->where('is_held', true)
            ->get();

        if ($details->isEmpty()) {
            return back()->with('error', 'Tidak ada slip ditahan yang bisa dirilis dari pilihan ini.');
        }

        DB::transaction(function () use ($run, $details, $admin) {
            foreach ($details as $detail) {
                $detail->update([
                    'is_held' => false,
                    'hold_reason' => null,
                    'held_at' => null,
                    'held_by' => null,
                ]);
                $this->logAction($run, 'released', $admin->id, $detail->employee->full_name ?? 'karyawan');
            }
        });

        $label = $this->slipLabel($details);

        if ($run->status === 'published') {
            $details
                ->filter(fn (PayrollRunDetail $detail) => filled($detail->employee?->email))
                ->each(fn (PayrollRunDetail $detail) => SendPayslipEmailJob::dispatch($detail->id));

            return back()->with('success', "{$label} dirilis dan sekarang terlihat oleh karyawan. Email slip gaji sedang dikirim.");
        }

        return back()->with('success', "{$label} dirilis dan akan ikut terkirim saat payroll di-publish.");
    }

    /** "Slip Budi" untuk satu orang, "3 slip" untuk beberapa. */
    private function slipLabel(Collection $details): string
    {
        return $details->count() === 1
            ? 'Slip '.($details->first()->employee->full_name ?? 'karyawan')
            : $details->count().' slip';
    }

    /**
     * Regenerate data otomatis untuk satu karyawan saja. Setelah finalize/publish ini
     * hanya boleh untuk slip yang ditahan; potongan cicilan pinjamannya dibatalkan lalu
     * dipotong ulang supaya saldo pinjaman tetap mengikuti angka slip yang baru.
     */
    public function regenerateDetail($runId, $detailId)
    {
        $run = PayrollRun::findOrFail($runId);
        $detail = PayrollRunDetail::with('employee:id,full_name')->where('payroll_run_id', $runId)->findOrFail($detailId);
        $admin = Employee::find(session('admin_id'));

        if (! $detail->isEditableIn($run)) {
            return back()->with('error', 'Regenerate per karyawan hanya bisa saat status draft, atau slipnya sedang ditahan.');
        }

        $name = $detail->employee->full_name ?? 'karyawan';
        $employeeId = (int) $detail->employee_id;
        $loansApplied = $run->status !== 'draft';

        try {
            DB::transaction(function () use ($run, $detail, $admin, $name, $employeeId, $loansApplied) {
                $this->regenerateSingleDetail($run, $detail, $employeeId, $loansApplied);
                $this->recalculateRunTotals($run);
                $this->logAction($run, 'regenerated', $admin->id, "Regenerate 1 karyawan: {$name}");
            });
        } catch (ModelNotFoundException) {
            return back()->with('error', "Data payroll {$name} untuk periode ini tidak ditemukan, regenerate dibatalkan.");
        }

        return back()->with('success', "Data otomatis {$name} berhasil di-regenerate tanpa menghapus perubahan manual.");
    }

    /**
     * Isi regenerateDetail(); dipanggil di dalam transaksi. Bila karyawan tidak lagi
     * memenuhi syarat payroll periode ini (mis. data payroll-nya dihapus), tidak ada
     * detail baru yang terbentuk dan exception-nya membatalkan seluruh transaksi,
     * supaya slip lamanya tidak ikut hilang.
     */
    private function regenerateSingleDetail(PayrollRun $run, PayrollRunDetail $detail, int $employeeId, bool $loansApplied): void
    {
        if ($loansApplied) {
            $this->revertLoanDeductions($run, $detail);
            $detail->refresh();
        }

        // Penyesuaian yang sudah tertempel di slip lama dikembalikan ke pending supaya
        // ikut lagi di slip baru, bukan hilang bersama baris detail yang dihapus.
        PayrollAdjustment::where('employee_id', $employeeId)
            ->where('payroll_run_id', $run->id)
            ->where('status', 'applied')
            ->update(['status' => 'pending', 'payroll_run_id' => null]);

        $snapshots = collect([$employeeId => $detail]);
        $detail->delete();
        $this->generateDetails($run, [$employeeId]);

        $run->details()->where('employee_id', $employeeId)->firstOrFail();

        $this->restoreManualOverrides($run, $snapshots);
        $this->restoreHoldState($run, $snapshots);

        if ($loansApplied) {
            $this->applyLoanDeductions($run, $run->details()->where('employee_id', $employeeId)->first());
        }
    }

    /**
     * Regenerate menghapus lalu membuat ulang baris detail, jadi status tahan slip
     * dibawa dari snapshot lama ke baris barunya.
     */
    private function restoreHoldState(PayrollRun $run, Collection $snapshots): void
    {
        $held = $snapshots->filter(fn ($old) => $old instanceof PayrollRunDetail && $old->is_held);

        foreach ($held as $employeeId => $old) {
            $run->details()->where('employee_id', $employeeId)->update([
                'is_held' => true,
                'hold_reason' => $old->hold_reason,
                'held_at' => $old->held_at,
                'held_by' => $old->held_by,
            ]);
        }
    }

    public function unpublish($id)
    {
        $run = PayrollRun::findOrFail($id);
        $admin = Employee::find(session('admin_id'));

        if ($run->status !== 'published') {
            return back()->with('error', 'Hanya payroll published yang bisa di-unpublish.');
        }

        $run->update(['status' => 'finalized', 'published_at' => null]);
        $this->logAction($run, 'unpublished', $admin->id);

        return back()->with('success', 'Payslip berhasil di-unpublish.');
    }

    public function lock($id)
    {
        $run = PayrollRun::findOrFail($id);
        $admin = Employee::find(session('admin_id'));

        if (! in_array($run->status, ['finalized', 'published'])) {
            return back()->with('error', 'Hanya payroll finalized/published yang bisa di-lock.');
        }

        // Slip yang ditahan masih menunggu perbaikan. Lock akan membekukannya dalam
        // keadaan tersembunyi, jadi semuanya harus dirilis dulu.
        $heldCount = $run->details()->where('is_held', true)->count();
        if ($heldCount > 0) {
            return back()->with('error', "Masih ada {$heldCount} slip yang ditahan. Rilis dulu sebelum lock payroll.");
        }

        $run->update(['status' => 'locked', 'locked_at' => now()]);
        $this->logAction($run, 'locked', $admin->id);

        return back()->with('success', 'Payroll berhasil di-lock. Data tidak bisa diubah.');
    }

    public function unlock($id)
    {
        $run = PayrollRun::findOrFail($id);
        $admin = Employee::find(session('admin_id'));

        if ($run->status !== 'locked') {
            return back()->with('error', 'Hanya payroll locked yang bisa di-unlock.');
        }

        // Unlock selalu kembali ke finalized (belum di-publish), jadi tanggal publish ikut
        // dihapus. Tanpa ini, lock berikutnya tanpa Publish ulang akan menampilkan slip lagi.
        $run->update(['status' => 'finalized', 'locked_at' => null, 'published_at' => null]);
        $this->logAction($run, 'unlocked', $admin->id);

        return back()->with('success', 'Payroll berhasil di-unlock.');
    }

    public function reopen($id)
    {
        $run = PayrollRun::findOrFail($id);
        $admin = Employee::find(session('admin_id'));

        if ($run->status !== 'finalized') {
            return back()->with('error', 'Hanya payroll finalized yang bisa di-reopen.');
        }

        $run->update(['status' => 'draft', 'finalized_at' => null]);
        // Potongan cicilan dibatalkan saat mundur ke draft. Tanpa ini, finalize
        // berikutnya (apalagi setelah regenerate) memotong saldo pinjaman lagi.
        $this->revertLoanDeductions($run);
        $this->logAction($run, 'reopened', $admin->id);

        return back()->with('success', 'Payroll di-reopen ke draft.');
    }

    public function regenerate($id)
    {
        $run = PayrollRun::findOrFail($id);
        $admin = Employee::find(session('admin_id'));

        if ($run->status !== 'draft') {
            return back()->with('error', 'Hanya payroll draft yang bisa di-regenerate.');
        }

        DB::transaction(function () use ($run, $admin) {
            $snapshots = $run->details()->get()->keyBy('employee_id');
            $employeeIds = $snapshots->keys()->all();

            $run->details()->delete();
            $this->generateDetails($run, $employeeIds);
            $this->restoreManualOverrides($run, $snapshots);
            $this->restoreHoldState($run, $snapshots);
            $this->recalculateRunTotals($run);
            $this->logAction($run, 'regenerated', $admin->id);
        });

        return back()->with('success', 'Data otomatis berhasil di-regenerate tanpa menghapus perubahan manual.');
    }

    private function restoreManualOverrides(PayrollRun $run, Collection $snapshots): void
    {
        $overrides = app(PayrollManualOverrides::class);
        $details = $run->details()->with('employee.activePayroll')->get();

        foreach ($details as $detail) {
            $old = $snapshots->get($detail->employee_id);
            if (! $old instanceof PayrollRunDetail || ! $old->is_manual_edited) {
                continue;
            }

            $ledger = is_array($old->manual_overrides) && $old->manual_overrides !== []
                ? $old->manual_overrides
                : $overrides->deriveLegacy($old, $detail);

            if ($ledger === []) {
                continue;
            }

            $generatedBasic = (float) $detail->basic_salary;
            $generatedComponents = is_array($detail->components) ? $detail->components : [];
            $manualBasic = $overrides->basicSalary($generatedBasic, $ledger);
            $merged = $overrides->apply($generatedComponents, $ledger);

            $detail->setAttribute('basic_salary', $manualBasic);
            if (round($generatedBasic, 2) !== round($manualBasic, 2)
                || $this->bpjsAmountsChanged($generatedComponents, $merged)) {
                $merged = $this->rebuildPph21Components($run, $detail, $merged);
                $merged = $overrides->apply(
                    $merged,
                    $ledger,
                    fn (array $component) => $this->isManualTaxComponent($component)
                );
            }

            $totals = $overrides->totals($manualBasic, $merged);
            $detail->update([
                'basic_salary' => $manualBasic,
                'components' => $merged,
                'total_earning' => $totals['total_earning'],
                'total_deduction' => $totals['total_deduction'],
                'net_salary' => $totals['net_salary'],
                'is_manual_edited' => true,
                'manual_overrides' => $ledger,
            ]);
        }
    }

    private function isManualTaxComponent(array $component): bool
    {
        return $this->isAutoTaxComponent($component)
            || $this->isPph21DeductionComponent($component)
            || $this->isLegacyTaxAllowanceComponent($component);
    }

    public function injectBpjs($id)
    {
        $run = PayrollRun::findOrFail($id);
        $admin = Employee::find(session('admin_id'));
        $periodDate = Carbon::parse($run->period.'-01');
        $periodStart = $periodDate->copy()->startOfMonth();

        $details = $run->details()->with('employee.activePayroll')->get();
        $injected = 0;

        foreach ($details as $detail) {
            $payroll = $detail->employee?->activePayroll;
            if (! $payroll) {
                continue;
            }

            $comps = is_array($detail->components) ? $detail->components : json_decode($detail->components, true) ?? [];

            // Remove ALL existing BPJS components (both old combined and new split)
            $comps = array_values(array_filter($comps, function ($c) {
                $name = $c['name'] ?? '';

                return ! str_contains($name, 'BPJS')
                    && ! in_array($name, ['JHT Karyawan', 'JHT Perusahaan', 'JKK Perusahaan', 'JKM Perusahaan', 'JP Karyawan', 'JP Perusahaan'], true);
            }));

            // Recalculate totals from remaining non-BPJS components
            $totalEarning = (float) $detail->basic_salary;
            $totalDeduction = 0;
            foreach ($comps as $c) {
                if (($c['type'] ?? '') === 'earning') {
                    $totalEarning += (float) ($c['amount'] ?? 0);
                } elseif (($c['type'] ?? '') === 'deduction') {
                    $totalDeduction += (float) ($c['amount'] ?? 0);
                }
            }

            // Calculate fresh BPJS
            $bpjsCalc = new BpjsCalculator($periodStart->format('Y-m-d'));
            $bpjs = $bpjsCalc->calculate((float) $payroll->basic_salary);
            $bpjs = $this->filterBpjsByRegistration($payroll, $bpjs, $periodStart);

            // ── BPJS Karyawan: tiap program jadi baris terpisah ──
            if ($bpjs['kesehatan']['employee'] > 0) {
                $comps[] = ['id' => null, 'name' => 'BPJS Kesehatan', 'type' => 'deduction', 'category' => 'recurring',
                    'amount' => $bpjs['kesehatan']['employee'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '1% x Rp '.number_format($bpjs['kesehatan']['basis'], 0, ',', '.')];
                $totalDeduction += $bpjs['kesehatan']['employee'];
            }
            if ($bpjs['jht']['employee'] > 0) {
                $comps[] = ['id' => null, 'name' => 'JHT Karyawan', 'type' => 'deduction', 'category' => 'recurring',
                    'amount' => $bpjs['jht']['employee'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '2% x Rp '.number_format($bpjs['jht']['basis'], 0, ',', '.')];
                $totalDeduction += $bpjs['jht']['employee'];
            }
            if ($bpjs['jp']['employee'] > 0) {
                $comps[] = ['id' => null, 'name' => 'JP Karyawan', 'type' => 'deduction', 'category' => 'recurring',
                    'amount' => $bpjs['jp']['employee'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '1% x Rp '.number_format($bpjs['jp']['basis'], 0, ',', '.')];
                $totalDeduction += $bpjs['jp']['employee'];
            }

            // ── BPJS Perusahaan: tiap program jadi baris terpisah (info only) ──
            if ($bpjs['kesehatan']['company'] > 0) {
                $comps[] = ['id' => null, 'name' => 'BPJS Kesehatan Perusahaan', 'type' => 'info', 'category' => 'info',
                    'amount' => $bpjs['kesehatan']['company'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '4% x Rp '.number_format($bpjs['kesehatan']['basis'], 0, ',', '.')];
            }
            if ($bpjs['jht']['company'] > 0) {
                $comps[] = ['id' => null, 'name' => 'JHT Perusahaan', 'type' => 'info', 'category' => 'info',
                    'amount' => $bpjs['jht']['company'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '3.7% x Rp '.number_format($bpjs['jht']['basis'], 0, ',', '.')];
            }
            if ($bpjs['jkk']['company'] > 0) {
                $comps[] = ['id' => null, 'name' => 'JKK Perusahaan', 'type' => 'info', 'category' => 'info',
                    'amount' => $bpjs['jkk']['company'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '0.24% x Rp '.number_format($bpjs['jkk']['basis'], 0, ',', '.')];
            }
            if ($bpjs['jkm']['company'] > 0) {
                $comps[] = ['id' => null, 'name' => 'JKM Perusahaan', 'type' => 'info', 'category' => 'info',
                    'amount' => $bpjs['jkm']['company'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '0.3% x Rp '.number_format($bpjs['jkm']['basis'], 0, ',', '.')];
            }
            if ($bpjs['jp']['company'] > 0) {
                $comps[] = ['id' => null, 'name' => 'JP Perusahaan', 'type' => 'info', 'category' => 'info',
                    'amount' => $bpjs['jp']['company'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '2% x Rp '.number_format($bpjs['jp']['basis'], 0, ',', '.')];
            }

            $detail->update([
                'components' => $comps,
                'total_earning' => $totalEarning,
                'total_deduction' => $totalDeduction,
                'net_salary' => $totalEarning - $totalDeduction,
            ]);

            $injected++;
        }

        $this->recalculateRunTotals($run);
        $this->logAction($run, 'inject_bpjs', $admin->id, "BPJS diinjeksi ke {$injected} karyawan");

        return back()->with('success', "BPJS berhasil diinjeksi ke {$injected} karyawan.");
    }

    public function destroy($id)
    {
        $run = PayrollRun::findOrFail($id);

        if (in_array($run->status, ['published', 'locked'])) {
            return back()->with('error', 'Tidak bisa hapus payroll yang sudah published/locked.');
        }

        // Saldo pinjaman dikembalikan dulu selagi detail masih ada, supaya cicilan
        // yang sudah terpotong tidak hilang bersama payroll run yang dihapus.
        $this->revertLoanDeductions($run);

        $run->details()->delete();
        $run->logs()->delete();
        $run->delete();

        return redirect()->route('admin.payroll-runs.index')->with('success', 'Payroll run berhasil dihapus.');
    }

    private function logAction(PayrollRun $run, string $action, int $performedBy, ?string $notes = null): void
    {
        // Aksi dari akun teknis tidak dicatat di Riwayat Aksi. Penyaringnya per-AKUN
        // (email), bukan per-role: admin HR yang kebetulan ber-role superadmin tetap
        // tercatat seperti biasa. Karena disaring di titik pencatatan, barisnya memang
        // tidak pernah dibuat sehingga tidak bisa ditelusuri lagi dari database.
        if ($this->isUnloggedActor($performedBy)) {
            return;
        }

        PayrollLog::create([
            'payroll_run_id' => $run->id,
            'action' => $action,
            'performed_by' => $performedBy,
            'notes' => $notes,
        ]);
    }

    /** Pelaku yang aksinya dikecualikan dari Riwayat Aksi (lihat UNLOGGED_ACTOR_EMAILS). */
    private function isUnloggedActor(?int $employeeId): bool
    {
        if (! $employeeId) {
            return false;
        }

        $email = Employee::whereKey($employeeId)->value('email');

        return $email && in_array(strtolower(trim($email)), self::UNLOGGED_ACTOR_EMAILS, true);
    }

    private function queuePayslipEmails(PayrollRun $run): void
    {
        PayrollRunDetail::with('employee:id,email')
            ->where('payroll_run_id', $run->id)
            ->where('is_held', false)
            ->get()
            ->filter(fn (PayrollRunDetail $detail) => filled($detail->employee?->email))
            ->each(fn (PayrollRunDetail $detail) => SendPayslipEmailJob::dispatch($detail->id));
    }

    private function generateDetails(PayrollRun $run, array $employeeIds = []): void
    {
        $admin = Employee::find(session('admin_id'));

        $periodDate = Carbon::parse($run->period.'-01');
        $periodStart = $periodDate->copy()->startOfMonth();
        $periodEnd = $periodDate->copy()->endOfMonth();

        // Acuan keluar karyawan = hari kerja terakhir (fallback ke tanggal resign bila kosong).
        $exitInPeriod = fn ($q) => $q->whereRaw(
            'COALESCE(last_working_date, resign_date) BETWEEN ? AND ?',
            [$periodStart->toDateString(), $periodEnd->toDateString()]
        );

        // Get payrolls for selected employees.
        // Sertakan juga karyawan yang resign di periode ini agar payroll bulan terakhirnya
        // tetap tergenerate — meski saat resign EmployeePayroll-nya sudah dinonaktifkan.
        $query = EmployeePayroll::whereHas('employee', function ($q) use ($admin, $exitInPeriod) {
                $q->where('company_id', $admin->company_id)
                    ->where(function ($sub) use ($exitInPeriod) {
                        $sub->where('is_active', true)->orWhere($exitInPeriod);
                    });
            })
            ->where(function ($q) use ($exitInPeriod) {
                // Payroll aktif, ATAU payroll (nonaktif) milik karyawan yang keluar di periode ini.
                $q->where('is_active', true)
                    ->orWhereHas('employee', $exitInPeriod);
            });

        if (! empty($employeeIds)) {
            $query->whereIn('employee_id', $employeeIds);
        }

        // Satu payroll per karyawan: utamakan yang aktif, lalu effective_date terbaru.
        $payrolls = $query->with(['employee', 'employee.kpiLevel'])->get()
            ->sortByDesc('effective_date')
            ->sortByDesc(fn ($p) => $p->is_active ? 1 : 0)
            ->unique('employee_id')
            ->values();

        // Collect holiday dates for the period
        $holidayDates = Holiday::where('company_id', $admin->company_id)
            ->whereBetween('date', [$periodStart, $periodEnd])
            ->pluck('date')
            ->map(fn ($d) => Carbon::parse($d)->format('Y-m-d'))
            ->toArray();

        $dailyReportLateData = $this->dailyReportLateDataFor(
            $run,
            $payrolls->pluck('employee.email'),
            $periodStart,
            $periodEnd
        );

        $totalDaysInMonth = $periodEnd->day;

        foreach ($payrolls as $payroll) {
            $empId = $payroll->employee_id;
            $employee = $payroll->employee;

            // === PRO-RATE: Join / Resign mid-period (berbasis HARI KERJA TERJADWAL) ===
            // Rasio = hari kerja terjadwal yang dijalani / total hari kerja terjadwal bulan itu.
            $proRateReason = null;
            $effectiveStart = $periodStart->copy();
            $effectiveEnd = $periodEnd->copy();
            $prorated = false;

            // Join mid-month → mulai dihitung dari tanggal join.
            if ($employee->join_date) {
                $joinDate = Carbon::parse($employee->join_date);
                if ($joinDate->between($periodStart, $periodEnd) && $joinDate->gt($periodStart)) {
                    $effectiveStart = $joinDate->copy();
                    $proRateReason = 'Join '.$joinDate->format('d/m');
                    $prorated = true;
                }
            }

            // Keluar mid-month — pakai hari kerja terakhir (fallback tanggal resign).
            $exitDateRaw = $employee->last_working_date ?: $employee->resign_date;
            if ($exitDateRaw) {
                $exitDate = Carbon::parse($exitDateRaw);
                if ($exitDate->between($periodStart, $periodEnd) && $exitDate->lt($periodEnd)) {
                    $effectiveEnd = $exitDate->copy();
                    $proRateReason = ($proRateReason ? $proRateReason.', ' : '').'Kerja s/d '.$exitDate->format('d/m');
                    $prorated = true;
                }
            }

            // Pembagi = hari kerja SEBULAN PENUH berbasis pola hari kerja mingguan.
            // Hari libur nasional dihitung kerja HANYA bila karyawan memang ada shift di
            // hari libur itu (mis. security). Kalau tidak, libur tidak dihitung.
            // Untuk assignment-only, pola mingguan + kebiasaan kerja-saat-libur disimpulkan
            // dari jadwalnya lalu diterapkan sebulan penuh.
            // Tanpa jadwal sama sekali → 0, fallback ke hari kalender.
            $scheduledDaysInMonth = ScheduledWorkingDays::monthlyWorkingDays($employee, $periodStart, $periodEnd, $holidayDates);
            $usesSchedule = $scheduledDaysInMonth > 0;
            $totalDaysRef = $usesSchedule ? $scheduledDaysInMonth : $totalDaysInMonth;

            if ($prorated) {
                // Pembilang = hari kerja terjadwal yang dijalani (lompati OFF; libur yang ada
                // shift-nya tetap dihitung kerja karena override menang atas libur).
                $workedDays = $usesSchedule
                    ? ScheduledWorkingDays::count($employee, $effectiveStart, $effectiveEnd, $holidayDates, forPayroll: true)
                    : ($effectiveStart->copy()->startOfDay()->diffInDays($effectiveEnd->copy()->startOfDay()) + 1);
                $proRateRatio = $totalDaysRef > 0 ? min(1, $workedDays / $totalDaysRef) : 1;
            } else {
                $workedDays = $totalDaysRef;
                $proRateRatio = 1;
            }

            $proRateDayLabel = $usesSchedule ? 'hari kerja' : 'hari';

            // === SALARY REVISION MID-PERIOD ===
            $basicSalary = (float) $payroll->basic_salary;
            $salaryRevisionNote = null;

            // Ambil 2 record gaji terbaru yang VALID (basic_salary > 0). Record gaji 0
            // (placeholder/invalid, mis. terbentuk saat karyawan baru dibuat) diabaikan
            // agar tidak salah dianggap "revisi gaji" dan mencampur nilai jadi lebih kecil.
            $allPayrolls = EmployeePayroll::where('employee_id', $empId)
                ->where('effective_date', '<=', $periodEnd)
                ->where('basic_salary', '>', 0)
                ->orderBy('effective_date', 'desc')
                ->take(2)
                ->get();

            // Kalau gaji utama 0 (record aktif ternyata placeholder), pakai gaji valid terbaru.
            if ($basicSalary <= 0 && $allPayrolls->isNotEmpty()) {
                $basicSalary = (float) $allPayrolls[0]->basic_salary;
            }

            if ($allPayrolls->count() > 1) {
                $currentPayroll = $allPayrolls[0];
                $previousPayroll = $allPayrolls[1];
                $effectiveDate = Carbon::parse($currentPayroll->effective_date);

                if ($effectiveDate->between($periodStart, $periodEnd) && $effectiveDate->day > 1) {
                    $daysOld = $effectiveDate->day - 1;
                    $daysNew = $totalDaysInMonth - $daysOld;
                    $oldSalary = (float) $previousPayroll->basic_salary;
                    $newSalary = (float) $currentPayroll->basic_salary;
                    if ($oldSalary !== $newSalary) {
                        $basicSalary = round((($oldSalary * $daysOld) + ($newSalary * $daysNew)) / $totalDaysInMonth, 0);
                        $salaryRevisionNote = "Revisi gaji tgl {$effectiveDate->day}: Rp ".number_format($oldSalary, 0, ',', '.').' → Rp '.number_format($newSalary, 0, ',', '.');
                    }
                }
            }

            // Apply pro-rate to basic salary
            $proratedBasic = round($basicSalary * $proRateRatio, 0);

            // 1. Get manual components that apply to this payroll period. A resign
            // process closes assignments by setting is_active=false + end_date, so
            // the date range remains the source of truth for the employee's final month.
            $empComponents = EmployeePayrollComponent::where('employee_id', $empId)
                ->where(function ($q) {
                    $q->where('is_active', true)
                        ->orWhereNotNull('end_date');
                })
                ->where('start_date', '<=', $periodEnd)
                ->where(function ($q) use ($periodStart) {
                    $q->whereNull('end_date')
                        ->orWhere('end_date', '>=', $periodStart);
                })
                ->with('component')
                ->get();

            $components = [];
            $totalEarning = $proratedBasic;
            $totalDeduction = 0;

            // Add pro-rate info component if applicable
            if ($proRateRatio < 1) {
                $components[] = [
                    'id' => null,
                    'name' => 'Pro-Rate Gaji',
                    'type' => 'info',
                    'category' => 'info',
                    'amount' => 0,
                    'is_taxable' => false,
                    'is_auto' => true,
                    'detail' => "{$workedDays}/{$totalDaysRef} {$proRateDayLabel} ({$proRateReason})",
                ];
            }
            if ($salaryRevisionNote) {
                $components[] = [
                    'id' => null,
                    'name' => 'Revisi Gaji',
                    'type' => 'info',
                    'category' => 'info',
                    'amount' => 0,
                    'is_taxable' => false,
                    'is_auto' => true,
                    'detail' => $salaryRevisionNote,
                ];
            }

            // Process manual (non-auto) components at their full assigned amount. Join/resign
            // pro-rate applies to basic salary; components flagged prorate_on_join also take the
            // same ratio in the month the employee joins (not in a resign-only month).
            $joinedThisPeriod = $employee->join_date
                && Carbon::parse($employee->join_date)->between($periodStart, $periodEnd)
                && Carbon::parse($employee->join_date)->gt($periodStart);
            foreach ($empComponents as $ec) {
                $comp = $ec->component;
                if ($comp->is_auto) {
                    continue;
                }

                if (LoanPayrollComponentSync::isLoanComponentName($comp->name)) {
                    continue;
                }

                $amount = round((float) $ec->amount, 0);
                $line = [
                    'id' => $comp->id,
                    'name' => $comp->name,
                    'type' => $comp->type,
                    'category' => $comp->category,
                    'amount' => $amount,
                    'is_taxable' => $comp->is_taxable,
                    'is_auto' => false,
                ];

                if ($comp->prorate_on_join && $joinedThisPeriod && $proRateRatio < 1) {
                    $line['amount'] = $amount = round($amount * $proRateRatio, 0);
                    $line['detail'] = "Pro-rate {$workedDays}/{$totalDaysRef} {$proRateDayLabel} dari Rp "
                        .number_format((float) $ec->amount, 0, ',', '.')." ({$proRateReason})";
                }

                $components[] = $line;

                if ($comp->type === 'earning') {
                    $totalEarning += $amount;
                } else {
                    $totalDeduction += $amount;
                }
            }

            // 2. Auto-calculate: Keterlambatan & Alpha (skip if exempt)
            if (! $payroll->is_exempt_penalty) {
                // Tarif sanksi laporan harian tetap dari data payroll; tarif per level hanya untuk presensi.
                $latePenalty = (float) ($payroll->late_penalty_per_day ?? 50000);
                $clockInPenalty = $this->clockInPenaltyPerDay($latePenalty, $employee, $run->period);

                if ($clockInPenalty > 0) {
                    $lateData = $this->calculateLatePenalty($empId, $periodStart, $periodEnd, $holidayDates, $clockInPenalty);
                    if ($lateData['days'] > 0) {
                        $components[] = [
                            'id' => null,
                            'name' => 'Potongan Keterlambatan',
                            'type' => 'deduction',
                            'category' => 'recurring',
                            'amount' => $lateData['amount'],
                            'is_taxable' => false,
                            'is_auto' => true,
                            'detail' => $lateData['days'].' hari × Rp '.number_format($clockInPenalty, 0, ',', '.'),
                            'penalty' => [
                                'source' => 'Data presensi',
                                'count' => $lateData['days'],
                                'unit_label' => 'hari terlambat',
                                'unit_amount' => $clockInPenalty,
                            ],
                            'lines' => $lateData['lines'],
                        ];
                        $totalDeduction += $lateData['amount'];
                    }
                }

                $employeeDailyReportLate = $this->excludeFullDayLeaveFromReportLate(
                    $dailyReportLateData[strtolower((string) $employee->email)] ?? ['days' => 0, 'dates' => []],
                    $employee ?: $empId,
                    $periodStart,
                    $periodEnd
                );
                $disciplineLateDays = (int) ($employeeDailyReportLate['days'] ?? 0);
                if ($disciplineLateDays > 0 && $latePenalty > 0) {
                    $disciplineComponent = $this->buildDisciplinePenaltyComponent(
                        $disciplineLateDays,
                        $latePenalty,
                        $employeeDailyReportLate['dates'] ?? [],
                        $employeeDailyReportLate['missing_dates'] ?? []
                    );
                    $components[] = $disciplineComponent;
                    $totalDeduction += $disciplineComponent['amount'];
                }

                // LHP dikumpulkan lewat batas: tarif sama dengan terlambat clock in (per level).
                $lhpData = $clockInPenalty > 0
                    ? $this->calculateLhpLatePenalty($empId, $periodStart, $periodEnd, $clockInPenalty)
                    : ['days' => 0];
                if ($lhpData['days'] > 0) {
                    $components[] = [
                        'id' => null,
                        'name' => 'Denda Keterlambatan LHP',
                        'type' => 'deduction',
                        'category' => 'recurring',
                        'amount' => $lhpData['amount'],
                        'is_taxable' => false,
                        'is_auto' => true,
                        'detail' => $lhpData['days'].' LHP × Rp '.number_format($clockInPenalty, 0, ',', '.'),
                        'penalty' => [
                            'source' => 'Data LHP (batas pengumpulan)',
                            'count' => $lhpData['days'],
                            'unit_label' => 'LHP terlambat',
                            'unit_amount' => $clockInPenalty,
                        ],
                        'lines' => $lhpData['lines'],
                    ];
                    $totalDeduction += $lhpData['amount'];
                }

                // Alpha
                $alphaData = $this->calculateAlphaPenalty($empId, $periodStart, $periodEnd, $holidayDates, $payroll->basic_salary);
                if ($alphaData['days'] > 0) {
                    $components[] = [
                        'id' => null,
                        'name' => 'Potongan Alpha',
                        'type' => 'deduction',
                        'category' => 'recurring',
                        'amount' => $alphaData['amount'],
                        'is_taxable' => false,
                        'is_auto' => true,
                        'detail' => $alphaData['days'].' hari × Rp '.number_format($alphaData['per_day'], 0, ',', '.'),
                        'penalty' => [
                            'source' => 'Data presensi dan jadwal kerja',
                            'count' => $alphaData['days'],
                            'unit_label' => 'hari alpha',
                            'unit_amount' => $alphaData['per_day'],
                        ],
                        'lines' => $alphaData['lines'],
                    ];
                    $totalDeduction += $alphaData['amount'];
                }
            }

            // 3. Auto-calculate: Lembur
            $overtimeMultiplier = (float) ($payroll->overtime_multiplier ?? 1);
            if ($overtimeMultiplier > 0 && ! $this->skipsOvertime($run->period, $empId)) {
                $overtimeData = $this->calculateOvertime($empId, $periodStart, $periodEnd, $holidayDates, $payroll->basic_salary, $overtimeMultiplier);
                if ($overtimeData['total_amount'] > 0) {
                    $components[] = [
                        'id' => null,
                        'name' => 'Lembur',
                        'type' => 'earning',
                        'category' => 'recurring',
                        'amount' => $overtimeData['total_amount'],
                        'is_taxable' => true,
                        'is_auto' => true,
                        'detail' => $overtimeData['detail'],
                        'lines' => $overtimeData['lines'],
                    ];
                    $totalEarning += $overtimeData['total_amount'];
                }
            }

            // 4. Apply pending adjustments for this period
            $pendingAdjustments = PayrollAdjustment::where('employee_id', $empId)
                ->where('target_period', $run->period)
                ->where('status', 'pending')
                ->get();

            foreach ($pendingAdjustments as $adj) {
                $components[] = [
                    'id' => null,
                    'name' => ucfirst($adj->type).': '.$adj->name,
                    'type' => $adj->earning_type,
                    'category' => 'one-time',
                    'amount' => (float) $adj->amount,
                    'is_taxable' => $adj->earning_type === 'earning',
                    'is_auto' => true,
                    'detail' => $adj->notes,
                ];

                if ($adj->earning_type === 'earning') {
                    $totalEarning += (float) $adj->amount;
                } else {
                    $totalDeduction += (float) $adj->amount;
                }

                $adj->update(['status' => 'applied', 'payroll_run_id' => $run->id]);
            }

            // 5. Auto-calculate: Pinjaman karyawan
            foreach ($this->loanDeductionComponents($empId, $run->period, $run->id) as $loanComponent) {
                $components[] = $loanComponent;
                $totalDeduction += (float) $loanComponent['amount'];
            }

            // 6. Auto-calculate: BPJS (tiap program jadi komponen terpisah)
            $bpjsCalc = new BpjsCalculator($periodStart->format('Y-m-d'));
            $bpjs = $bpjsCalc->calculate((float) $payroll->basic_salary);
            $bpjs = $this->filterBpjsByRegistration($payroll, $bpjs, $periodStart);

            // BPJS Karyawan — masing-masing program sebagai deduction terpisah
            if ($bpjs['kesehatan']['employee'] > 0) {
                $components[] = ['id' => null, 'name' => 'BPJS Kesehatan', 'type' => 'deduction', 'category' => 'recurring',
                    'amount' => $bpjs['kesehatan']['employee'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '1% x Rp '.number_format($bpjs['kesehatan']['basis'], 0, ',', '.')];
                $totalDeduction += $bpjs['kesehatan']['employee'];
            }
            if ($bpjs['jht']['employee'] > 0) {
                $components[] = ['id' => null, 'name' => 'JHT Karyawan', 'type' => 'deduction', 'category' => 'recurring',
                    'amount' => $bpjs['jht']['employee'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '2% x Rp '.number_format($bpjs['jht']['basis'], 0, ',', '.')];
                $totalDeduction += $bpjs['jht']['employee'];
            }
            if ($bpjs['jp']['employee'] > 0) {
                $components[] = ['id' => null, 'name' => 'JP Karyawan', 'type' => 'deduction', 'category' => 'recurring',
                    'amount' => $bpjs['jp']['employee'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '1% x Rp '.number_format($bpjs['jp']['basis'], 0, ',', '.')];
                $totalDeduction += $bpjs['jp']['employee'];
            }

            // BPJS Perusahaan — masing-masing program sebagai info terpisah
            if ($bpjs['kesehatan']['company'] > 0) {
                $components[] = ['id' => null, 'name' => 'BPJS Kesehatan Perusahaan', 'type' => 'info', 'category' => 'info',
                    'amount' => $bpjs['kesehatan']['company'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '4% x Rp '.number_format($bpjs['kesehatan']['basis'], 0, ',', '.')];
            }
            if ($bpjs['jht']['company'] > 0) {
                $components[] = ['id' => null, 'name' => 'JHT Perusahaan', 'type' => 'info', 'category' => 'info',
                    'amount' => $bpjs['jht']['company'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '3.7% x Rp '.number_format($bpjs['jht']['basis'], 0, ',', '.')];
            }
            if ($bpjs['jkk']['company'] > 0) {
                $components[] = ['id' => null, 'name' => 'JKK Perusahaan', 'type' => 'info', 'category' => 'info',
                    'amount' => $bpjs['jkk']['company'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '0.24% x Rp '.number_format($bpjs['jkk']['basis'], 0, ',', '.')];
            }
            if ($bpjs['jkm']['company'] > 0) {
                $components[] = ['id' => null, 'name' => 'JKM Perusahaan', 'type' => 'info', 'category' => 'info',
                    'amount' => $bpjs['jkm']['company'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '0.3% x Rp '.number_format($bpjs['jkm']['basis'], 0, ',', '.')];
            }
            if ($bpjs['jp']['company'] > 0) {
                $components[] = ['id' => null, 'name' => 'JP Perusahaan', 'type' => 'info', 'category' => 'info',
                    'amount' => $bpjs['jp']['company'], 'is_taxable' => false, 'is_auto' => true,
                    'detail' => '2% x Rp '.number_format($bpjs['jp']['basis'], 0, ',', '.')];
            }

            // 7. Auto-calculate: PPh 21
            $pph21 = $this->buildPph21Components(
                $payroll,
                $periodStart,
                $periodEnd,
                $proratedBasic,
                $components,
                (float) $bpjs['employee_total']
            );
            $components = array_merge($components, $pph21['components']);
            $totalEarning += $pph21['earning_delta'];
            $totalDeduction += $pph21['deduction_delta'];

            PayrollRunDetail::create([
                'payroll_run_id' => $run->id,
                'employee_id' => $empId,
                'basic_salary' => $proratedBasic,
                'total_earning' => $totalEarning,
                'total_deduction' => $totalDeduction,
                'net_salary' => $totalEarning - $totalDeduction,
                'components' => $components,
            ]);
        }

        $this->recalculateRunTotals($run);
    }

    /**
     * Hitung PPh 21 seorang karyawan untuk satu periode, lalu rakit komponen pajaknya
     * (tunjangan gross-up, potongan PPh 21, dan refund di bulan terakhir).
     *
     * Dipakai bersama oleh generateDetails() dan updateDetail(). Yang terakhir
     * memanggilnya ulang ketika nominal BPJS diedit manual, karena iuran BPJS karyawan
     * adalah pengurang dasar PPh 21 sedangkan premi perusahaan yang objek pajak
     * (JKK, JKM, Kesehatan 4%) justru menambah brutonya — tanpa hitung ulang,
     * potongan pajaknya jadi tidak konsisten dengan angka BPJS yang baru.
     *
     * @param  float  $basicForBruto      Gaji pokok dasar bruto pajak (prorata bila ada).
     * @param  array  $components         Komponen NON-pajak, sudah termasuk BPJS.
     * @param  float  $bpjsEmployeeTotal  Total iuran BPJS karyawan (pengurang).
     * @return array{components: array, earning_delta: float, deduction_delta: float}
     */
    private function buildPph21Components(
        EmployeePayroll $payroll,
        Carbon $periodStart,
        Carbon $periodEnd,
        float $basicForBruto,
        array $components,
        float $bpjsEmployeeTotal
    ): array {
        $employee = $payroll->employee;
        $empId = $payroll->employee_id;

        $ptkpStatus = $employee->ptkp_status ?? $payroll->ptkp_status ?? 'TK/0';
        if (! $ptkpStatus) {
            $ptkpStatus = 'TK/0';
        }
        $taxMethod = $payroll->tax_method ?? 'gross_up';

        $pph21Calc = new Pph21Calculator($periodStart->format('Y-m-d'));
        $isDecember = ($periodStart->month === 12);

        // Deteksi bulan terakhir karyawan (keluar di periode ini) — pakai hari kerja
        // terakhir, fallback ke tanggal resign.
        $exitDateForTax = $employee->last_working_date ?: $employee->resign_date;
        $resignDate = $exitDateForTax ? Carbon::parse($exitDateForTax) : null;
        $isResignMonth = $resignDate && $resignDate->between($periodStart, $periodEnd);

        // Bruto dasar PPh 21: gaji pokok + earning taxable + premi pemberi
        // kerja yang objek pajak (JKK, JKM, BPJS Kesehatan 4%). Tidak sama
        // dengan total_earning (premi pemberi kerja bukan penghasilan tunai,
        // tapi tetap objek PPh; earning non-taxable dikecualikan dari pajak).
        $brutoTaxable = Pph21Calculator::taxableBrutoFromComponents($basicForBruto, $components);

        if ($isDecember) {
            // ── Desember: Penghitungan Kembali berdasarkan penghasilan sebenarnya ──
            // Ambil akumulasi bruto & PPh21 Jan-Nov dari payroll run detail tahun ini
            $year = $periodStart->year;
            $prevDetails = PayrollRunDetail::whereHas('payrollRun', function ($q) use ($year) {
                // period berupa teks 'YYYY-MM'; whereYear/whereMonth tidak pernah cocok dengannya.
                $q->where('period', 'like', $year.'-%')
                    ->where('period', '<', $year.'-12') // Jan-Nov only
                    ->where('status', '!=', 'draft');
            })->where('employee_id', $empId)->get();

            $brutoJanToNov = 0;
            $pensionAnnual = PayrollBpjs::employeePensionFromComponents($components);
            foreach ($prevDetails as $pd) {
                $comps = is_array($pd->components) ? $pd->components : json_decode($pd->components, true) ?? [];
                // Bruto pajak Jan-Nov = dasar PPh (termasuk premi pemberi kerja
                // yang objek pajak), bukan total_earning tunai.
                $brutoJanToNov += Pph21Calculator::taxableBrutoFromComponents((float) $pd->basic_salary, $comps);
                $pensionAnnual += PayrollBpjs::employeePensionFromComponents($comps);
            }
            // Slip impor Jan-Mei menulisnya "PPH 21"; helper ini mengenali keduanya.
            $taxJanToNov = $this->sumPriorPph21Paid($prevDetails);

            $tax = $pph21Calc->calculateDecember(
                brutoDecember      : $brutoTaxable,
                brutoJanToNov      : $brutoJanToNov,
                pensionAnnual      : $pensionAnnual,
                ptkpStatus         : $ptkpStatus,
                taxMethod          : $taxMethod,
                taxJanToNov        : $taxJanToNov
            );
            $detailNote = "Desember — Penghitungan Kembali Tahunan\n"
                        .'Bruto Jan-Nov: Rp '.number_format($brutoJanToNov, 0, ',', '.').' | '
                        .'Pajak Jan-Nov: Rp '.number_format($taxJanToNov, 0, ',', '.').' | '
                        .'JHT/JP setahun: Rp '.number_format($pensionAnnual, 0, ',', '.').' | '
                        .'PKP Aktual: Rp '.number_format($tax['pkp'], 0, ',', '.');
        } elseif ($isResignMonth) {
            // ── Bulan terakhir karyawan resign: penghitungan progresif (PMK-168/2023) ──
            // Disetahunkan berdasarkan jumlah bulan bekerja tahun ini, lalu dikurangi
            // PPh21 yang sudah dipotong bulan-bulan sebelumnya (true-up masa pajak terakhir).
            $year = $periodStart->year;
            $joinDate = $employee->join_date ? Carbon::parse($employee->join_date) : null;
            $firstMonth = ($joinDate && $joinDate->year === $year) ? $joinDate->month : 1;
            $monthsWorked = max(1, $periodStart->month - $firstMonth + 1);

            // Akumulasi PPh21 yang sudah dipotong bulan-bulan sebelumnya tahun ini
            $currentPeriod = $periodStart->format('Y-m');
            $prevDetails = PayrollRunDetail::whereHas('payrollRun', function ($q) use ($year, $currentPeriod) {
                $q->where('period', 'like', $year.'-%')
                    ->where('period', '<', $currentPeriod)
                    ->where('status', '!=', 'draft');
            })->where('employee_id', $empId)->get();

            $taxAlreadyPaid = $this->sumPriorPph21Paid($prevDetails);

            $tax = $pph21Calc->calculateFinalMonth(
                avgBrutoMonthly: (float) $payroll->basic_salary,
                ptkpStatus     : $ptkpStatus,
                taxMethod      : $taxMethod,
                bpjsEmployee   : $bpjsEmployeeTotal,
                monthsWorked   : $monthsWorked,
                taxAlreadyPaid : $taxAlreadyPaid
            );
            $detailNote = 'Bulan terakhir (resign '.$resignDate->format('d/m/Y').') — '
                .'Penghitungan progresif PMK-168/2023 | '
                ."Masa kerja: {$monthsWorked} bln, PPh21 sudah dipotong: Rp ".number_format($taxAlreadyPaid, 0, ',', '.').' | '
                .'PKP: Rp '.number_format($tax['pkp'], 0, ',', '.').', '
                .'Pajak periode: Rp '.number_format($tax['tax_for_period'], 0, ',', '.');
        } else {
            // ── Jan-Nov: annualized × 12 (metode normal) ──
            $tax = $pph21Calc->calculateMonthly($brutoTaxable, $ptkpStatus, $taxMethod, $bpjsEmployeeTotal);
            $detailNote = 'Jan-Nov - TER bulanan PP 58/2023 | '
                ."Metode: {$taxMethod}, PTKP: {$ptkpStatus}, "
                .'Kategori TER: '.($tax['ter_category'] ?? '-').', '
                .'Tarif: '.number_format((float) ($tax['ter_rate'] ?? 0), 2, ',', '.').'%';
        }

        $taxComponents = [];
        $earningDelta = 0.0;
        $deductionDelta = 0.0;

        // Gross-up: add tunjangan pajak as earning
        if ($taxMethod === 'gross_up' && ($tax['tunjangan_pajak'] ?? 0) > 0) {
            $taxComponents[] = [
                'id' => null,
                'name' => 'Tunjangan Pajak (Gross Up)',
                'type' => 'earning',
                'category' => 'recurring',
                'amount' => $tax['tunjangan_pajak'],
                'is_taxable' => true,
                'is_auto' => true,
                'detail' => 'PPh 21 ditanggung perusahaan',
            ];
            $earningDelta += $tax['tunjangan_pajak'];
        }

        // PPh 21 deduction (not for nett method)
        if ($tax['pph21_deduction'] > 0) {
            $isPph21Dtp = $payroll->pph21_dtp ?? false;
            $taxComponents[] = [
                'id' => null,
                'name' => 'PPh 21'.($isPph21Dtp ? ' (DTP)' : '').($isDecember ? ' *Desember' : ''),
                'type' => $isPph21Dtp ? 'info' : 'deduction',
                'category' => 'recurring',
                'amount' => $tax['pph21_deduction'],
                'is_taxable' => false,
                'is_auto' => true,
                'detail' => $detailNote,
            ];
            if (! $isPph21Dtp) {
                $deductionDelta += $tax['pph21_deduction'];
            }
        }

        if (($tax['pph21_refund'] ?? 0) > 0) {
            $refund = (float) $tax['pph21_refund'];
            // Desember, metode gross: pajaknya dulu dibayar karyawan, jadi kelebihannya kembali ke dia.
            if (! $isDecember || $taxMethod === 'gross_up') {
                $taxComponents[] = [
                    'id' => null,
                    'name' => 'Tax Allowance',
                    'type' => 'earning',
                    'category' => 'one-time',
                    'amount' => -$refund,
                    'is_taxable' => true,
                    'is_auto' => true,
                    'detail' => 'Reversal tax allowance bulan sebelumnya.',
                ];
                $earningDelta -= $refund;
            }

            $taxComponents[] = [
                'id' => null,
                'name' => 'PPh 21',
                'type' => 'deduction',
                'category' => 'one-time',
                'amount' => -$refund,
                'is_taxable' => false,
                'is_auto' => true,
                'detail' => 'PPh21 sudah dipotong: Rp '.number_format((float) ($tax['tax_already_paid'] ?? 0), 0, ',', '.')
                    .' | Pajak periode final: Rp '.number_format((float) ($tax['tax_for_period'] ?? 0), 0, ',', '.')
                    .($isDecember ? ' | Kelebihan potong Jan-Nov.' : ' | Dikembalikan di payroll bulan terakhir.'),
            ];
            $deductionDelta -= $refund;
        }

        return [
            'components' => $taxComponents,
            'earning_delta' => $earningDelta,
            'deduction_delta' => $deductionDelta,
        ];
    }

    /**
     * Komponen pajak hasil buildPph21Components() — dibuang lalu dirakit ulang saat
     * dasar pajaknya berubah karena edit manual BPJS.
     */
    private function isAutoTaxComponent(array $component): bool
    {
        if (empty($component['is_auto'])) {
            return false;
        }

        $name = strtolower(trim((string) ($component['name'] ?? '')));

        // PPh 21 dicatat sebagai deduction, atau info bila DTP (ditanggung pemerintah).
        if (str_starts_with($name, 'pph 21')) {
            return in_array($component['type'] ?? '', ['deduction', 'info'], true);
        }

        return $this->isLegacyTaxAllowanceComponent($component);
    }

    /**
     * Hitung ulang PPh 21 sebuah detail payroll dari komponen hasil edit manual.
     * Komponen pajak lama dibuang, sisanya (termasuk nominal BPJS yang baru) jadi
     * dasar hitung, lalu komponen pajak baru ditempel di belakang — urutannya sama
     * seperti hasil generate ulang.
     */
    private function rebuildPph21Components(PayrollRun $run, PayrollRunDetail $detail, array $components): array
    {
        $payroll = $detail->employee?->activePayroll;
        if (! $payroll) {
            // Tanpa data payroll aktif (mis. karyawan resign yang payrollnya dinonaktifkan)
            // dasar pajaknya tidak bisa dipastikan — komponen pajak dibiarkan apa adanya.
            return $components;
        }

        $base = array_values(array_filter(
            $components,
            fn ($component) => is_array($component) && ! $this->isAutoTaxComponent($component)
        ));

        $periodStart = Carbon::parse($run->period.'-01')->startOfMonth();

        $pph21 = $this->buildPph21Components(
            $payroll,
            $periodStart,
            $periodStart->copy()->endOfMonth(),
            (float) $detail->basic_salary,
            $base,
            PayrollBpjs::employeeTotalFromComponents($base)
        );

        return array_merge($base, $pph21['components']);
    }

    /** Apakah ada nominal iuran BPJS yang berubah antara data tersimpan dan hasil submit. */
    private function bpjsAmountsChanged(array $before, array $after): bool
    {
        $amountsByName = function (array $components): array {
            $amounts = [];
            foreach ($components as $component) {
                if (is_array($component) && PayrollBpjs::isBpjsComponent($component)) {
                    $amounts[trim((string) $component['name'])] = round((float) ($component['amount'] ?? 0), 2);
                }
            }
            ksort($amounts);

            return $amounts;
        };

        return $amountsByName($before) !== $amountsByName($after);
    }

    private function sumPriorPph21Paid(Collection $details): float
    {
        return $details->sum(function (PayrollRunDetail $detail) {
            $components = is_array($detail->components)
                ? $detail->components
                : json_decode($detail->components, true) ?? [];

            return $this->pph21PaidFromComponents($components);
        });
    }

    private function pph21PaidFromComponents(array $components): float
    {
        $pphDeduction = collect($components)
            ->filter(fn (array $component) => $this->isPph21DeductionComponent($component))
            ->sum(fn (array $component) => (float) ($component['amount'] ?? 0));

        if ($pphDeduction != 0) {
            return (float) $pphDeduction;
        }

        return (float) collect($components)
            ->filter(fn (array $component) => $this->isLegacyTaxAllowanceComponent($component))
            ->sum(fn (array $component) => max((float) ($component['amount'] ?? 0), 0));
    }

    private function isPph21DeductionComponent(array $component): bool
    {
        $name = strtolower($component['name'] ?? '');

        return ($component['type'] ?? '') === 'deduction'
            && str_contains($name, 'pph')
            && str_contains($name, '21');
    }

    private function isLegacyTaxAllowanceComponent(array $component): bool
    {
        if (($component['type'] ?? '') !== 'earning') {
            return false;
        }

        $name = strtolower($component['name'] ?? '');

        return str_contains($name, 'tax allowance')
            || str_contains($name, 'tunjangan pajak');
    }

    private function attachOvertimeLines(PayrollRunDetail $detail, PayrollRun $run): void
    {
        $components = is_array($detail->components)
            ? $detail->components
            : (json_decode((string) $detail->components, true) ?: []);

        $changed = false;
        foreach ($components as &$component) {
            if (($component['name'] ?? '') !== 'Lembur') {
                continue;
            }

            if (! empty($component['lines']) && is_array($component['lines'])) {
                continue;
            }

            $component['lines'] = $this->fallbackOvertimeLinesForDetail($detail, $run);
            $changed = true;
        }
        unset($component);

        if ($changed) {
            $detail->setAttribute('components', $components);
        }
    }

    /**
     * Payroll lama hanya menyimpan formula potongan tanpa rincian tanggal. Saat halaman
     * dibuka, lengkapi tanggal dari data lokal secara in-memory agar tidak perlu regenerate
     * dan tidak mengubah nominal maupun JSON payroll yang sudah tersimpan.
     */
    private function attachPenaltyLinesForDetail(PayrollRunDetail $detail, PayrollRun $run): void
    {
        if (! Schema::hasTable('attendances') || ! Schema::hasTable('leave_requests')) {
            return;
        }

        $components = is_array($detail->components)
            ? $detail->components
            : (json_decode((string) $detail->components, true) ?: []);
        $periodStart = Carbon::parse($run->period.'-01')->startOfMonth();
        $periodEnd = $periodStart->copy()->endOfMonth();
        $holidayDates = Schema::hasTable('holidays')
            ? Holiday::query()
                ->when(
                    Schema::hasColumn('holidays', 'company_id') && $detail->employee?->company_id,
                    fn ($query) => $query->where('company_id', $detail->employee->company_id)
                )
                ->whereBetween('date', [$periodStart, $periodEnd])
                ->pluck('date')
                ->map(fn ($date) => Carbon::parse($date)->toDateString())
                ->all()
            : [];
        $changed = false;

        foreach ($components as &$component) {
            $penaltyType = $this->localPenaltyType($component);
            if (! $penaltyType || (! empty($component['lines']) && is_array($component['lines']))) {
                continue;
            }

            $rate = $this->penaltyRateFromComponent($component);
            if ($penaltyType === 'alpha') {
                if (! Schema::hasTable('employees') || ! Schema::hasTable('schedule_assignments') || ! Schema::hasTable('shifts')) {
                    continue;
                }

                $rate = $rate > 0 ? $rate : self::ALPHA_PENALTY_PER_DAY;
                $data = $this->calculateAlphaPenalty(
                    (int) $detail->employee_id,
                    $periodStart,
                    $periodEnd,
                    $holidayDates,
                    (float) $detail->basic_salary
                );
            } else {
                $rate = $rate > 0 ? $rate : 50000;
                $data = $this->calculateLatePenalty(
                    (int) $detail->employee_id,
                    $periodStart,
                    $periodEnd,
                    $holidayDates,
                    $rate
                );
            }

            if (empty($data['lines'])) {
                continue;
            }

            $component['lines'] = $data['lines'];
            $component['penalty'] ??= [
                'source' => $penaltyType === 'alpha' ? 'Data presensi dan jadwal kerja' : 'Data presensi',
                'count' => (int) ($data['days'] ?? count($data['lines'])),
                'unit_label' => $penaltyType === 'alpha' ? 'hari alpha' : 'hari terlambat',
                'unit_amount' => $rate,
            ];
            $changed = true;
        }
        unset($component);

        if ($changed) {
            $detail->setAttribute('components', $components);
        }
    }

    private function localPenaltyType(array $component): ?string
    {
        if (($component['type'] ?? '') !== 'deduction') {
            return null;
        }

        $name = strtolower((string) ($component['name'] ?? ''));
        if (str_contains($name, 'alpha')) {
            return 'alpha';
        }

        $isExternalReportPenalty = str_contains($name, 'laporan')
            || str_contains($name, 'lhp')
            || str_contains($name, 'kedisiplin')
            || str_contains($name, 'kedisplin');

        return str_contains($name, 'terlambat') && ! $isExternalReportPenalty ? 'late' : null;
    }

    private function penaltyRateFromComponent(array $component): float
    {
        $storedRate = (float) ($component['penalty']['unit_amount'] ?? 0);
        if ($storedRate > 0) {
            return $storedRate;
        }

        if (preg_match('/Rp\s*([\d.]+)/iu', (string) ($component['detail'] ?? ''), $matches)) {
            return (float) str_replace('.', '', $matches[1]);
        }

        return 0;
    }

    private function needsDailyReportPenaltyLines(PayrollRunDetail $detail): bool
    {
        return collect($detail->components ?? [])->contains(function ($component) {
            return is_array($component)
                && $this->isDailyReportPenaltyComponent($component)
                && (empty($component['lines']) || ! is_array($component['lines']));
        });
    }

    private function attachDailyReportPenaltyLinesForDetail(PayrollRunDetail $detail, array $lateData): void
    {
        $dates = $lateData['dates'] ?? [];

        // Rincian tampilan saja — nominal tersimpan tidak disentuh. Hari setelah karyawan
        // keluar tetap dibuang supaya popup tidak memajang tanggal saat orangnya sudah
        // tidak bekerja; DailyCloseApp tidak tahu tanggal keluar dan menghitungnya bolong.
        if ($detail->employee) {
            $dates = array_values(array_filter(
                (array) $dates,
                fn ($date) => $detail->employee->isEmployedOn($date)
            ));
        }

        if (empty($dates)) {
            return;
        }

        $components = is_array($detail->components)
            ? $detail->components
            : (json_decode((string) $detail->components, true) ?: []);
        $changed = false;

        foreach ($components as &$component) {
            if (! $this->isDailyReportPenaltyComponent($component)
                || (! empty($component['lines']) && is_array($component['lines']))) {
                continue;
            }

            $rate = $this->penaltyRateFromComponent($component);
            $rate = $rate > 0 ? $rate : 50000;
            $generated = $this->buildDisciplinePenaltyComponent(
                (int) ($lateData['days'] ?? count($dates)),
                $rate,
                $dates,
                $lateData['missing_dates'] ?? []
            );
            $component['lines'] = $generated['lines'];
            $component['penalty'] ??= $generated['penalty'];
            $changed = true;
        }
        unset($component);

        if ($changed) {
            $detail->setAttribute('components', $components);
        }
    }

    private function isDailyReportPenaltyComponent(array $component): bool
    {
        if (($component['type'] ?? '') !== 'deduction') {
            return false;
        }

        $name = strtolower((string) ($component['name'] ?? ''));

        return str_contains($name, 'laporan')
            || str_contains($name, 'lhp')
            || str_contains($name, 'kedisiplin')
            || str_contains($name, 'kedisplin');
    }

    private function fallbackOvertimeLinesForDetail(PayrollRunDetail $detail, PayrollRun $run): array
    {
        if (! Schema::hasTable('overtime_requests')) {
            return [];
        }

        $periodStart = Carbon::parse($run->period.'-01')->startOfMonth();
        $periodEnd = $periodStart->copy()->endOfMonth();
        $canLoadSchedules = Schema::hasTable('work_schedules')
            && Schema::hasTable('schedule_templates')
            && Schema::hasTable('schedule_template_days')
            && Schema::hasTable('shifts');
        $employee = $canLoadSchedules
            ? Employee::with(['workSchedule', 'scheduleTemplate.days.shift'])->find($detail->employee_id)
            : Employee::find($detail->employee_id);
        $workDaysPerWeek = $employee?->workSchedule?->work_days ?? 5;
        $multiplier = Schema::hasTable('employee_payrolls') && Schema::hasColumn('employee_payrolls', 'is_active')
            ? (float) (EmployeePayroll::where('employee_id', $detail->employee_id)->where('is_active', true)->value('overtime_multiplier') ?? 1)
            : 1.0;
        $baseRate = ((float) $detail->basic_salary / 173) * $multiplier;
        $holidayDates = Schema::hasTable('holidays')
            ? Holiday::whereBetween('date', [$periodStart, $periodEnd])
                ->pluck('date')
                ->map(fn ($date) => Carbon::parse($date)->format('Y-m-d'))
                ->toArray()
            : [];
        $workingDates = Schema::hasTable('schedule_assignments') && Schema::hasTable('shifts')
            ? ScheduleAssignment::where('employee_id', $detail->employee_id)
                ->whereBetween('date', [$periodStart, $periodEnd])
                ->whereHas('shift', fn ($q) => $q->where('is_off', false))
                ->pluck('date')
                ->map(fn ($date) => Carbon::parse($date)->format('Y-m-d'))
                ->toArray()
            : [];

        return OvertimeRequest::where('employee_id', $detail->employee_id)
            ->whereBetween('date', [$periodStart, $periodEnd])
            ->where('status', 'approved')
            ->orderBy('date')
            ->get()
            ->map(function (OvertimeRequest $overtime) use ($employee, $workDaysPerWeek, $baseRate, $holidayDates, $workingDates, $canLoadSchedules) {
                $minutes = $overtime->getPayableDuration();
                if ($minutes <= 0) {
                    return null;
                }

                $date = Carbon::parse($overtime->date)->format('Y-m-d');
                $hasWorkingShift = in_array($date, $workingDates, true);
                $isHoliday = ! $hasWorkingShift && ($overtime->overtime_type ?? 'workday') === 'holiday';
                $isShortestWorkdayHoliday = $canLoadSchedules && $isHoliday
                    && $this->isSixDayOfficialHolidayOnShortestWorkday($employee, $date, $holidayDates, $workDaysPerWeek);
                $amount = $this->computeOvertimeAmount($minutes, $baseRate, $isHoliday, $workDaysPerWeek, $isShortestWorkdayHoliday);

                return $this->overtimeLine($overtime, $minutes, $amount, $isHoliday, $isShortestWorkdayHoliday);
            })
            ->filter()
            ->values()
            ->all();
    }

    private function filterBpjsByRegistration(EmployeePayroll $payroll, array $bpjs, Carbon $periodStart): array
    {
        // Semua aturan kelayakan BPJS (join setelah cutoff, resign, nomor registrasi)
        // dipusatkan di helper agar tampilan benefit slip konsisten dengan komponen payroll.
        return \App\Support\PayrollBpjs::applyEligibility($bpjs, $payroll, $periodStart);
    }

    private function loanDeductionComponents(int $employeeId, string $period, ?int $runId = null): array
    {
        $loans = LoanRequest::where('employee_id', $employeeId)
            ->where('status', 'active')
            ->where('remaining_amount', '>', 0)
            ->where(function ($query) use ($period) {
                $query->whereNull('start_period')
                    ->orWhere('start_period', '<=', $period);
            })
            ->orderBy('id')
            ->get();

        $components = [];

        foreach ($loans as $loan) {
            $remainingBefore = (float) $loan->remaining_amount;

            // Nominal cicilan bulan ini: pakai jadwal per-bulan bila ada override
            // untuk periode ini, jika tidak pakai monthly_installment (default).
            $baseInstallment = $this->loanInstallmentForPeriod($loan, $period);
            $deductionAmount = min($baseInstallment, $remainingBefore);

            if ($deductionAmount <= 0) {
                continue;
            }

            $remainingAfter = max($remainingBefore - $deductionAmount, 0);
            $totalRepayable = $this->loanTotalRepayable($loan);
            $paidAfter = max($totalRepayable - $remainingAfter, 0);

            $components[] = [
                'id' => null,
                'name' => 'Potongan Pinjaman',
                'type' => 'deduction',
                'category' => 'recurring',
                'amount' => $deductionAmount,
                'is_taxable' => false,
                'is_auto' => true,
                'detail' => 'Cicilan pinjaman periode '.$period,
                'loan' => [
                    'id' => $loan->id,
                    'principal_amount' => (float) $loan->amount,
                    'interest_rate' => (float) ($loan->interest_rate ?? 0),
                    'interest_amount' => (float) ($loan->interest_amount ?? 0),
                    'total_repayable' => $totalRepayable,
                    'installment_amount' => $baseInstallment,
                    'installment_number' => $this->loanInstallmentNumber($loan, $runId, $period),
                    'installment_count' => (int) $loan->installment_count,
                    'paid_amount' => $paidAfter,
                    'remaining_amount' => $remainingAfter,
                    'status' => $remainingAfter <= 0 ? 'lunas' : 'berjalan',
                ],
            ];
        }

        return $components;
    }

    /**
     * Nominal cicilan untuk periode tertentu. Bila pinjaman punya jadwal per-bulan
     * (installment_schedule) dan periode ini terdaftar, pakai nominal itu; jika tidak,
     * pakai monthly_installment (default).
     */
    private function loanInstallmentForPeriod(LoanRequest $loan, string $period): float
    {
        $schedule = $loan->installment_schedule;

        if (is_array($schedule) && array_key_exists($period, $schedule) && $schedule[$period] !== null && $schedule[$period] !== '') {
            return (float) $schedule[$period];
        }

        return (float) $loan->monthly_installment;
    }

    /**
     * Cicilan ke berapa yang dicetak di slip.
     *
     * Dihitung dari jumlah baris loan_repayments (satu baris = satu periode yang
     * benar-benar memotong), bukan dari paid_amount dibagi monthly_installment.
     * Pembagian itu meleset begitu nominal cicilan pernah diubah atau ada override
     * per bulan: satu potongan besar bisa terbaca sebagai beberapa cicilan sekaligus.
     * $excludeRunId dipakai supaya run yang sedang dihitung tidak menghitung dirinya
     * sendiri, sehingga angkanya sama baik sebelum maupun sesudah ledger ditulis.
     *
     * Baris ledger dibatasi dua sisi supaya nomornya mengikuti kalender pinjaman:
     *
     * - Periode lebih awal dari start_period tidak dihitung. Potongan yang terjadi
     *   sebelum pinjaman resmi mulai berjalan (misalnya start_period diubah setelah
     *   beberapa run jalan) bukan cicilan, jadi tidak boleh menggeser nomor.
     * - Periode yang sama atau lebih baru dari $period tidak dihitung. Tanpa batas
     *   ini, regenerate run lama ikut menghitung potongan bulan-bulan sesudahnya dan
     *   nomornya melonjak.
     *
     * Baris tanpa period (kolomnya nullable) tetap dihitung: posisinya tidak bisa
     * ditentukan, tapi baris itu mewakili potongan yang benar-benar terjadi.
     */
    private function loanInstallmentNumber(LoanRequest $loan, ?int $excludeRunId = null, ?string $period = null): int
    {
        $ledger = LoanRepayment::where('loan_request_id', $loan->id);

        // Sengaja menjumlah SELURUH baris tanpa batas periode: angka ini hanya dipakai
        // untuk menaksir cicilan yang dibayar di luar payroll, dan potongan yang sudah
        // punya baris ledger tidak boleh ikut tertaksir sebagai pembayaran manual.
        $paidByPayroll = (float) (clone $ledger)->sum('amount');
        $periodsByPayroll = (clone $ledger)
            ->when($excludeRunId, fn ($query) => $query->where('payroll_run_id', '!=', $excludeRunId))
            ->when($loan->start_period, fn ($query, $startPeriod) => $query->where(
                fn ($inner) => $inner->whereNull('period')->orWhere('period', '>=', $startPeriod)
            ))
            ->when($period, fn ($query, $currentPeriod) => $query->where(
                fn ($inner) => $inner->whereNull('period')->orWhere('period', '<', $currentPeriod)
            ))
            ->count();

        // Pinjaman lama biasanya diinput dengan sisa yang sudah berjalan, cicilan
        // sebelumnya tidak pernah lewat payroll. Bagiannya masih ditaksir dari selisih
        // saldo; sisanya dihitung per baris ledger supaya tidak ikut meleset.
        $installment = (float) $loan->monthly_installment;
        $paidOutsidePayroll = max(
            $this->loanTotalRepayable($loan) - (float) $loan->remaining_amount - $paidByPayroll,
            0
        );
        $periodsOutsidePayroll = $installment > 0 ? (int) floor($paidOutsidePayroll / $installment) : 0;

        $number = $periodsOutsidePayroll + $periodsByPayroll + 1;

        $installmentCount = (int) $loan->installment_count;

        return $installmentCount > 0 ? min($installmentCount, $number) : $number;
    }

    private function loanTotalRepayable(LoanRequest $loan): float
    {
        $totalRepayable = (float) ($loan->total_repayable ?? 0);

        return $totalRepayable > 0 ? $totalRepayable : (float) $loan->amount;
    }

    /**
     * Catat cicilan pinjaman untuk payroll run ini lalu potong saldo pinjaman.
     *
     * Sumber kebenaran "sudah dipotong atau belum" adalah tabel loan_repayments,
     * satu baris per (pinjaman, payroll run). Flag balance_applied di dalam JSON
     * komponen tetap ditulis untuk tampilan slip, tapi TIDAK boleh dipakai sebagai
     * pengaman: baris payroll_run_details dihapus tiap regenerate, jadi flagnya ikut
     * hilang dan finalize berikutnya akan memotong saldo untuk kedua kalinya.
     *
     * $only membatasi ke satu detail (regenerate slip yang ditahan setelah finalize).
     */
    private function applyLoanDeductions(PayrollRun $run, ?PayrollRunDetail $only = null): void
    {
        $details = $only ? collect([$only]) : $run->loadMissing('details')->details;

        foreach ($details as $detail) {
            $components = is_array($detail->components)
                ? $detail->components
                : (json_decode((string) $detail->components, true) ?: []);

            $changed = false;

            foreach ($components as &$component) {
                $loanData = $component['loan'] ?? null;
                if (! is_array($loanData)) {
                    continue;
                }

                $loanId = $loanData['id'] ?? null;
                if (! $loanId) {
                    continue;
                }

                $loan = LoanRequest::find($loanId);
                if (! $loan) {
                    continue;
                }

                $alreadyDeducted = LoanRepayment::where('loan_request_id', $loan->id)
                    ->where('payroll_run_id', $run->id)
                    ->exists();

                // Run ini sudah pernah memotong pinjaman tersebut. Jangan potong lagi,
                // cukup samakan angka di komponen dengan saldo pinjaman terkini.
                if ($alreadyDeducted) {
                    $this->stampLoanComponent($component, $loan, $run);
                    $changed = true;
                    continue;
                }

                if ($loan->status !== 'active') {
                    continue;
                }

                $deductionAmount = min((float) ($component['amount'] ?? 0), (float) $loan->remaining_amount);
                if ($deductionAmount <= 0) {
                    continue;
                }

                $remainingAfter = max((float) $loan->remaining_amount - $deductionAmount, 0);
                $loan->update([
                    'remaining_amount' => $remainingAfter,
                    'status' => $remainingAfter <= 0 ? 'paid' : 'active',
                    'paid_at' => $remainingAfter <= 0 ? now() : null,
                ]);

                LoanRepayment::create([
                    'loan_request_id' => $loan->id,
                    'payroll_run_id' => $run->id,
                    'employee_id' => $detail->employee_id,
                    'period' => $run->period,
                    'amount' => $deductionAmount,
                ]);

                $this->stampLoanComponent($component, $loan, $run);
                $changed = true;
            }

            unset($component);

            if ($changed) {
                $detail->update(['components' => $components]);
            }
        }
    }

    /**
     * Kembalikan saldo pinjaman yang sudah dipotong payroll run ini.
     *
     * Dipanggil saat run mundur dari finalized ke draft (reopen) atau dihapus,
     * supaya finalize berikutnya memotong sekali lagi dari saldo yang benar —
     * bukan menumpuk di atas potongan lama.
     *
     * $only membatasi ke potongan milik satu detail (regenerate slip yang ditahan).
     */
    private function revertLoanDeductions(PayrollRun $run, ?PayrollRunDetail $only = null): void
    {
        $details = $only ? collect([$only]) : $run->loadMissing('details')->details;

        $revertedLoanIds = [];

        $repayments = LoanRepayment::where('payroll_run_id', $run->id)
            ->when($only, fn ($query) => $query->where('employee_id', $only->employee_id))
            ->get();

        foreach ($repayments as $repayment) {
            $this->restoreLoanBalance((int) $repayment->loan_request_id, (float) $repayment->amount);
            $revertedLoanIds[] = (int) $repayment->loan_request_id;
            $repayment->delete();
        }

        foreach ($details as $detail) {
            $components = is_array($detail->components)
                ? $detail->components
                : (json_decode((string) $detail->components, true) ?: []);

            $changed = false;

            foreach ($components as &$component) {
                $loanData = $component['loan'] ?? null;
                if (! is_array($loanData)) {
                    continue;
                }

                $loanId = (int) ($loanData['id'] ?? 0);
                if (! $loanId) {
                    continue;
                }

                // Run lama (dibuat sebelum tabel loan_repayments ada) tidak punya baris
                // ledger. Nominal potongannya cuma tercatat di komponen ber-flag
                // balance_applied, jadi pemulihannya dibaca dari sana.
                if (! empty($loanData['balance_applied']) && ! in_array($loanId, $revertedLoanIds, true)) {
                    $this->restoreLoanBalance($loanId, (float) ($component['amount'] ?? 0));
                    $revertedLoanIds[] = $loanId;
                }

                if (array_key_exists('balance_applied', $component['loan'])) {
                    unset($component['loan']['balance_applied']);
                    $changed = true;
                }
            }

            unset($component);

            if ($changed) {
                $detail->update(['components' => $components]);
            }
        }
    }

    private function restoreLoanBalance(int $loanId, float $amount): void
    {
        if ($amount <= 0) {
            return;
        }

        $loan = LoanRequest::find($loanId);
        if (! $loan) {
            return;
        }

        // Dibatasi total tagihan supaya koreksi manual pada nominal pinjaman tidak
        // membuat saldo balik lebih besar dari utang yang sebenarnya.
        $restored = min((float) $loan->remaining_amount + $amount, $this->loanTotalRepayable($loan));

        $loan->update([
            'remaining_amount' => $restored,
            'status' => $restored > 0 ? 'active' : $loan->status,
            'paid_at' => $restored > 0 ? null : $loan->paid_at,
        ]);
    }

    /** Samakan angka pinjaman di komponen slip dengan saldo pinjaman terkini. */
    private function stampLoanComponent(array &$component, LoanRequest $loan, PayrollRun $run): void
    {
        $remaining = (float) $loan->remaining_amount;
        $totalRepayable = $this->loanTotalRepayable($loan);

        $component['loan']['remaining_amount'] = $remaining;
        $component['loan']['paid_amount'] = max($totalRepayable - $remaining, 0);
        $component['loan']['total_repayable'] = $totalRepayable;
        $component['loan']['installment_number'] = $this->loanInstallmentNumber($loan, $run->id, $run->period);
        $component['loan']['status'] = $remaining <= 0 ? 'lunas' : 'berjalan';
        $component['loan']['balance_applied'] = true;
    }

    /**
     * Hitung potongan keterlambatan: Rp 50.000 per hari terlambat
     * Exclude hari libur dan cuti
     */
    private function calculateLatePenalty(int $empId, $periodStart, $periodEnd, array $holidayDates, float $penaltyPerDay = 50000): array
    {
        // Get approved leave dates to exclude
        $leaveDates = $this->getApprovedLeaveDates($empId, $periodStart, $periodEnd);

        $lateAttendances = Attendance::where('employee_id', $empId)
            ->whereBetween('date', [$periodStart, $periodEnd])
            ->where('is_late', true)
            ->where('status', 'present')
            ->where(fn ($query) => $query->whereNull('review_status')->orWhere('review_status', 'approved'))
            ->whereNotIn('date', $holidayDates)
            ->whereNotIn('date', $leaveDates)
            ->orderBy('date')
            ->get(['date', 'clock_in']);

        $lines = $lateAttendances->map(function (Attendance $attendance) use ($penaltyPerDay) {
            $date = Carbon::parse($attendance->date);

            return [
                'date' => $date->toDateString(),
                'date_label' => $date->translatedFormat('d M Y'),
                'day_label' => $date->translatedFormat('l'),
                'description' => 'Terlambat masuk kerja',
                'evidence' => $attendance->clock_in
                    ? 'Clock-in '.Carbon::parse($attendance->clock_in)->format('H:i')
                    : 'Ditandai terlambat pada presensi',
                'amount' => $penaltyPerDay,
            ];
        })->values()->all();

        $lateDays = count($lines);

        return [
            'days' => $lateDays,
            'amount' => $lateDays * $penaltyPerDay,
            'per_day' => $penaltyPerDay,
            'lines' => $lines,
        ];
    }

    /**
     * Denda LHP yang DIKUMPULKAN lewat batas, dihitung di periode tanggal pengumpulannya.
     * Nominalnya tetap per LHP, berapa pun lamanya telat. LHP pengajuan ulang tidak dihitung
     * lagi karena status telatnya diwarisi dari LHP pertama yang sudah kena denda.
     *
     * Denda baru berlaku sejak diumumkan (services.payroll.lhp_late_penalty_from): keterlambatan
     * yang batasnya sudah lewat sebelum tanggal itu ditiadakan. LHP tanpa batas tercatat memakai
     * tanggal pengumpulannya.
     */
    private function calculateLhpLatePenalty(int $empId, $periodStart, $periodEnd, float $penaltyPerReport): array
    {
        if (! Schema::hasTable('travel_reports') || ! Schema::hasColumn('travel_reports', 'is_late')) {
            return ['days' => 0, 'amount' => 0.0, 'lines' => []];
        }

        $penaltyFrom = config('services.payroll.lhp_late_penalty_from');

        // Nomor surat tugas ikut ditampilkan di rincian denda. Sumbernya surat tugas yang ditautkan
        // ke anggaran LHP itu; cadangannya nomor yang tersimpan di LHP/anggaran. Server atau skema
        // yang belum punya kolom/tabelnya tetap menghitung denda seperti biasa.
        $hasBudget = Schema::hasColumn('travel_reports', 'budget_request_id') && Schema::hasTable('budget_requests');
        $hasLetterLink = $hasBudget
            && Schema::hasColumn('budget_requests', 'assignment_letter_id')
            && Schema::hasTable('assignment_letters');
        $hasOwnLetterNo = Schema::hasColumn('travel_reports', 'surat_tugas_no');

        $columns = ['id', 'destination_city', 'submission_deadline', 'created_at'];
        if ($hasBudget) {
            $columns[] = 'budget_request_id';
        }
        if ($hasOwnLetterNo) {
            $columns[] = 'surat_tugas_no';
        }

        $reports = TravelReport::where('employee_id', $empId)
            ->where('is_late', true)
            ->when(Schema::hasColumn('travel_reports', 'resubmission_of_id'), fn ($query) => $query->whereNull('resubmission_of_id'))
            ->when($penaltyFrom, fn ($query) => $query->where(fn ($from) => $from
                ->whereDate('submission_deadline', '>=', Carbon::parse($penaltyFrom)->toDateString())
                ->orWhere(fn ($noDeadline) => $noDeadline
                    ->whereNull('submission_deadline')
                    ->where('created_at', '>=', Carbon::parse($penaltyFrom)->startOfDay()))))
            ->whereBetween('created_at', [
                Carbon::parse($periodStart)->startOfDay(),
                Carbon::parse($periodEnd)->endOfDay(),
            ])
            ->orderBy('created_at')
            ->when($hasBudget, fn ($query) => $query->with($hasLetterLink ? ['budgetRequest.assignmentLetter'] : ['budgetRequest']))
            ->get($columns);

        $lines = $reports->map(function (TravelReport $report) use ($penaltyPerReport, $hasBudget, $hasLetterLink, $hasOwnLetterNo) {
            $submitted = Carbon::parse($report->created_at);

            $letterNumber = collect([
                $hasLetterLink ? $report->budgetRequest?->assignmentLetter?->number : null,
                $hasOwnLetterNo ? $report->surat_tugas_no : null,
                $hasBudget ? $report->budgetRequest?->surat_tugas_no : null,
            ])->first(fn ($number) => filled($number));

            return [
                'report_id' => $report->id,
                'surat_tugas_no' => $letterNumber,
                'date' => $submitted->toDateString(),
                'date_label' => $submitted->translatedFormat('d M Y'),
                'day_label' => $submitted->translatedFormat('l'),
                'description' => 'LHP ke '.$report->destination_city.' dikumpulkan setelah batas',
                'evidence' => $report->submission_deadline
                    ? 'Batas '.$report->submission_deadline->translatedFormat('d M Y').', dikumpulkan '.$submitted->translatedFormat('d M Y')
                    : 'Ditandai terlambat pada LHP',
                'amount' => $penaltyPerReport,
            ];
        })->values()->all();

        return [
            'days' => count($lines),
            'amount' => count($lines) * $penaltyPerReport,
            'lines' => $lines,
        ];
    }

    /**
     * Tarif potongan terlambat clock in per hari. Sejak periode
     * services.payroll.late_penalty_by_level_from tarifnya mengikuti Level KPI karyawan
     * (services.payroll.late_penalty_by_level), atau job_level bila Level KPI kosong. Tarif di
     * data payroll 0 = tanpa potongan, dan karyawan tanpa level / level yang tidak terdaftar
     * tetap memakai tarif di data payroll.
     */
    private function clockInPenaltyPerDay(float $storedRate, ?Employee $employee, string $period): float
    {
        if ($storedRate <= 0) {
            return 0.0;
        }

        $from = (string) config('services.payroll.late_penalty_by_level_from', '');
        if ($from === '' || $period < $from) {
            return $storedRate;
        }

        // Level KPI belum tentu diisi; job_level 1-4 di data karyawan sejajar dengan L1-L4.
        $code = strtoupper((string) $employee?->kpiLevel?->code)
            ?: ($employee?->job_level ? 'L'.(int) $employee->job_level : '');
        $byLevel = (array) config('services.payroll.late_penalty_by_level', []);

        return isset($byLevel[$code]) ? (float) $byLevel[$code] : $storedRate;
    }

    /**
     * Lembur karyawan yang sengaja tidak dibayar di satu periode, dari
     * services.payroll.skip_overtime (PAYROLL_SKIP_OVERTIME, mis. "2026-09:27,2026-10:12").
     */
    private function skipsOvertime(string $period, int $employeeId): bool
    {
        return in_array($period.':'.$employeeId, (array) config('services.payroll.skip_overtime', []), true);
    }

    /**
     * Data sanksi laporan harian untuk generate payroll. Periode di
     * services.daily.skip_penalty_periods (DAILY_REPORT_PENALTY_SKIP_PERIODS) sengaja dibuat
     * tanpa potongan laporan harian, jadi datanya tidak diambil sama sekali.
     */
    private function dailyReportLateDataFor(PayrollRun $run, Collection $emails, Carbon $periodStart, Carbon $periodEnd): array
    {
        if (in_array($run->period, (array) config('services.daily.skip_penalty_periods', []), true)) {
            return [];
        }

        return $this->fetchDailyReportLateCounts($emails, $periodStart, $periodEnd);
    }

    private function fetchDailyReportLateCounts(Collection $emails, Carbon $periodStart, Carbon $periodEnd): array
    {
        $baseUrl = rtrim((string) config('services.daily.url'), '/');
        $secret = (string) config('services.daily.internal_secret');
        $emails = $emails
            ->map(fn ($email) => strtolower(trim((string) $email)))
            ->filter()
            ->unique()
            ->values();

        if ($baseUrl === '' || $secret === '' || $emails->isEmpty()) {
            return [];
        }

        try {
            $http = Http::withHeaders([
                'Accept' => 'application/json',
                'X-Internal-Secret' => $secret,
            ]);

            if (! config('services.daily.verify_ssl', true)) {
                $http = $http->withoutVerifying();
            }

            $response = $http
                ->timeout(10)
                ->get($baseUrl.'/api/internal/payroll/daily-report-late', [
                    'start' => $periodStart->toDateString(),
                    'end' => $periodEnd->toDateString(),
                    'emails' => $emails->all(),
                ]);

            if (! $response->ok()) {
                Log::warning('Gagal mengambil data telat laporan harian untuk payroll.', [
                    'status' => $response->status(),
                ]);

                return [];
            }

            return collect($response->json('data') ?? [])
                ->mapWithKeys(function ($row) {
                    $dates = $this->normalizeReportDates($row['late_dates'] ?? []);

                    // Sejak 3 Sep 2026 `late_dates` menggabungkan hari telat DAN hari
                    // laporannya bolong. `missing_dates` cuma rincian dari bagian bolong —
                    // selalu himpunan bagian, jadi tidak boleh ditambahkan ke jumlah hari.
                    $missingDates = array_values(array_intersect(
                        $this->normalizeReportDates($row['missing_dates'] ?? []),
                        $dates
                    ));

                    return [
                        strtolower((string) ($row['email'] ?? '')) => [
                            'days' => (int) ($row['late_days'] ?? count($dates)),
                            'dates' => $dates,
                            'missing_dates' => $missingDates,
                        ],
                    ];
                })
                ->filter(fn ($data, $email) => $email !== '')
                ->all();
        } catch (\Throwable $exception) {
            Log::warning('Tidak dapat terhubung ke DailyCloseApp saat menghitung potongan kedisiplinan.', [
                'message' => $exception->getMessage(),
            ]);

            return [];
        }
    }

    /** @param  mixed  $dates */
    private function normalizeReportDates($dates): array
    {
        return collect(is_array($dates) ? $dates : [])
            ->map(function ($date) {
                try {
                    return Carbon::parse($date)->toDateString();
                } catch (\Throwable) {
                    return null;
                }
            })
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Buang tanggal cuti/sakit penuh dari data telat laporan harian milik DailyCloseApp.
     *
     * DailyCloseApp menandai "telat lapor" tanpa tahu ada cuti yang di-ACC di HRIS,
     * jadi penyaringannya dikerjakan di sisi ini. Hanya cuti/sakit sehari penuh yang
     * dibuang: WFH dan izin parsial tetap dihitung karena orangnya tetap bekerja hari
     * itu, jadi laporan hariannya memang tetap wajib.
     *
     * Sejak 3 Sep 2026 angka dari DailyCloseApp juga memuat hari yang laporannya bolong.
     * DailyCloseApp tidak menyimpan tanggal keluar, jadi hari kerja setelah karyawan
     * resign ikut terhitung bolong di sana — penyaringan masa kerja wajib dikerjakan di
     * sisi ini, kalau tidak orang yang sudah keluar kena potongan sampai akhir bulan.
     *
     * @param  int|Employee  $employee
     */
    private function excludeFullDayLeaveFromReportLate(array $lateData, $employee, $periodStart, $periodEnd): array
    {
        $empId = $employee instanceof Employee ? (int) $employee->id : (int) $employee;
        $days = (int) ($lateData['days'] ?? 0);
        $missing = array_values(array_filter((array) ($lateData['missing_dates'] ?? [])));

        if ($days <= 0) {
            return ['days' => 0, 'dates' => [], 'missing_dates' => []];
        }

        $dates = array_values(array_filter((array) ($lateData['dates'] ?? [])));

        // Tanpa rincian tanggal tidak ada yang bisa disaring. Jangan diam-diam
        // dianggap nol — itu menghapus potongan yang sah. Biarkan angkanya apa adanya
        // dan catat, supaya ketimpangan datanya kelihatan waktu ditelusuri.
        if (empty($dates)) {
            Log::warning('Data telat laporan harian tanpa rincian tanggal; hari cuti tidak bisa dikecualikan.', [
                'employee_id' => $empId,
                'days' => $days,
            ]);

            return ['days' => $days, 'dates' => [], 'missing_dates' => []];
        }

        $record = $employee instanceof Employee
            ? $employee
            : Employee::find($empId);

        $leaveDates = array_flip(LeaveDayCategory::fullDayAwayDates($empId, $periodStart, $periodEnd));
        $kept = array_values(array_filter($dates, function ($date) use ($leaveDates, $record) {
            if (isset($leaveDates[$date])) {
                return false;
            }

            return $record === null || $record->isEmployedOn($date);
        }));

        return [
            'days' => count($kept),
            'dates' => $kept,
            'missing_dates' => array_values(array_intersect($missing, $kept)),
        ];
    }

    /**
     * @param  array  $missingDates  Bagian dari $lateDates yang laporannya bolong, bukan telat.
     *                               Rincian saja — jumlah harinya sudah termasuk di $lateDays.
     */
    private function buildDisciplinePenaltyComponent(int $lateDays, float $penaltyPerDay, array $lateDates = [], array $missingDates = []): array
    {
        $amount = $lateDays * $penaltyPerDay;
        $missing = array_flip($this->normalizeReportDates($missingDates));
        $lines = collect($lateDates)
            ->map(function ($date) use ($penaltyPerDay, $missing) {
                try {
                    $date = Carbon::parse($date);
                } catch (\Throwable) {
                    return null;
                }

                $isMissing = isset($missing[$date->toDateString()]);

                return [
                    'date' => $date->toDateString(),
                    'date_label' => $date->translatedFormat('d M Y'),
                    'day_label' => $date->translatedFormat('l'),
                    'description' => $isMissing ? 'Laporan harian tidak diisi' : 'Laporan harian terlambat',
                    'evidence' => $isMissing
                        ? 'Tidak ada laporan di DailyCloseApp'
                        : 'Ditandai terlambat oleh DailyCloseApp',
                    'amount' => $penaltyPerDay,
                ];
            })
            ->filter()
            ->unique('date')
            ->sortBy('date')
            ->values()
            ->all();

        return [
            'id' => null,
            'name' => 'Potongan Sanksi Laporan',
            'type' => 'deduction',
            'category' => 'recurring',
            'amount' => $amount,
            'is_taxable' => false,
            'is_auto' => true,
            'detail' => $lateDays.' hari × Rp '.number_format($penaltyPerDay, 0, ',', '.'),
            'penalty' => [
                'source' => 'Data sanksi laporan harian (telat & tidak diisi)',
                'count' => $lateDays,
                'unit_label' => 'hari kena sanksi laporan',
                'unit_amount' => $penaltyPerDay,
            ],
            'lines' => $lines,
        ];
    }

    /**
     * Hitung potongan alpha: Rp 100.000 per hari absent
     * Exclude hari libur, cuti, dan hari off shift
     */
    private function calculateAlphaPenalty(int $empId, $periodStart, $periodEnd, array $holidayDates, float $basicSalary): array
    {
        $perDay = self::ALPHA_PENALTY_PER_DAY;
        $periodStart = Carbon::parse($periodStart)->startOfDay();
        $periodEnd = Carbon::parse($periodEnd)->startOfDay();
        $countUntil = $periodEnd->copy()->min(Carbon::today());
        $leaveDates = $this->getApprovedLeaveDates($empId, $periodStart, $periodEnd);

        // Get off-shift dates
        $offDates = ScheduleAssignment::where('employee_id', $empId)
            ->whereBetween('date', [$periodStart, $countUntil])
            ->whereHas('shift', fn ($q) => $q->where('is_off', true))
            ->pluck('date')
            ->map(fn ($d) => Carbon::parse($d)->format('Y-m-d'))
            ->toArray();

        $excludedDates = array_flip(array_merge($holidayDates, $leaveDates, $offDates));

        $explicitAbsentDates = Attendance::where('employee_id', $empId)
            ->whereBetween('date', [$periodStart, $countUntil])
            ->where('status', 'absent')
            ->pluck('date')
            ->map(fn ($d) => Carbon::parse($d)->format('Y-m-d'))
            ->reject(fn ($date) => isset($excludedDates[$date]))
            ->values();

        $attendanceDates = Attendance::where('employee_id', $empId)
            ->whereBetween('date', [$periodStart, $countUntil])
            ->where(fn ($query) => $query->whereNull('review_status')->orWhere('review_status', 'approved'))
            ->pluck('date')
            ->map(fn ($d) => Carbon::parse($d)->format('Y-m-d'))
            ->flip();

        $employee = Employee::with(Employee::scheduleTemplateEagerLoads())->find($empId);
        $overrides = ScheduleAssignment::with('shift')
            ->where('employee_id', $empId)
            ->whereBetween('date', [$periodStart, $countUntil])
            ->get()
            ->keyBy(fn ($assignment) => Carbon::parse($assignment->date)->format('Y-m-d'));

        $inferredAbsentDates = collect();
        for ($date = $periodStart->copy(); $date->lte($countUntil); $date->addDay()) {
            $dateString = $date->format('Y-m-d');
            if (isset($excludedDates[$dateString]) || isset($attendanceDates[$dateString])) {
                continue;
            }

            // Belum masuk / sudah keluar → tak ada kewajiban hadir, jadi bukan alpha.
            if ($employee && ! $employee->isEmployedOn($date)) {
                continue;
            }

            // Override menang; template memakai yang BERLAKU pada tanggal itu, bukan yang
            // terpasang sekarang — jadwal yang pernah berubah tak lagi berlaku surut.
            $shift = $overrides->get($dateString)?->shift
                ?? $employee?->scheduleTemplateOn($date)?->getShiftForDay($date->dayOfWeekIso);

            if ($shift && ! $shift->is_off) {
                $inferredAbsentDates->push($dateString);
            }
        }

        $explicitAbsentLookup = $explicitAbsentDates->flip();
        $absentDates = $explicitAbsentDates
            ->merge($inferredAbsentDates)
            ->unique()
            ->sort()
            ->values();
        $lines = $absentDates->map(function (string $dateString) use ($explicitAbsentLookup, $perDay) {
            $date = Carbon::parse($dateString);

            return [
                'date' => $dateString,
                'date_label' => $date->translatedFormat('d M Y'),
                'day_label' => $date->translatedFormat('l'),
                'description' => 'Tidak hadir (Alpha)',
                'evidence' => $explicitAbsentLookup->has($dateString)
                    ? 'Status presensi tercatat Alpha'
                    : 'Tidak ada presensi pada hari kerja terjadwal',
                'amount' => $perDay,
            ];
        })->all();
        $absentDays = $absentDates->count();

        return [
            'days' => $absentDays,
            'amount' => $absentDays * $perDay,
            'per_day' => $perDay,
            'lines' => $lines,
        ];
    }

    /**
     * Hitung lembur sesuai PP No. 35 Tahun 2021 (turunan UU Cipta Kerja).
     *
     * Upah per jam lembur: 1/173 × gaji pokok × multiplier
     *
     * Hari kerja biasa:
     *   jam ke-1      = 1,5 × upah/jam
     *   jam ke-2 dst  = 2   × upah/jam
     *
     * Hari libur/istirahat (pola 5 hari kerja, 8 jam):
     *   jam 1–8 = 2×  |  jam 9 = 3×  |  jam 10+ = 4×
     *
     * Hari libur/istirahat (pola 6 hari kerja, 7 jam):
     *   jam 1–7 = 2×  |  jam 8 = 3×  |  jam 9+  = 4×
     *
     * Tarif progresif diterapkan per hari (per OvertimeRequest), bukan akumulasi.
     */
    private function calculateOvertime(int $empId, $periodStart, $periodEnd, array $holidayDates, float $basicSalary, float $multiplier = 1): array
    {
        $baseRate = ($basicSalary / 173) * $multiplier;

        $overtimes = OvertimeRequest::where('employee_id', $empId)
            ->whereBetween('date', [$periodStart, $periodEnd])
            ->where('status', 'approved')
            ->get();

        if ($overtimes->isEmpty()) {
            return ['total_amount' => 0, 'detail' => '', 'lines' => []];
        }

        // Pola hari kerja per minggu dari work schedule karyawan
        $employee = Employee::with(['workSchedule', 'scheduleTemplate.days.shift'])->find($empId);
        $workDaysPerWeek = $employee?->workSchedule?->work_days ?? 5;

        // Tanggal yang karyawan DIJADWALKAN MASUK (ada shift kerja / override non-off).
        // Dipakai untuk kasus security dsb: kalau lembur ter-tag 'holiday' PADAHAL ada
        // shift kerja di tanggal itu, lemburnya tetap dihitung tarif hari kerja biasa.
        $workingDates = ScheduleAssignment::where('employee_id', $empId)
            ->whereBetween('date', [$periodStart, $periodEnd])
            ->whereHas('shift', fn ($q) => $q->where('is_off', false))
            ->pluck('date')
            ->map(fn ($d) => Carbon::parse($d)->format('Y-m-d'))
            ->toArray();

        $totalAmount = 0;
        $workdayMins = 0;
        $holidayMins = 0;
        $shortHolidayMins = 0;
        $workdayAmount = 0;
        $holidayAmount = 0;
        $shortHolidayAmount = 0;
        $lines = [];

        foreach ($overtimes as $ot) {
            $payableMinutes = $ot->getPayableDuration();
            if ($payableMinutes <= 0) {
                continue;
            }

            $dateStr = Carbon::parse($ot->date)->format('Y-m-d');

            // Klasifikasi hari kerja vs libur MENGIKUTI overtime_type yang sudah ditetapkan
            // & divalidasi saat pengajuan (karyawan/approver memilih 'workday'/'holiday'),
            // konsisten dengan seluruh aplikasi (laporan lembur, dashboard, rekap absensi).
            // Security yang bertugas di tanggal merah diajukan sebagai 'workday' → tarif hari
            // kerja, walaupun tanggalnya libur nasional. Tabel Holiday TIDAK lagi menimpa tipe ini.
            //
            // Pengaman satu arah: kalau lembur ter-tag 'holiday' PADAHAL karyawan memang
            // dijadwalkan masuk (ada shift kerja) di tanggal itu, tetap dihitung tarif HARI KERJA.
            $hasWorkingShift = in_array($dateStr, $workingDates, true);
            $isHoliday = ! $hasWorkingShift && $ot->overtime_type === 'holiday';
            $isShortestWorkdayHoliday = $isHoliday
                && $this->isSixDayOfficialHolidayOnShortestWorkday($employee, $dateStr, $holidayDates, $workDaysPerWeek);

            // Hitung per hari agar tarif progresif ter-reset setiap hari
            $amount = $this->computeOvertimeAmount($payableMinutes, $baseRate, $isHoliday, $workDaysPerWeek, $isShortestWorkdayHoliday);
            $totalAmount += $amount;
            $lines[] = $this->overtimeLine($ot, $payableMinutes, $amount, $isHoliday, $isShortestWorkdayHoliday);

            if ($isShortestWorkdayHoliday) {
                $shortHolidayMins += $payableMinutes;
                $shortHolidayAmount += $amount;
            } elseif ($isHoliday) {
                $holidayMins += $payableMinutes;
                $holidayAmount += $amount;
            } else {
                $workdayMins += $payableMinutes;
                $workdayAmount += $amount;
            }
        }

        $detail = $this->buildOvertimeDetail(
            $workdayMins, $workdayAmount,
            $holidayMins, $holidayAmount,
            $shortHolidayMins, $shortHolidayAmount,
            $baseRate, $workDaysPerWeek
        );

        return [
            'total_amount' => round($totalAmount, 0),
            'detail' => $detail,
            'lines' => $lines,
        ];
    }

    /**
     * Hitung upah lembur untuk satu hari berdasarkan PP No. 35 Tahun 2021.
     */
    private function computeOvertimeAmount(int $minutes, float $baseRate, bool $isHoliday, int $workDaysPerWeek = 5, bool $isShortestWorkdayHoliday = false): float
    {
        $hours = $minutes / 60;

        if (! $isHoliday) {
            $first = min($hours, 1.0);
            $rest = max(0.0, $hours - 1.0);

            return ($first * 1.5 + $rest * 2.0) * $baseRate;
        }

        // Ambang batas jam berbeda tergantung pola kerja per minggu
        $threshold = ($workDaysPerWeek >= 6 && $isShortestWorkdayHoliday) ? 5.0 : (($workDaysPerWeek >= 6) ? 7.0 : 8.0);
        $tier1 = min($hours, $threshold);
        $tier2 = min(max(0.0, $hours - $threshold), 1.0);
        $tier3 = max(0.0, $hours - $threshold - 1.0);

        return ($tier1 * 2.0 + $tier2 * 3.0 + $tier3 * 4.0) * $baseRate;
    }

    private function overtimeLine(OvertimeRequest $overtime, int $minutes, float $amount, bool $isHoliday, bool $isShortestWorkdayHoliday = false): array
    {
        return [
            'date' => Carbon::parse($overtime->date)->format('Y-m-d'),
            'date_label' => Carbon::parse($overtime->date)->translatedFormat('d M Y'),
            'day_label' => Carbon::parse($overtime->date)->translatedFormat('l'),
            'type_label' => $isShortestWorkdayHoliday ? 'Libur hari kerja terpendek' : ($isHoliday ? 'Hari libur' : 'Hari kerja'),
            'duration_minutes' => $minutes,
            'duration_label' => $this->formatOvertimeMinutes($minutes),
            'time_label' => $this->overtimeTimeLabel($overtime),
            'reason' => trim((string) ($overtime->reason ?? '')),
            'amount' => round($amount, 0),
        ];
    }

    private function formatOvertimeMinutes(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        if ($hours > 0 && $remainingMinutes > 0) {
            return "{$hours}j {$remainingMinutes}m";
        }

        if ($hours > 0) {
            return "{$hours}j";
        }

        return "{$remainingMinutes}m";
    }

    private function overtimeTimeLabel(OvertimeRequest $overtime): string
    {
        $start = $overtime->actual_clock_in ?: $overtime->planned_start;
        $end = $overtime->actual_clock_out ?: $overtime->planned_end;

        if (! $start || ! $end) {
            return '-';
        }

        return Carbon::parse($start)->format('H:i').' - '.Carbon::parse($end)->format('H:i');
    }

    /**
     * Bangun string detail lembur untuk ditampilkan di slip gaji.
     */
    private function buildOvertimeDetail(int $workdayMins, float $workdayAmount, int $holidayMins, float $holidayAmount, int $shortHolidayMins, float $shortHolidayAmount, float $baseRate, int $workDaysPerWeek): string
    {
        $perJam = 'Rp '.number_format(round($baseRate, 0), 0, ',', '.');
        $parts = [];

        if ($workdayMins > 0) {
            $h = round($workdayMins / 60, 1);
            $parts[] = 'Hari kerja: '.number_format($h, 1, ',', '.').' jam'
                .' (1j×1,5 + selebihnya×2, @'.$perJam.'/jam)'
                .' = Rp '.number_format(round($workdayAmount, 0), 0, ',', '.');
        }

        if ($holidayMins > 0) {
            $h = round($holidayMins / 60, 1);
            $threshold = ($workDaysPerWeek >= 6) ? 7 : 8;
            $parts[] = 'Hari libur: '.number_format($h, 1, ',', '.').' jam'
                .' (1–'.$threshold.'j×2, '.($threshold + 1).'j×3, dst×4, @'.$perJam.'/jam)'
                .' = Rp '.number_format(round($holidayAmount, 0), 0, ',', '.');
        }

        if ($shortHolidayMins > 0) {
            $h = round($shortHolidayMins / 60, 1);
            $parts[] = 'Hari libur hari kerja terpendek: '.number_format($h, 1, ',', '.').' jam'
                .' (1-5j x2, 6j x3, dst x4, @'.$perJam.'/jam)'
                .' = Rp '.number_format(round($shortHolidayAmount, 0), 0, ',', '.');
        }

        return implode(' | ', $parts);
    }

    private function isSixDayOfficialHolidayOnShortestWorkday(?Employee $employee, string $dateStr, array $holidayDates, int $workDaysPerWeek): bool
    {
        if (! $employee || $workDaysPerWeek < 6 || ! in_array($dateStr, $holidayDates, true)) {
            return false;
        }

        // Template yang berlaku pada tanggal itu — bukan yang terpasang sekarang.
        $template = $employee->scheduleTemplateOn($dateStr);
        if (! $template) {
            return false;
        }

        $workdayDurations = $template->days
            ->map(fn ($day) => $day->shift)
            ->filter(fn ($shift) => $shift && ! $shift->is_off)
            ->map(fn ($shift) => $this->getPayrollShiftDurationMinutes($shift))
            ->filter(fn ($duration) => $duration > 0)
            ->values();

        if ($workdayDurations->count() < 6 || $workdayDurations->min() === $workdayDurations->max()) {
            return false;
        }

        $assignedShift = ScheduleAssignment::with('shift')
            ->where('employee_id', $employee->id)
            ->whereDate('date', $dateStr)
            ->first()
            ?->shift;

        $dateShift = $assignedShift ?: $template->getShiftForDay(Carbon::parse($dateStr)->dayOfWeekIso);
        if (! $dateShift || $dateShift->is_off) {
            return false;
        }

        return $this->getPayrollShiftDurationMinutes($dateShift) === $workdayDurations->min();
    }

    private function getPayrollShiftDurationMinutes($shift): int
    {
        return abs($shift->getShiftDurationMinutes());
    }

    /**
     * Get approved leave dates for an employee in a period
     */
    private function getApprovedLeaveDates(int $empId, $periodStart, $periodEnd): array
    {
        $leaves = LeaveRequest::where('employee_id', $empId)
            ->where('status', 'approved')
            ->where('start_date', '<=', $periodEnd)
            ->where('end_date', '>=', $periodStart)
            ->get();

        // Jangan pakai max()/min() Carbon langsung terhadap $periodStart/$periodEnd: keduanya
        // bisa mengembalikan instance milik pemanggil itu sendiri (mis. cuti yang mulai tepat
        // tanggal 1), lalu addDay() di bawah ikut menggeser awal periode payroll untuk semua
        // karyawan yang diproses sesudahnya. Lembur/telat/alpha di awal bulan jadi hilang.
        $periodFrom = Carbon::parse($periodStart)->startOfDay();
        $periodUntil = Carbon::parse($periodEnd)->startOfDay();

        $dates = [];
        foreach ($leaves as $leave) {
            $start = Carbon::parse($leave->start_date)->startOfDay();
            if ($start->lt($periodFrom)) {
                $start = $periodFrom->copy();
            }
            $end = Carbon::parse($leave->end_date)->startOfDay();
            if ($end->gt($periodUntil)) {
                $end = $periodUntil->copy();
            }
            while ($start->lte($end)) {
                $dates[] = $start->format('Y-m-d');
                $start->addDay();
            }
        }

        return $dates;
    }

    private function recalculateRunTotals(PayrollRun $run): void
    {
        $run->update([
            'total_earning' => $run->details()->sum('total_earning'),
            'total_deduction' => $run->details()->sum('total_deduction'),
            'total_net' => $run->details()->sum('net_salary'),
        ]);
    }
}
