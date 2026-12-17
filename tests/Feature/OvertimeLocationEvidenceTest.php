<?php

namespace Tests\Feature;

use App\Models\OvertimeRequest;
use App\Models\Setting;
use App\Support\LiveLocation;
use App\Support\OvertimeLocationEvidence;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Bukti lokasi lembur: titik Live Location selama jam lembur, untuk approver yang menilai pengajuan
 * lembur yang biasanya dibuat beberapa hari sesudahnya.
 */
class OvertimeLocationEvidenceTest extends TestCase
{
    private const OFFICE_LAT = -7.7956;

    private const OFFICE_LNG = 110.3695;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-30 10:00:00');
        (new ReflectionProperty(Setting::class, 'punyaKolomCompany'))->setValue(null, null);
        (new ReflectionProperty(LiveLocation::class, 'tableReady'))->setValue(null, null);

        foreach (['attendance_location_pings', 'schedule_assignments', 'shifts', 'overtime_requests', 'attendances', 'settings', 'employees'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->default(1);
            $table->string('employee_code')->unique();
            $table->string('full_name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('employee');
            $table->timestamps();
        });
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
        Schema::create('attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->time('clock_in')->nullable();
            $table->time('clock_out')->nullable();
            $table->timestamps();
        });
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->default(1);
            $table->string('name');
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->boolean('is_off')->default(false);
            $table->boolean('is_overnight')->default(false);
            $table->timestamps();
        });
        Schema::create('schedule_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id');
            $table->date('date');
            $table->timestamps();
        });
        Schema::create('overtime_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('date');
            $table->string('overtime_type')->default('workday');
            $table->time('planned_start')->nullable();
            $table->time('planned_end')->nullable();
            $table->integer('pre_shift_duration')->default(0);
            $table->integer('post_shift_duration')->default(0);
            $table->integer('total_duration')->default(0);
            $table->text('reason')->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();
        });
        (require database_path('migrations/2026_11_26_120000_create_attendance_location_pings_table.php'))->up();

        DB::table('employees')->insert(['id' => 1, 'employee_code' => 'E1', 'full_name' => 'Budi', 'email' => 'b@example.test', 'password' => 'x']);
        Setting::setValue('office_latitude', (string) self::OFFICE_LAT);
        Setting::setValue('office_longitude', (string) self::OFFICE_LNG);
        Setting::setValue('office_radius_meters', '100');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_workday_overtime_counts_points_from_scheduled_end_to_clock_out(): void
    {
        $this->shift('2026-11-26', '08:00:00', '17:00:00');
        $att = $this->attendance('2026-11-26', '08:00:00', '21:00:00');
        $this->ping($att, '2026-11-26 16:30:00');               // sebelum jam pulang: tidak dihitung
        $this->ping($att, '2026-11-26 17:30:00');
        $this->ping($att, '2026-11-26 19:00:00');
        $this->ping($att, '2026-11-26 20:50:00', 0.01);         // ±1 km dari kantor
        $ot = $this->overtime('2026-11-26', ['post_shift_duration' => 240, 'total_duration' => 240]);

        $ev = OvertimeLocationEvidence::for($ot);

        $this->assertSame(OvertimeLocationEvidence::STATUS_OK, $ev['status']);
        $this->assertSame('17:00', $ev['window_start']);
        $this->assertSame('21:00', $ev['window_end']);
        $this->assertSame('21:00', $ev['clock_out']);
        $this->assertSame(3, $ev['total']);
        $this->assertSame(2, $ev['inside_office']);
        $this->assertSame(1, $ev['outside_office']);
        $this->assertSame('17:30–20:50 · 3 titik · 1 titik di luar radius kantor', $ev['summary']);
        $this->assertCount(3, $ev['points']);
        $this->assertFalse($ev['points'][2]['inside_office']);
    }

    public function test_all_points_inside_the_office(): void
    {
        $this->shift('2026-11-26', '08:00:00', '17:00:00');
        $att = $this->attendance('2026-11-26', '08:00:00', '19:00:00');
        $this->ping($att, '2026-11-26 17:20:00');
        $this->ping($att, '2026-11-26 18:40:00');

        $ev = OvertimeLocationEvidence::for($this->overtime('2026-11-26', ['post_shift_duration' => 120, 'total_duration' => 120]));

        $this->assertSame('17:20–18:40 · 2 titik · semua dalam radius kantor', $ev['summary']);
    }

    public function test_holiday_overtime_uses_the_planned_start(): void
    {
        $att = $this->attendance('2026-11-29', '07:50:00', '14:05:00');
        $this->ping($att, '2026-11-29 07:55:00');               // sebelum jam mulai rencana
        $this->ping($att, '2026-11-29 09:00:00');
        $this->ping($att, '2026-11-29 14:00:00', 0, true);
        $ot = $this->overtime('2026-11-29', ['overtime_type' => 'holiday', 'planned_start' => '08:00:00', 'planned_end' => '14:00:00', 'total_duration' => 360]);

        $ev = OvertimeLocationEvidence::for($ot);

        $this->assertSame('08:00', $ev['window_start']);
        $this->assertSame('14:05', $ev['window_end']);
        $this->assertSame(2, $ev['total']);
        $this->assertSame(1, $ev['mocked']);
        $this->assertStringContainsString('1 titik Fake GPS', $ev['summary']);
    }

    public function test_a_night_shift_overtime_runs_past_midnight(): void
    {
        $this->shift('2026-11-25', '22:00:00', '06:00:00');
        $att = $this->attendance('2026-11-25', '22:00:00', '09:00:00');
        $this->ping($att, '2026-11-26 05:00:00');
        $this->ping($att, '2026-11-26 07:00:00');
        $this->ping($att, '2026-11-26 08:50:00');

        $ev = OvertimeLocationEvidence::for($this->overtime('2026-11-25', ['post_shift_duration' => 180, 'total_duration' => 180]));

        $this->assertSame('06:00', $ev['window_start']);
        $this->assertSame('09:00', $ev['window_end']);
        $this->assertSame(2, $ev['total']);
    }

    public function test_no_attendance_and_no_points_are_reported(): void
    {
        $noAttendance = OvertimeLocationEvidence::for($this->overtime('2026-11-20', ['post_shift_duration' => 60, 'total_duration' => 60]));
        $this->assertSame(OvertimeLocationEvidence::STATUS_NO_ATTENDANCE, $noAttendance['status']);

        $this->shift('2026-11-26', '08:00:00', '17:00:00');
        $this->attendance('2026-11-26', '08:00:00', '19:00:00');
        $noPoints = OvertimeLocationEvidence::for($this->overtime('2026-11-26', ['post_shift_duration' => 120, 'total_duration' => 120]));
        $this->assertSame(OvertimeLocationEvidence::STATUS_NO_POINTS, $noPoints['status']);
        $this->assertStringContainsString('17:00–19:00', $noPoints['summary']);
    }

    public function test_the_card_shows_only_when_useful(): void
    {
        $ok = ['status' => 'ok', 'window_start' => '17:00', 'window_end' => '21:00', 'clock_out' => '21:00', 'mocked' => 0, 'outside_office' => 0,
            'summary' => '17:30–20:50 · 3 titik · semua dalam radius kantor', 'points' => [['lat' => 1, 'lng' => 2, 'time' => '17:30']], 'office' => null];
        $html = view('partials.overtime-location-evidence', ['evidence' => $ok])->render();
        $this->assertStringContainsString('Bukti lokasi lembur', $html);
        $this->assertStringContainsString('semua dalam radius kantor', $html);
        $this->assertStringContainsString('openOvertimeMap(this)', $html);

        // Live Location tidak pernah dipakai: kartu "tidak ada titik" tidak ditampilkan.
        $none = ['status' => 'no_points'] + $ok;
        $this->assertStringNotContainsString('Bukti lokasi lembur', view('partials.overtime-location-evidence', ['evidence' => $none])->render());

        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $this->assertStringContainsString('Bukti lokasi lembur', view('partials.overtime-location-evidence', ['evidence' => $none])->render());
    }

    public function test_approval_screens_include_the_evidence(): void
    {
        foreach ([
            'app/Http/Controllers/Admin/ApprovalController.php',
            'app/Http/Controllers/Employee/ApprovalController.php',
            'app/Http/Controllers/Api/ApprovalController.php',
        ] as $file) {
            $this->assertStringContainsString("setAttribute('location_evidence', OvertimeLocationEvidence::for(", file_get_contents(base_path($file)), $file);
        }
        foreach (['admin/approvals/index', 'employee/approvals/index'] as $view) {
            $source = file_get_contents(resource_path("views/{$view}.blade.php"));
            $this->assertStringContainsString("@include('partials.overtime-location-evidence'", $source, $view);
            $this->assertStringContainsString("@include('partials.overtime-location-map')", $source, $view);
        }
    }

    private function shift(string $date, string $start, string $end): void
    {
        $id = DB::table('shifts')->insertGetId(['name' => 'S', 'start_time' => $start, 'end_time' => $end]);
        DB::table('schedule_assignments')->insert(['employee_id' => 1, 'shift_id' => $id, 'date' => $date]);
    }

    private function attendance(string $date, string $in, ?string $out): int
    {
        return DB::table('attendances')->insertGetId(['employee_id' => 1, 'date' => $date, 'clock_in' => $in, 'clock_out' => $out]);
    }

    private function ping(int $attendanceId, string $at, float $offset = 0, bool $mocked = false): void
    {
        DB::table('attendance_location_pings')->insert([
            'attendance_id' => $attendanceId,
            'employee_id' => 1,
            'latitude' => self::OFFICE_LAT + $offset,
            'longitude' => self::OFFICE_LNG,
            'accuracy_meters' => 10,
            'is_mocked' => $mocked,
            'recorded_at' => $at,
        ]);
    }

    private function overtime(string $date, array $fields): OvertimeRequest
    {
        $id = DB::table('overtime_requests')->insertGetId($fields + ['employee_id' => 1, 'date' => $date, 'reason' => 'Lembur']);

        return OvertimeRequest::findOrFail($id);
    }
}
