<?php

namespace App\Support;

use App\Models\CompanyEvent;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\ScheduleAssignment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Kalender kantor satu bulan untuk satu karyawan, dipakai bersama oleh app mobile dan portal.
 *
 * Isinya hari libur, acara kantor, ulang tahun, cuti rekan sekantor yang sudah disetujui, serta
 * jadwal dan cuti karyawan itu sendiri.
 *
 * Batas privasi yang wajib dipertahankan:
 * - Cuti rekan tampil juga untuk tanggal yang belum tiba, supaya rapat dan pekerjaan bisa
 *   diatur. Karena itu yang dikirim hanya nama, departemen, rentang tanggal, dan apakah itu
 *   cuti, izin, atau sakit. Nama jenisnya (mis. Cuti Melahirkan) dan alasannya tidak ikut,
 *   berbeda dengan Timeline yang baru menyebut nama jenisnya setelah harinya tiba.
 * - Tahun lahir tidak pernah ikut, sama seperti di Timeline.
 */
class CompanyCalendar
{
    /** Keterangan jenis, sekaligus urutan tampilnya dalam satu tanggal. */
    public const TYPES = [
        'holiday' => 'Hari libur',
        'event' => 'Acara kantor',
        'leave' => 'Cuti/izin saya',
        'wfh' => 'WFH saya',
        'colleague' => 'Cuti/izin rekan',
        'birthday' => 'Ulang tahun',
    ];

    /** Keterangan item `leave` menurut `category`-nya, dari LeaveDayCategory::kind(). */
    public const LEAVE_LABELS = [
        LeaveDayCategory::CUTI => 'Cuti saya',
        LeaveDayCategory::IZIN => 'Izin saya',
        LeaveDayCategory::SAKIT => 'Sakit saya',
    ];

    /** Judul kelompok cuti rekan di rincian menurut `category`-nya, sekaligus urutannya. */
    public const COLLEAGUE_LABELS = [
        LeaveDayCategory::CUTI => 'Cuti rekan',
        LeaveDayCategory::IZIN => 'Izin rekan',
        LeaveDayCategory::SAKIT => 'Sakit rekan',
    ];

    /** Bulan dari parameter `month` (Y-m). Yang kosong atau tidak masuk akal menjadi bulan ini. */
    public static function parseMonth(mixed $value, ?Carbon $today = null): Carbon
    {
        if (is_string($value) && preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $value)) {
            return Carbon::parse("$value-01")->startOfDay();
        }

