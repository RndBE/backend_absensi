<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Support\CalendarSheet;
use App\Support\CompanyCalendar;
use Illuminate\Http\Request;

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
        ]);
    }
}
