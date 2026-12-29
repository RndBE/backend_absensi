<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\AttendanceLocationPing;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Setting;
use App\Support\AttendanceLateExcuse;
use App\Support\LiveLocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AttendanceController extends Controller
{
    public function realtime(Request $request)
    {
        $admin = Employee::find(session('admin_id'));
        $today = Carbon::today();

        // Karyawan dimuat utuh: batas jam kerja Live Location membaca kolom jadwalnya.
        $attendances = Attendance::with(['employee', 'employee.department:id,name'])
            ->whereHas('employee', fn ($q) => $q->where('company_id', $admin->company_id)
                ->when(\App\Support\AdminDataScope::departmentId($admin), fn ($e, $dept) => $e->where('department_id', $dept)))
            ->where('date', $today->toDateString())
            ->orderBy('clock_in', 'desc')
            ->paginate(50);

        $this->markLateExcused($attendances->getCollection());

        // Live Location: posisi terakhir tiap karyawan di halaman ini.
        $pageIds = $attendances->getCollection()->pluck('id');
        $lastPings = $this->lastPingsFor($pageIds);
        $pingCounts = $this->pingCountsFor($pageIds);
        $attendances->getCollection()->transform(function ($att) use ($lastPings, $pingCounts) {
            $att->live_location = $this->liveLocationSummary($att, $lastPings->get($att->id), (int) ($pingCounts[$att->id] ?? 0));

            return $att;
        });

        $liveLocation = [
            'enabled' => LiveLocation::enabled(),
            'interval_minutes' => LiveLocation::intervalMinutes(),
        ];

        $attData = $attendances->getCollection()
            ->map(fn (Attendance $att) => $this->detailPayload($att))
            ->keyBy('id');

        return view('admin.attendance.realtime', compact('attendances', 'liveLocation', 'attData'));
    }

    /** Izin datang terlambat → ditandai "Izin Terlambat", bukan "Terlambat". */
    private function markLateExcused(Collection $attendances): void
    {
        $attendances->each(fn ($att) => $att->late_excused = false);
        if (! $attendances->contains(fn ($att) => $att->is_late)) {
            return;
        }

        $leaves = LeaveRequest::with('leaveType')
            ->whereIn('employee_id', $attendances->pluck('employee_id'))
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $attendances->max(fn ($att) => $att->date->toDateString()))
            ->whereDate('end_date', '>=', $attendances->min(fn ($att) => $att->date->toDateString()))
            ->get()->groupBy('employee_id');

        $attendances->each(function ($att) use ($leaves) {
            $att->late_excused = $att->is_late && (
                AttendanceLateExcuse::manualPermissionStatusLabel($att->status) !== null
                || AttendanceLateExcuse::isLateArrivalLeave(
                    AttendanceLateExcuse::firstForDate($leaves->get($att->employee_id) ?? collect(), $att->date)
                )
            );
        });
    }

    /** Data panel Detail Presensi (dibaca JavaScript halaman Realtime). */
    private function detailPayload(Attendance $att): array
    {
        return [
            'id' => $att->id,
            'date' => $att->date->toDateString(),
            'date_label' => $att->date->translatedFormat('d M Y'),
            'name' => $att->employee->full_name ?? '-',
            'department' => $att->employee->department->name ?? '-',
            'position' => $att->employee->position ?? '',
            'clock_in' => $att->clock_in,
            'clock_out' => $att->clock_out,
            'clock_in_lat' => $att->clock_in_lat,
            'clock_in_lng' => $att->clock_in_lng,
            'clock_out_lat' => $att->clock_out_lat,
            'clock_out_lng' => $att->clock_out_lng,
            'clock_in_photo' => $att->clock_in_photo ? asset('storage/'.$att->clock_in_photo) : null,
            'clock_out_photo' => $att->clock_out_photo ? asset('storage/'.$att->clock_out_photo) : null,
            'is_late' => $att->is_late,
            'late_excused' => $att->late_excused ?? false,
            'is_remote' => $att->is_remote,
            'remote_notes' => $att->remote_notes,
            'live_location' => $att->live_location ?? ['status' => LiveLocation::STATUS_NONE, 'last' => null, 'count' => 0],
        ];
    }

    /**
     * Posisi terakhir karyawan yang presensi hari ini, untuk peta Live Location di Realtime
     * Presensi. Dipanggil ulang berkala oleh halaman.
     */
    public function liveLocations(Request $request): JsonResponse
    {
        $admin = Employee::find(session('admin_id'));
        $today = Carbon::today();

        // Hari ini, ditambah shift malam dari kemarin yang belum clock out: aplikasinya masih
        // mengirim titik sesudah tengah malam (lihat LiveLocation::openAttendanceFor).
        $attendances = $this->scopedAttendanceQuery($admin)
            ->with(['employee', 'employee.department:id,name'])
            ->where(fn ($q) => $q->where('date', $today->toDateString())
                ->orWhere(fn ($y) => $y->where('date', $today->copy()->subDay()->toDateString())
                    ->whereNotNull('clock_in')
                    ->whereNull('clock_out')))
            ->get();

        $ids = $attendances->pluck('id');
        $lastPings = $this->lastPingsFor($ids);
        $pingCounts = $this->pingCountsFor($ids);

        $attendances = $attendances
            // Presensi kemarin yang belum clock out: tampil bila jam kerjanya memang sampai hari ini
            // (shift malam) atau aplikasinya masih mengirim titik sesudah tengah malam (lembur
            // panjang / lupa clock out, sampai batas MAX_SESSION_HOURS).
            ->filter(fn (Attendance $att) => $att->date->isSameDay($today)
                || LiveLocation::reminderAt($att)->gte($today)
                || ($lastPings->get($att->id)?->recorded_at?->gte($today) ?? false))
            // Satu penanda per karyawan: presensi hari ini menang atas presensi kemarin.
            ->sortByDesc(fn (Attendance $att) => $att->date->toDateString())
            ->unique('employee_id');

        // Shift malam dari kemarin tidak ada di tabel halaman (hanya hari ini), jadi data panel
        // detailnya ikut dikirim supaya HR tetap bisa membuka jejaknya dari peta.
        $this->markLateExcused($attendances->reject(fn (Attendance $att) => $att->date->isSameDay($today)));

        $employees = $attendances
            ->map(function (Attendance $att) use ($lastPings, $pingCounts, $today) {
                $summary = $this->liveLocationSummary($att, $lastPings->get($att->id), (int) ($pingCounts[$att->id] ?? 0));
                if ($summary['last'] === null) {
                    return null;
                }

                $fromYesterday = ! $att->date->isSameDay($today);
                if ($fromYesterday) {
                    $att->live_location = $summary;
                }

                return [
                    'attendance_id' => $att->id,
                    'name' => $att->employee->full_name ?? '-',
                    'position' => $att->employee->position ?? '',
                    'department' => $att->employee->department->name ?? '-',
                    'photo' => $att->employee?->photo ? asset('storage/'.$att->employee->photo) : null,
                    'clock_in' => $att->clock_in ? substr($att->clock_in, 0, 5) : null,
                    'clock_out' => $att->clock_out ? substr($att->clock_out, 0, 5) : null,
                    'date' => $att->date->toDateString(),
                    'detail' => $fromYesterday ? $this->detailPayload($att) : null,
                ] + $summary;
            })
            ->filter()
            ->values();

        return response()->json([
            'enabled' => LiveLocation::enabled(),
            'interval_minutes' => LiveLocation::intervalMinutes(),
            'generated_at' => now()->format('H:i:s'),
            'office' => [
                'lat' => (float) Setting::getValue('office_latitude', '0'),
                'lng' => (float) Setting::getValue('office_longitude', '0'),
                'radius' => (int) Setting::getValue('office_radius_meters', '100'),
            ],
            'employees' => $employees,
        ]);
    }

    /** Jejak Live Location satu presensi, berurutan dari titik paling awal. */
    public function locationTrail(Request $request, int $id): JsonResponse
    {
        $admin = Employee::find(session('admin_id'));
        $attendance = $this->scopedAttendanceQuery($admin)->findOrFail($id);

        $points = LiveLocation::tableReady()
            ? $attendance->locationPings()->orderBy('recorded_at')->orderBy('id')->get()
            : collect();
        $last = $points->last();

        return response()->json([
            'attendance_id' => $attendance->id,
            'status' => LiveLocation::status($last?->recorded_at, $attendance->clock_out !== null, null, $this->deadlineFor($attendance, $last)),
            'interval_minutes' => LiveLocation::intervalMinutes(),
            'points' => $points->map(fn (AttendanceLocationPing $ping) => $ping->toMapPoint())->values(),
        ]);
    }

    /** Presensi milik perusahaan admin; manager hanya departemennya. */
    private function scopedAttendanceQuery(Employee $admin): Builder
    {
        return Attendance::whereHas('employee', fn ($q) => $q->where('company_id', $admin->company_id)
            ->when(\App\Support\AdminDataScope::departmentId($admin), fn ($e, $dept) => $e->where('department_id', $dept)));
    }

    /** Titik terakhir yang masuk per presensi, dikunci dengan attendance_id. */
    private function lastPingsFor(Collection $attendanceIds): Collection
    {
        if ($attendanceIds->isEmpty() || ! LiveLocation::tableReady()) {
            return collect();
        }

        $latestIds = AttendanceLocationPing::query()
            ->selectRaw('max(id)')
            ->whereIn('attendance_id', $attendanceIds)
            ->groupBy('attendance_id');

        return AttendanceLocationPing::whereIn('id', $latestIds)->get()->keyBy('attendance_id');
    }

    /** Jumlah titik per presensi. */
    private function pingCountsFor(Collection $attendanceIds): Collection
    {
        if ($attendanceIds->isEmpty() || ! LiveLocation::tableReady()) {
            return collect();
        }

        return AttendanceLocationPing::query()
            ->selectRaw('attendance_id, count(*) as total')
            ->whereIn('attendance_id', $attendanceIds)
            ->groupBy('attendance_id')
            ->pluck('total', 'attendance_id');
    }

    private function liveLocationSummary(Attendance $att, ?AttendanceLocationPing $last, int $count): array
    {
        return [
            'status' => LiveLocation::status($last?->recorded_at, $att->clock_out !== null, null, $this->deadlineFor($att, $last)),
            'last' => $last?->toMapPoint(),
            'count' => $count,
        ];
    }

    /** Jam "lewat jam pulang", hanya dihitung bila perlu (belum clock out dan sudah ada titik). */
    private function deadlineFor(Attendance $att, ?AttendanceLocationPing $last): ?Carbon
    {
        return $last && $att->clock_out === null && $att->clock_in ? LiveLocation::reminderAt($att) : null;
    }

    public function history(Request $request)
    {
        $admin = Employee::find(session('admin_id'));

        $query = Attendance::with([
            'employee:id,full_name,employee_code,department_id,employment_status',
            'employee.department:id,name',
            'reviewer:id,full_name',
        ])
            ->whereHas('employee', fn ($q) => $q->where('company_id', $admin->company_id)
                ->when(\App\Support\AdminDataScope::departmentId($admin), fn ($e, $dept) => $e->where('department_id', $dept)));

        if ($request->date_from) {
            $query->where('date', '>=', $request->date_from);
        }
        if ($request->date_to) {
            $query->where('date', '<=', $request->date_to);
        }
        if ($request->employee_id) {
            $query->where('employee_id', $request->employee_id);
        }
        if ($request->employment_status) {
            $query->whereHas('employee', fn ($q) => $q->where('employment_status', $request->employment_status));
        }
        if ($request->review_status) {
            $query->where('review_status', $request->review_status);
        }

        $attendances = $query->orderBy('date', 'desc')->orderBy('clock_in', 'desc')->paginate(20)->withQueryString();

        // Load izin yang sudah di-approve (mis. izin datang terlambat / pulang cepat) untuk
        // baris-baris yang tampil, agar label statusnya sama persis dengan halaman Rekap.
        $leavesByEmployee = collect();
        $employeeIdsOnPage = $attendances->pluck('employee_id')->unique()->values();
        if ($employeeIdsOnPage->isNotEmpty()) {
            $dateStrings = $attendances->getCollection()->map(fn ($att) => $att->date->toDateString());
            $leavesByEmployee = LeaveRequest::with('leaveType')
                ->whereIn('employee_id', $employeeIdsOnPage)
                ->where('status', 'approved')
                ->where('start_date', '<=', $dateStrings->max())
                ->where('end_date', '>=', $dateStrings->min())
                ->get()
                ->groupBy('employee_id');
        }

        $employees = Employee::where('company_id', $admin->company_id)->where('is_active', true)->select('id', 'full_name', 'employment_status')->get();
        $reviewSummary = [
            'pending' => Attendance::whereHas('employee', fn ($q) => $q->where('company_id', $admin->company_id))
                ->where('review_status', 'pending')
                ->count(),
            'rejected' => Attendance::whereHas('employee', fn ($q) => $q->where('company_id', $admin->company_id))
                ->where('review_status', 'rejected')
                ->count(),
        ];

        return view('admin.attendance.history', compact('attendances', 'employees', 'reviewSummary', 'leavesByEmployee'));
    }

    public function approveSecurityReview(Request $request, int $id)
    {
        $request->validate(['review_notes' => ['nullable', 'string', 'max:500']]);

        $attendance = $this->findAttendanceForCurrentCompany($id);
        $admin = Employee::find(session('admin_id'));

        $attendance->update([
            'review_status' => 'approved',
            'status' => 'present',
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
            'review_notes' => $request->input('review_notes'),
        ]);

        return back()->with('success', 'Presensi mencurigakan berhasil di-approve.');
    }

    public function rejectSecurityReview(Request $request, int $id)
    {
        $request->validate(['review_notes' => ['nullable', 'string', 'max:500']]);

        $attendance = $this->findAttendanceForCurrentCompany($id);
        $admin = Employee::find(session('admin_id'));

        $attendance->update([
            'review_status' => 'rejected',
            'status' => 'absent',
            'is_late' => false,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
            'review_notes' => $request->input('review_notes'),
        ]);

        return back()->with('success', 'Presensi mencurigakan ditolak dan tidak dihitung sebagai hadir.');
    }

    private function findAttendanceForCurrentCompany(int $id): Attendance
    {
        $admin = Employee::find(session('admin_id'));

        return Attendance::whereHas('employee', fn ($q) => $q->where('company_id', $admin->company_id))
            ->findOrFail($id);
    }
}
