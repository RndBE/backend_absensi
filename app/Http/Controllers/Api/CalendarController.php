<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\CompanyCalendar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Kalender kantor untuk app mobile: GET /api/calendar?month=2027-01 */
class CalendarController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => CompanyCalendar::month(
                $request->user(),
                CompanyCalendar::parseMonth($request->query('month')),
            ),
        ]);
    }
}
