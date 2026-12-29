<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Notification;
use App\Models\ScheduleAssignment;
use App\Models\Setting;
use App\Support\LeaveDayCategory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Pengingat clock-in — SHIFT-AWARE & PRA-SHIFT: karyawan diingatkan beberapa menit
 * SEBELUM jam masuknya sendiri (setting `clockin_reminder_before`) bila belum clock-in.
 * Jadi tiap orang diingatkan menjelang jam masuknya (jam 8, jam 9, security malam, dst),
 * bukan satu jam global untuk semua — agar absen tepat waktu.
 *
 * Jadwal seseorang diresolusi dengan tangga yang SAMA seperti App\Support\ScheduledWorkingDays:
 *   1. Override `schedule_assignments` pada tanggal itu — paling menang (juga menang atas libur,
 *      mis. security yang tetap masuk saat tanggal merah).
 *   2. Hari libur perusahaan — membatalkan jalur template.
 *   3. Template mingguan `employees.schedule_template_id` → `schedule_template_days`.
 * Yang sedang cuti/sakit sehari penuh (sudah di-ACC) tidak diingatkan, apa pun jadwalnya. WFH
 * dan izin parsial tetap diingatkan karena orangnya tetap harus clock-in.
 * Karyawan yang hanya punya `work_schedule_id` belum tercakup: work schedule tidak menyimpan
 * jam mulai per hari, jadi waktu ingatkan tak bisa dihitung.
 *
 * Dua jalur berbagi kandidat & logika yang sama:
 * - dueForDate(): read-only, berbasis jendela `since` — untuk kanal luar (Tessa poll).
 * - remindForNow(): mengirim (WhatsApp + in-app + FCM) dengan dedup harian — untuk scheduler backend.
 */
class ClockinReminderService
{
    /** Default menit sebelum jam masuk untuk mengingatkan. */
    public const BEFORE_MINUTES = 15;

    /** Toleransi menit SETELAH jam masuk agar yang terlambat tetap dapat satu nudge. */
    public const LATE_GRACE_MINUTES = 30;

    public static function isEnabled(): bool
    {
        return Setting::getValue('clockin_reminder_enabled', '0') === '1';
    }

    /** Menit sebelum jam masuk, dari Pengaturan Presensi (fallback ke default). */
    public static function beforeMinutes(): int
    {
        return max(0, (int) Setting::getValue('clockin_reminder_before', self::BEFORE_MINUTES));
    }

    /**
     * Daftar penerima reminder clock-in yang JATUH TEMPO pada jendela (since, now] (read-only,
     * tanpa mengirim). Dipakai kanal luar (Tessa/WhatsApp) yang men-dedup lewat `since`.
     * $since kosong → lookback 30 menit.
     *
     * @return Collection<int, array{employee_id:int, name:string, phone:?string, shift_start:string, title:string, message:string}>
     */
    public static function dueForDate(Carbon $date, ?int $companyId = null, ?Carbon $since = null): Collection
    {
        if (! self::isEnabled()) {
            return collect();
        }

        $now = now();
        $since = $since ?: $now->copy()->subMinutes(30);
        $dateStr = $date->toDateString();
        $before = self::beforeMinutes();

        return self::candidates($date, $companyId)
            ->filter(function (array $c) use ($dateStr, $now, $since, $before) {
                $remindAt = self::remindAt($c['shift_start'], $dateStr, $before);

                return $remindAt->gt($since) && $remindAt->lte($now);
            })
            ->map(fn (array $c) => self::payload($c))
            ->values();
    }

