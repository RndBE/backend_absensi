<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceLocationPing;
use App\Support\LiveLocation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Menerima titik Live Location dari aplikasi selama jam kerja.
 *
 * Jawaban `tracking: false` (409) berarti aplikasi harus menghentikan Live Location: HR
 * mematikannya, atau tidak ada presensi yang sedang berjalan (sudah clock out).
 */
class AttendanceLocationPingController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'points' => ['required', 'array', 'min:1', 'max:'.LiveLocation::MAX_POINTS_PER_REQUEST],
            'points.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'points.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'points.*.accuracy' => ['nullable', 'numeric', 'min:0'],
            'points.*.is_mocked' => ['nullable', 'boolean'],
            'points.*.recorded_at' => ['required', 'date'],
        ]);

        if (! LiveLocation::enabled()) {
            return $this->stopTracking('Live Location sedang dimatikan oleh HR.');
        }

        $employee = $request->user();
        if (! LiveLocation::tracksEmployee($employee)) {
            return $this->stopTracking('Live Location tidak berlaku untuk akun ini.');
        }

        $attendance = LiveLocation::openAttendanceFor($employee);
        if (! $attendance) {
            return $this->stopTracking('Tidak ada presensi yang sedang berjalan.');
        }

        // Dilacak sampai clock out. Lembur sering tanpa pengajuan di muka, jadi lewat jam pulang
        // tidak menghentikan pelacakan; hanya batas keras (lupa clock out) yang menghentikannya.
        $deadline = LiveLocation::sessionDeadline($attendance);
        if (now()->gt($deadline)) {
            return $this->stopTracking('Live Location berhenti: sudah '.LiveLocation::MAX_SESSION_HOURS.' jam sejak clock in. Jangan lupa clock out.');
        }

        // Lewat jam pulang + GRACE_HOURS: ingatkan clock out sekali (yang lembur cukup mengabaikan).
        $reminded = now()->gt(LiveLocation::reminderAt($attendance))
            && LiveLocation::remindClockOutOnce($attendance, $employee);

        // Hanya titik selama jam kerja ini; titik dari luar rentang (jam HP sangat meleset, sisa
        // kiriman lama) dilewati tanpa menggagalkan titik lain.
        $earliest = LiveLocation::clockInAt($attendance)->subMinutes(LiveLocation::CLOCK_TOLERANCE_MINUTES);
        $latest = now()->addMinutes(LiveLocation::CLOCK_TOLERANCE_MINUTES)->min($deadline);
        $timezone = config('app.timezone');

        $saved = 0;
        foreach ($data['points'] as $point) {
            $recordedAt = Carbon::parse($point['recorded_at'])->setTimezone($timezone);
            if ($recordedAt->lt($earliest) || $recordedAt->gt($latest)) {
                continue;
            }

            $accuracy = isset($point['accuracy']) ? min((float) $point['accuracy'], 99999) : null;

            AttendanceLocationPing::create([
                'attendance_id' => $attendance->id,
                'employee_id' => $employee->id,
                'latitude' => $point['latitude'],
                'longitude' => $point['longitude'],
                'accuracy_meters' => $accuracy,
                'is_mocked' => (bool) ($point['is_mocked'] ?? false),
                'recorded_at' => $recordedAt,
            ]);
            $saved++;
        }

        return response()->json([
            'success' => true,
            'tracking' => true,
            'saved' => $saved,
            'interval_minutes' => LiveLocation::intervalMinutes(),
            'clock_out_reminder_sent' => $reminded,
        ]);
    }

    private function stopTracking(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'tracking' => false,
            'message' => $message,
        ], 409);
    }
}