        return ($today ?? Carbon::today())->copy()->startOfMonth();
    }

    /**
     * @return array{month: string, month_label: string, today: string, days: list<array<string, mixed>>}
     */
    public static function month(Employee $employee, Carbon $month, ?Carbon $today = null): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth()->startOfDay();

        $holidays = Holiday::where('company_id', $employee->company_id)
            ->whereDate('date', '>=', $start->toDateString())
            ->whereDate('date', '<=', $end->toDateString())
            ->get()
            ->keyBy(fn (Holiday $holiday) => $holiday->date->toDateString());

        $leaves = self::ownLeaves($employee, $start, $end);
        $items = [];

        foreach ($holidays as $date => $holiday) {
            $name = $holiday->name ?: 'Hari libur';
            $isCollective = HolidayTheme::isCollectiveLeave($name);

            // Import menyimpan cuti bersama sebagai libur nasional juga, jadi namanya diperiksa lebih dulu.
            // Kolom is_national bisa belum ada di skema lama; tanpa keterangan dianggap nasional.
            $items[$date][] = [
                ...self::item('holiday', $name, match (true) {
                    $isCollective => 'Cuti bersama',
                    $holiday->is_national === false => 'Libur perusahaan',
                    default => 'Libur nasional',
                }),
                'theme' => HolidayTheme::of($name),
                'is_collective_leave' => $isCollective,
            ];
        }

        $events = self::events($employee, $start, $end);
        // Ulangan mingguan/bulanan di hari libur dilewati. Ulangan yang mulai di bulan sebelumnya
        // (acara beberapa hari) juga perlu dicek, jadi rentang liburnya dimulai sebulan lebih awal.
        $skipDates = $events->contains(fn (CompanyEvent $event) => $event->isRepeating())
            ? CompanyEvent::holidayDates((int) $employee->company_id, $start->copy()->subDays(CompanyEvent::MAX_DAYS['monthly']), $end)
            : [];

        foreach ($events as $event) {
            foreach ($event->occurrencesBetween($start, $end, $skipDates) as [$from, $to]) {
                $range = $from->isSameDay($to) ? null : self::rangeLabel($from, $to);
                $repeat = $event->repeatLabel();

                foreach (self::datesWithin($from, $to, $start, $end) as $date) {
                    $items[$date->toDateString()][] = self::item(
                        'event',
                        $event->title,
                        $event->timeLabelOn($date, $from, $to),
                        range: $range && $repeat ? "$range · $repeat" : ($range ?? $repeat),
                        location: $event->location,
                        description: $event->description,
                    );
                }
            }
        }

        $awayDates = [];

        foreach ($leaves as $leave) {
            $isWfh = AttendanceLateExcuse::isWfhLeave($leave);
            $isAway = LeaveDayCategory::isFullDayAway($leave);
            $name = $leave->leaveType?->name ?: 'Izin';
            $item = self::item($isWfh ? 'wfh' : 'leave', $name, 'Sudah disetujui', range: self::leaveRange($leave));

            if (! $isWfh) {
                $kind = LeaveDayCategory::kind($leave);
                $item = [
                    ...$item,
                    'label' => self::LEAVE_LABELS[$kind],
                    'category' => $kind,
                    'theme' => self::leaveTheme($kind, $name),
                ];
            }

            foreach (self::datesWithin($leave->start_date, $leave->end_date, $start, $end) as $date) {
                $key = $date->toDateString();
                $items[$key][] = $item;

                if ($isAway) {
                    $awayDates[$key] = true;
                }
            }
        }

        foreach (self::colleagueLeaves($employee, $start, $end) as $date => $people) {
            $items[$date] = array_merge($items[$date] ?? [], array_values($people));
        }

        foreach (self::birthdays($employee, $start, $end) as $date => $people) {
            foreach ($people as $person) {
                $items[$date][] = self::item('birthday', $person['name'], $person['department']);
            }
        }

        $schedules = self::schedules($employee, $start, $end, $holidays->keys()->flip()->all());
        $days = [];

        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $key = $date->toDateString();
            $days[] = [
                'date' => $key,
                'date_label' => $date->copy()->locale('id')->translatedFormat('l, j F Y'),
                // Jadwal tidak ditulis di hari cuti: jam kerja di sebelah kata "Cuti" menyesatkan.
                'schedule' => isset($awayDates[$key]) ? null : $schedules[$key],
                'items' => self::inTypeOrder($items[$key] ?? []),
            ];
        }

        return [
            'month' => $start->format('Y-m'),
            'month_label' => $start->copy()->locale('id')->translatedFormat('F Y'),
            'today' => ($today ?? Carbon::today())->toDateString(),
            'days' => $days,
        ];
    }

    /** @return Collection<int, CompanyEvent> */
    private static function events(Employee $employee, Carbon $start, Carbon $end)
    {
        // Kode bisa lebih dulu terpasang daripada migrasinya; kalendernya tetap harus terbuka.
        if (! Schema::hasTable('company_events')) {
            return collect();
        }

        return CompanyEvent::where('company_id', $employee->company_id)
            ->overlapping($start, $end)
            ->orderBy('start_date')
            ->orderBy('start_time')
            ->orderBy('id')
            ->get();
    }

    /**
     * Gambar untuk cuti, izin, atau sakit sendiri (kunci di CalendarPictures). Payung pantai tidak
     * pantas untuk cuti duka atau melahirkan; keduanya null dan memakai gambar umum yang tenang.
     */
    private static function leaveTheme(string $kind, string $name): ?string
    {
        return match (true) {
            $kind === LeaveDayCategory::SAKIT => 'sick',
            $kind === LeaveDayCategory::IZIN => 'permission',
            (bool) preg_match('/duka|meninggal|kematian|wafat|melahirkan|bersalin|keguguran/i', $name) => null,
            default => 'leave',
        };
    }

    /** @return Collection<int, LeaveRequest> */
    private static function ownLeaves(Employee $employee, Carbon $start, Carbon $end)
    {
        return LeaveRequest::with('leaveType')
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString())
            ->orderBy('start_date')
            ->get();
    }

    /**
     * Rekan yang tidak bekerja sehari penuh, per tanggal, satu kali per orang. WFH dan izin
     * datang terlambat/pulang cepat tidak ikut karena orangnya tetap bekerja.
     *
     * @return array<string, array<int, array<string, ?string>>>
     */
    private static function colleagueLeaves(Employee $employee, Carbon $start, Carbon $end): array
    {
        $order = array_flip(array_keys(self::COLLEAGUE_LABELS));
        $leaves = LeaveRequest::query()
            // `reason` sengaja tidak diambil; lihat batas privasi di atas.
            ->select('id', 'employee_id', 'leave_type_id', 'start_date', 'end_date')
            ->where('status', 'approved')
            ->where('employee_id', '!=', $employee->id)
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString())
            ->whereHas('employee', fn ($query) => $query
                ->where('company_id', $employee->company_id)
                ->where('is_active', true))
            ->with(['employee:id,full_name,department_id', 'employee.department:id,name', 'leaveType:id,name'])
            ->get()
            ->filter(fn (LeaveRequest $leave) => LeaveDayCategory::isFullDayAway($leave))
            ->sortBy(fn (LeaveRequest $leave) => [$order[LeaveDayCategory::kind($leave)], $leave->employee->full_name]);

        $perDate = [];

        foreach ($leaves as $leave) {
            foreach (self::datesWithin($leave->start_date, $leave->end_date, $start, $end) as $date) {
                $perDate[$date->toDateString()][$leave->employee_id] ??= [
                    ...self::item(
                        'colleague',
                        (string) $leave->employee->full_name,
                        $leave->employee->department?->name,
                        range: self::leaveRange($leave),
                    ),
                    'category' => LeaveDayCategory::kind($leave),
                ];
            }
        }

        return $perDate;
    }

    private static function leaveRange(LeaveRequest $leave): ?string
    {
        return $leave->start_date->isSameDay($leave->end_date)
            ? null
            : self::rangeLabel($leave->start_date, $leave->end_date);
    }

    /** @return array<string, list<array{name: string, department: ?string}>> */
    private static function birthdays(Employee $employee, Carbon $start, Carbon $end): array
    {
        $people = Employee::query()
            ->select('id', 'full_name', 'department_id', 'birth_date')
            ->where('company_id', $employee->company_id)
            ->where('is_active', true)
            ->whereNotNull('birth_date')
            ->with('department:id,name')
            ->orderBy('full_name')
            ->get();

        $perDate = [];

        foreach ($people as $person) {
            // Perayaan terakhir sampai akhir bulan ini; di luar bulan berarti bukan bulan ini.
            $date = DashboardTimeline::latestBirthdayOccurrence($person->birth_date, $end);

            if ($date->gte($start)) {
                $perDate[$date->toDateString()][] = [
                    'name' => (string) $person->full_name,
                    'department' => $person->department?->name,
                ];
            }
        }

        return $perDate;
    }

    /**
     * Jadwal per tanggal dengan urutan yang sama seperti ScheduledWorkingDays: jadwal khusus
     * tanggal itu, hari libur, template yang berlaku saat itu, lalu work schedule tetap.
     *
     * @param  array<string, mixed>  $holidayDates
     * @return array<string, array{name: string, time: ?string, is_off: bool}|null>
     */
    private static function schedules(Employee $employee, Carbon $start, Carbon $end, array $holidayDates): array
    {
        $overrides = ScheduleAssignment::with('shift')
            ->where('employee_id', $employee->id)
            ->whereDate('date', '>=', $start->toDateString())
            ->whereDate('date', '<=', $end->toDateString())
            ->get()
            ->keyBy(fn (ScheduleAssignment $assignment) => $assignment->date->toDateString());

        $employee->loadMissing(Employee::scheduleTemplateEagerLoads());

        $schedules = [];

        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $key = $date->toDateString();
            $shift = $overrides->get($key)?->shift;

            $schedules[$key] = match (true) {
                ! $employee->isEmployedOn($date) => null,
                $shift !== null => self::shift($shift->name, $shift->start_time, $shift->end_time, (bool) $shift->is_off),
                isset($holidayDates[$key]) => self::shift('Libur', null, null, true),
                default => self::regularSchedule($employee, $date),
            };
        }

        return $schedules;
    }

    /** @return array{name: string, time: ?string, is_off: bool}|null */
    private static function regularSchedule(Employee $employee, Carbon $date): ?array
    {
        $shift = $employee->scheduleTemplateOn($date)?->getShiftForDay($date->dayOfWeekIso);

        if ($shift) {
            return self::shift($shift->name, $shift->start_time, $shift->end_time, (bool) $shift->is_off);
        }

        $fixed = $employee->work_schedule_id ? $employee->workSchedule : null;

        return $fixed ? self::shift($fixed->name, $fixed->start_time, $fixed->end_time, false) : null;
    }

    /** @return array{name: string, time: ?string, is_off: bool} */
    private static function shift(string $name, ?string $start, ?string $end, bool $isOff): array
    {
        return [
            'name' => $isOff ? 'Libur' : $name,
            'time' => $isOff || ! $start || ! $end ? null : substr($start, 0, 5).' - '.substr($end, 0, 5),
            'is_off' => $isOff,
        ];
    }

    /** @return array<string, ?string> */
    private static function item(
        string $type,
        string $title,
        ?string $detail,
        ?string $range = null,
        ?string $location = null,
        ?string $description = null,
    ): array {
        return [
            'type' => $type,
            'label' => self::TYPES[$type],
            'title' => $title,
            'detail' => $detail,
            'range' => $range,
            'location' => $location,
            'description' => $description,
        ];
    }

    /**
     * @param  list<array<string, ?string>>  $items
     * @return list<array<string, ?string>>
     */
    private static function inTypeOrder(array $items): array
    {
        $order = array_flip(array_keys(self::TYPES));
        usort($items, fn (array $a, array $b) => $order[$a['type']] <=> $order[$b['type']]);

        return $items;
    }

    /** @return iterable<Carbon> Tanggal dari $from sampai $to yang jatuh di dalam rentang bulan. */
    private static function datesWithin(Carbon $from, Carbon $to, Carbon $start, Carbon $end): iterable
    {
        $first = $from->gt($start) ? $from : $start;
        $last = $to->lt($end) ? $to : $end;

        for ($date = $first->copy()->startOfDay(); $date->lte($last); $date->addDay()) {
            yield $date->copy();
        }
    }

    /** "5 - 7 Januari 2027"; bulan atau tahun yang berbeda ditulis di kedua sisi. */
    public static function rangeLabel(Carbon $from, Carbon $to): string
    {
        $format = match (true) {
            $from->year !== $to->year => 'j F Y',
            $from->month !== $to->month => 'j F',
            default => 'j',
        };

        return $from->copy()->locale('id')->translatedFormat($format)
            .' - '.$to->copy()->locale('id')->translatedFormat('j F Y');
    }
}
