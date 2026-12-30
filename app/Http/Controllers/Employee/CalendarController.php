<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Support\CalendarSheet;
use App\Support\CompanyCalendar;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Kalender kantor di portal karyawan. Isinya sama dengan app mobile (App\Support\CompanyCalendar). */
class CalendarController extends Controller
{
    public function index(Request $request)
    {
        $month = CompanyCalendar::parseMonth($request->query('month'));
        $calendar = CompanyCalendar::month($request->attributes->get('employee'), $month);

        return view('employee.calendar.index', [
            'calendar' => $calendar,
            'bands' => CalendarSheet::bands($calendar['days']),
            // Sel kosong sebelum tanggal 1, minggu dimulai hari Senin.
            'leadingBlanks' => $month->dayOfWeekIso - 1,
            'previousMonth' => $month->copy()->subMonth()->format('Y-m'),
            'nextMonth' => $month->copy()->addMonth()->format('Y-m'),
            'isCurrentMonth' => str_starts_with($calendar['today'], $calendar['month']),
            'direction' => self::direction($request, $month),
        ]);
    }

    /**
     * Arah perpindahan bulan, untuk geseran kisinya: 1 maju, -1 mundur, 0 bila halaman sebelumnya
     * bukan kalender.
     */
    private static function direction(Request $request, Carbon $month): int
    {
        $previous = parse_url((string) $request->headers->get('referer')) ?: [];
        if (($previous['path'] ?? null) !== parse_url(route('employee.calendar.index'), PHP_URL_PATH)) {
            return 0;
        }

        parse_str($previous['query'] ?? '', $query);

        return $month <=> CompanyCalendar::parseMonth($query['month'] ?? null);
    }
}