    /**
     * Kirim reminder clock-in untuk semua yang jatuh tempo pada $now — WhatsApp (gateway
     * backend) + notifikasi in-app + push FCM. Aman dipanggil tiap menit oleh scheduler.
     *
     * Tiap kanal punya dedup harian SENDIRI, jadi kanal yang mati tidak menahan kanal lain:
     * - in-app + push FCM: dikirim tepat di waktu ingatkan, sekali sehari (baris
     *   `notifications` bertipe clockin_reminder = penandanya).
     * - WhatsApp: penandanya di cache, diisi hanya bila gateway menerima pesannya. Gagal →
     *   dicoba ulang menit berikutnya sampai jendela habis.
     * Dulu push ditahan sampai WA berhasil, sehingga gateway yang mati membuat push baru
     * keluar di menit terakhir jendela (08:29 untuk jam masuk 08:00), bukan 15 menit sebelum.
     *
     * @return array{in_app:int, wa_sent:int, wa_failed:int, skipped:int}
     */
    public static function remindForNow(Carbon $now, ?int $companyId = null): array
    {
        if (! self::isEnabled()) {
            return ['in_app' => 0, 'wa_sent' => 0, 'wa_failed' => 0, 'skipped' => 0];
        }

        $date = $now->copy()->startOfDay();
        $dateStr = $date->toDateString();
        $before = self::beforeMinutes();

        $inApp = 0;
        $waSent = 0;
        $waFailed = 0;
        $skipped = 0;

        foreach (self::candidates($date, $companyId) as $c) {
            $employee = $c['employee'];
            $remindAt = self::remindAt($c['shift_start'], $dateStr, $before);

            // Jendela kirim: dari waktu ingatkan sampai sedikit setelah jam masuk (nudge terlambat).
            $windowEnd = Carbon::parse($dateStr.' '.$c['shift_start'])->addMinutes(self::LATE_GRACE_MINUTES);
            if ($now->lt($remindAt) || $now->gt($windowEnd)) {
                $skipped++;
                continue;
            }

            $payload = self::payload($c);
            $adaKiriman = false;

            // 1. In-app + push FCM — sekali sehari, tidak menunggu WA. Jalur template tak punya
            //    assignment untuk dirujuk, jadi referensinya dikosongkan.
            if (! self::alreadyReminded($employee->id, $date)) {
                $notif = Notification::create([
                    'employee_id' => $employee->id,
                    'title' => $payload['title'],
                    'message' => $payload['message'],
                    'type' => 'clockin_reminder',
                    'reference_type' => $c['assignment_id'] ? ScheduleAssignment::class : null,
                    'reference_id' => $c['assignment_id'],
                ]);
                $inApp++;
                $adaKiriman = true;

                // Lewati diam-diam bila tak ada token.
                FcmService::sendToEmployee($employee, $notif->title, $notif->message, [
                    'type' => 'clockin_reminder',
                    'reference_type' => 'attendance',
                    'reference_id' => (string) ($c['assignment_id'] ?? $employee->id),
                ]);
            }

            // 2. WhatsApp — kanal yang dilihat security. Dedup sendiri; gagal → coba lagi menit depan.
            $waKey = self::waSentKey($employee->id, $date);
            if (filled($employee->phone) && ! Cache::has($waKey)) {
                $adaKiriman = true;
                if (self::sendWhatsApp($employee->id, $employee->phone, $payload['message'])) {
                    Cache::put($waKey, true, $date->copy()->endOfDay());
                    $waSent++;
                } else {
                    $waFailed++;
                }
            }

            if (! $adaKiriman) {
                $skipped++;
            }
        }

        return ['in_app' => $inApp, 'wa_sent' => $waSent, 'wa_failed' => $waFailed, 'skipped' => $skipped];
    }

    /**
     * True hanya bila gateway benar-benar menerima pesannya.
     *
     * Http::post() TIDAK melempar exception untuk respons 4xx/5xx — hanya untuk gagal
     * koneksi. Tanpa memeriksa successful(), gateway yang menjawab 401 (API key salah) atau
     * 500 akan terhitung sebagai berhasil.
     */
    private static function sendWhatsApp(int $employeeId, string $phone, string $message): bool
    {
        try {
            $response = app(WhatsAppGatewayService::class)->sendText($phone, $message);

            if ($response->successful()) {
                return true;
            }

            Log::warning('Clock-in reminder WhatsApp ditolak gateway', [
                'employee_id' => $employeeId,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 300),
            ]);

            return false;
        } catch (\Throwable $e) {
            Log::warning('Clock-in reminder WhatsApp gagal terkirim', [
                'employee_id' => $employeeId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Karyawan aktif (dalam scope perusahaan) yang terjadwal MASUK pada $date, punya jam mulai
     * shift, BELUM clock-in, dan tidak sedang cuti/sakit sehari penuh. Jadwal diambil dari override per tanggal lebih dulu; sisanya
     * dari template mingguan (kecuali hari libur).
     *
     * @return Collection<int, array{employee: Employee, shift_start: string, assignment_id: ?int}>
     */
    private static function candidates(Carbon $date, ?int $companyId): Collection
    {
        $dateStr = $date->toDateString();

        // Tidak perlu diingatkan: sudah clock-in, atau sedang cuti/sakit sehari penuh.
        $skip = Attendance::whereDate('date', $dateStr)
            ->whereNotNull('clock_in')
            ->pluck('employee_id')
            ->concat(LeaveDayCategory::fullDayAwayEmployeeIds($date))
            ->flip();

        $out = collect();

        // 1. Override per tanggal — menang atas template DAN atas hari libur.
        $assignments = ScheduleAssignment::query()
            ->whereDate('date', $dateStr)
            ->whereHas('employee', fn ($q) => $q->where('is_active', true)
                ->when($companyId, fn ($e) => $e->where('company_id', $companyId)))
            ->with(['employee', 'shift:id,start_time,is_off'])
            ->get();

        $overridden = [];

        foreach ($assignments as $a) {
            if (! $a->employee) {
                continue;
            }

            // Ditandai "sudah diputuskan lewat override" walau hasilnya libur / dilewati,
            // supaya template tidak menimpanya di bawah.
            $overridden[$a->employee_id] = true;

            if ($skip->has($a->employee_id) || ! $a->shift || $a->shift->is_off || ! $a->shift->start_time) {
                continue;
            }

            $out->push([
                'employee' => $a->employee,
                'shift_start' => (string) $a->shift->start_time,
                'assignment_id' => $a->id,
            ]);
        }

        // 2. Template mingguan, untuk yang tak punya override pada tanggal itu.
        $templated = Employee::query()
            ->where('is_active', true)
            ->whereNotNull('schedule_template_id') // penunjuk template yang berlaku sekarang
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->when($overridden !== [], fn ($q) => $q->whereNotIn('id', array_keys($overridden)))
            ->with(Employee::scheduleTemplateEagerLoads())
            ->get();

        // Libur perusahaan pada tanggal itu — hanya membatalkan jalur template.
        $holidayCompanies = Holiday::whereDate('date', $dateStr)->pluck('company_id')->flip();

        foreach ($templated as $employee) {
            if ($skip->has($employee->id) || $holidayCompanies->has($employee->company_id)) {
                continue;
            }

            // Menghormati riwayat template + masa kerja; null bila OFF / belum masuk / sudah keluar.
            $shift = $employee->templateShiftOn($date);
            if (! $shift || ! $shift->start_time) {
                continue;
            }

            $out->push([
                'employee' => $employee,
                'shift_start' => (string) $shift->start_time,
                'assignment_id' => null,
            ]);
        }

        return $out->unique(fn (array $c) => $c['employee']->id)->values();
    }

    /** Waktu ingatkan = jam masuk shift DIKURANGI jeda (menit). */
    private static function remindAt(string $shiftStart, string $dateStr, int $before): Carbon
    {
        return Carbon::parse($dateStr.' '.$shiftStart)->subMinutes($before);
    }

    /**
     * Penanda "WA pengingat hari ini sudah diterima gateway". Di cache, bukan tabel: kalau
     * cache dibersihkan, akibat terburuknya satu WA terkirim ulang.
     */
    private static function waSentKey(int $employeeId, Carbon $date): string
    {
        return "clockin_reminder_wa:{$employeeId}:{$date->toDateString()}";
    }

    /** Satu reminder in-app/push per karyawan per hari — berlaku untuk jalur override maupun template. */
    private static function alreadyReminded(int $employeeId, Carbon $date): bool
    {
        return Notification::where('employee_id', $employeeId)
            ->where('type', 'clockin_reminder')
            ->whereDate('created_at', $date->toDateString())
            ->exists();
    }

    /** Baris siap-kirim (wire-safe: tanpa model Employee). */
    private static function payload(array $c): array
    {
        $start = substr($c['shift_start'], 0, 5);
        $name = $c['employee']->full_name;

        return [
            'employee_id' => $c['employee']->id,
            'name' => $name,
            'phone' => $c['employee']->phone,
            'shift_start' => $start,
            'title' => 'Pengingat Clock-In',
            'message' => "Halo {$name}, shift Anda mulai pukul {$start}. Jangan lupa clock-in ya.",
        ];
    }
}
