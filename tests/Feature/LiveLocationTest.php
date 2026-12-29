<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AttendanceController as AdminAttendanceController;
use App\Http\Controllers\Admin\AttendanceSettingController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AttendanceLocationPingController;
use App\Models\Employee;
use App\Models\Setting;
use App\Support\LiveLocation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Live Location: aplikasi mengirim titik lokasi berkala antara clock in dan clock out; HR melihat
 * posisi terakhir dan jejaknya di Realtime Presensi.
 */
class LiveLocationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-26 10:00:00');

        (new ReflectionProperty(Setting::class, 'punyaKolomCompany'))->setValue(null, null);
        (new ReflectionProperty(LiveLocation::class, 'tableReady'))->setValue(null, null);

        Schema::dropIfExists('attendance_location_pings');
        Schema::dropIfExists('schedule_assignments');
        Schema::dropIfExists('overtime_requests');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('shifts');
        Schema::dropIfExists('attendances');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('employees');
        Schema::dropIfExists('departments');

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->default(1);
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->default(1);
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('employee_code')->unique();
            $table->string('full_name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('employee');
            $table->string('position')->nullable();
            $table->string('photo')->nullable();
            $table->integer('job_level')->nullable();
            $table->boolean('is_active')->default(true);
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
            $table->decimal('clock_in_lat', 10, 7)->nullable();
            $table->decimal('clock_in_lng', 10, 7)->nullable();
            $table->decimal('clock_out_lat', 10, 7)->nullable();
            $table->decimal('clock_out_lng', 10, 7)->nullable();
            $table->string('status')->default('present');
            $table->boolean('is_late')->default(false);
            $table->boolean('is_remote')->default(false);
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('title');
            $table->text('message');
            $table->string('type')->nullable();
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestamps();
        });

        (require database_path('migrations/2026_11_26_120000_create_attendance_location_pings_table.php'))->up();

        DB::table('departments')->insert([
            ['id' => 1, 'company_id' => 1, 'name' => 'Lapangan'],
            ['id' => 2, 'company_id' => 1, 'name' => 'Kantor'],
        ]);

        $this->employee(1, 'Budi', 1);
        $this->employee(2, 'Sari', 2);
        // Karyawan perusahaan lain: datanya tidak boleh terlihat HR perusahaan 1.
        $this->employee(3, 'Orang Lain', null, 2);
        $this->employee(9, 'HR Admin', null, 1, 'hr_admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ───────── Pengaturan ─────────

    public function test_live_location_is_off_with_a_10_minute_interval_by_default(): void
    {
        $data = (new AttendanceController())->settings()->getData(true)['data'];

        $this->assertFalse($data['live_location_enabled']);
        $this->assertSame(10, $data['live_location_interval_minutes']);
    }

    public function test_the_app_reads_the_configured_settings(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        Setting::setValue(LiveLocation::KEY_INTERVAL, '15');

        request()->setUserResolver(fn () => Employee::find(1));
        $data = (new AttendanceController())->settings()->getData(true)['data'];

        $this->assertTrue($data['live_location_enabled']);
        $this->assertSame(15, $data['live_location_interval_minutes']);
    }

    public function test_superadmin_and_level_1_are_not_tracked(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $this->employee(20, 'Super Admin', null, 1, 'superadmin');
        $this->employee(21, 'Direktur', null);
        DB::table('employees')->where('id', 21)->update(['job_level' => 1]);
        DB::table('employees')->where('id', 1)->update(['job_level' => 3]);

        foreach ([1 => true, 20 => false, 21 => false] as $id => $tracked) {
            request()->setUserResolver(fn () => Employee::find($id));
            $data = (new AttendanceController())->settings()->getData(true)['data'];
            $this->assertSame($tracked, $data['live_location_enabled'], "karyawan {$id}");
            $this->assertSame($tracked, LiveLocation::tracksEmployee(Employee::find($id)), "karyawan {$id}");
        }

        // Aplikasi lama yang tetap mengirim titik disuruh berhenti, dan titiknya tidak disimpan.
        foreach ([20, 21] as $id) {
            $this->attendance($id, '2026-11-26', '08:00:00');
            $response = $this->sendPoints($id, [$this->point('2026-11-26T02:30:00Z')]);
            $this->assertSame(409, $response->getStatusCode());
            $this->assertFalse($response->getData(true)['tracking']);
        }
        $this->assertSame(0, DB::table('attendance_location_pings')->count());
    }

    public function test_the_interval_stays_within_bounds_even_if_stored_badly(): void
    {
        Setting::setValue(LiveLocation::KEY_INTERVAL, '1');
        $this->assertSame(LiveLocation::MIN_INTERVAL, LiveLocation::intervalMinutes());

        Setting::setValue(LiveLocation::KEY_INTERVAL, '600');
        $this->assertSame(LiveLocation::MAX_INTERVAL, LiveLocation::intervalMinutes());

        Setting::setValue(LiveLocation::KEY_INTERVAL, '');
        $this->assertSame(LiveLocation::DEFAULT_INTERVAL, LiveLocation::intervalMinutes());
    }

    public function test_admin_can_turn_it_on_and_set_the_interval(): void
    {
        $this->updateSettings([LiveLocation::KEY_ENABLED => '1', LiveLocation::KEY_INTERVAL => '15']);

        $this->assertTrue(LiveLocation::enabled());
        $this->assertSame(15, LiveLocation::intervalMinutes());

        // Kotak centang tidak terkirim = dimatikan.
        $this->updateSettings([]);
        $this->assertFalse(LiveLocation::enabled());
    }

    public function test_admin_cannot_set_an_interval_outside_the_limits(): void
    {
        foreach (['4', '61', 'abc', '7.5'] as $value) {
            try {
                $this->updateSettings([LiveLocation::KEY_INTERVAL => $value]);
                $this->fail("Interval {$value} seharusnya ditolak.");
            } catch (ValidationException) {
                $this->assertNull(Setting::getValue(LiveLocation::KEY_INTERVAL));
            }
        }
    }

    // ───────── Kiriman titik dari aplikasi ─────────

    public function test_points_are_saved_to_the_running_attendance(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $attendanceId = $this->attendance(1, '2026-11-26', '08:00:00');

        $response = $this->sendPoints(1, [
            $this->point('2026-11-26T02:30:00Z', accuracy: 8.4), // 09:30 WIB
            $this->point('2026-11-26T02:40:00Z', mocked: true),  // 09:40 WIB
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['tracking']);
        $this->assertSame(2, $response->getData(true)['saved']);

        $rows = DB::table('attendance_location_pings')->orderBy('recorded_at')->get();
        $this->assertCount(2, $rows);
        $this->assertSame($attendanceId, (int) $rows[0]->attendance_id);
        $this->assertSame(1, (int) $rows[0]->employee_id);
        $this->assertSame('2026-11-26 09:30:00', $rows[0]->recorded_at);
        $this->assertEquals(8.4, (float) $rows[0]->accuracy_meters);
        $this->assertFalse((bool) $rows[0]->is_mocked);
        $this->assertTrue((bool) $rows[1]->is_mocked);
    }

    public function test_the_app_is_told_to_stop_when_hr_turned_it_off(): void
    {
        $this->attendance(1, '2026-11-26', '08:00:00');

        $response = $this->sendPoints(1, [$this->point('2026-11-26T02:30:00Z')]);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['tracking']);
        $this->assertSame(0, DB::table('attendance_location_pings')->count());
    }

    public function test_the_app_is_told_to_stop_after_clock_out(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $this->attendance(1, '2026-11-26', '08:00:00', '09:50:00');

        $response = $this->sendPoints(1, [$this->point('2026-11-26T02:55:00Z')]);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['tracking']);
    }

    public function test_the_app_is_told_to_stop_without_clock_in(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');

        $response = $this->sendPoints(1, [$this->point('2026-11-26T02:30:00Z')]);

        $this->assertSame(409, $response->getStatusCode());
    }

    public function test_a_forgotten_clock_out_from_days_ago_is_not_tracked(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $this->attendance(1, '2026-11-24', '08:00:00');

        $response = $this->sendPoints(1, [$this->point('2026-11-26T02:30:00Z')]);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(0, DB::table('attendance_location_pings')->count());
    }

    public function test_an_overnight_shift_from_yesterday_is_still_tracked(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $attendanceId = $this->attendance(1, '2026-11-25', '22:00:00');

        $response = $this->sendPoints(1, [$this->point('2026-11-26T01:00:00Z')]); // 08:00 WIB

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($attendanceId, (int) DB::table('attendance_location_pings')->value('attendance_id'));
    }

    // ───────── Lupa clock out dan lembur ─────────

    public function test_the_reminder_comes_two_hours_after_the_scheduled_end_and_tracking_lasts_16_hours(): void
    {
        $this->scheduleShift(1, '2026-11-26', '08:00:00', '17:00:00');
        $this->scheduleShift(2, '2026-11-25', '22:00:00', '06:00:00');

        $day = $this->attendanceModel($this->attendance(1, '2026-11-26', '08:00:00'));
        $night = $this->attendanceModel($this->attendance(2, '2026-11-25', '22:00:00'));
        $unscheduled = $this->attendanceModel($this->attendance(3, '2026-11-26', '07:30:00'));

        $this->assertSame('2026-11-26 19:00:00', LiveLocation::reminderAt($day)->toDateTimeString());
        $this->assertSame('2026-11-26 08:00:00', LiveLocation::reminderAt($night)->toDateTimeString());
        // Tanpa jadwal: clock in + 12 jam.
        $this->assertSame('2026-11-26 19:30:00', LiveLocation::reminderAt($unscheduled)->toDateTimeString());

        // Batas keras: clock in + 16 jam.
        $this->assertSame('2026-11-27 00:00:00', LiveLocation::sessionDeadline($day)->toDateTimeString());
        $this->assertSame('2026-11-26 14:00:00', LiveLocation::sessionDeadline($night)->toDateTimeString());
        $this->assertSame('2026-11-26 23:30:00', LiveLocation::sessionDeadline($unscheduled)->toDateTimeString());
    }

    public function test_overtime_clock_in_after_the_schedule_falls_back_to_twelve_hours(): void
    {
        $this->scheduleShift(1, '2026-11-26', '08:00:00', '17:00:00');
        $late = $this->attendanceModel($this->attendance(1, '2026-11-26', '20:00:00'));

        $this->assertSame('2026-11-27 08:00:00', LiveLocation::reminderAt($late)->toDateTimeString());
        $this->assertSame('2026-11-27 12:00:00', LiveLocation::sessionDeadline($late)->toDateTimeString());
    }

    public function test_overtime_without_a_request_keeps_tracking_and_reminds_once(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $this->scheduleShift(1, '2026-11-26', '08:00:00', '17:00:00');
        $attendanceId = $this->attendance(1, '2026-11-26', '08:00:00');

        Carbon::setTestNow('2026-11-26 18:55:00');
        $response = $this->sendPoints(1, [$this->point('2026-11-26T11:55:00Z')]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['clock_out_reminder_sent']);

        // Lewat jam pulang + 2 jam: titik tetap disimpan, pengingat dikirim sekali.
        Carbon::setTestNow('2026-11-26 19:05:00');
        $response = $this->sendPoints(1, [$this->point('2026-11-26T12:05:00Z')]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['clock_out_reminder_sent']);

        Carbon::setTestNow('2026-11-26 21:00:00');
        $response = $this->sendPoints(1, [$this->point('2026-11-26T14:00:00Z')]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['clock_out_reminder_sent']);

        $this->assertSame(3, DB::table('attendance_location_pings')->count());
        $reminders = DB::table('notifications')->where('type', LiveLocation::REMINDER_TYPE)->get();
        $this->assertCount(1, $reminders);
        $this->assertSame(1, (int) $reminders[0]->employee_id);
        $this->assertSame($attendanceId, (int) $reminders[0]->reference_id);
    }

    public function test_a_forgotten_clock_out_stops_after_16_hours(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $this->scheduleShift(1, '2026-11-26', '08:00:00', '17:00:00');
        $this->attendance(1, '2026-11-26', '08:00:00');

        Carbon::setTestNow('2026-11-26 23:55:00');
        $this->assertSame(200, $this->sendPoints(1, [$this->point('2026-11-26T16:55:00Z')])->getStatusCode());

        Carbon::setTestNow('2026-11-27 00:05:00');
        $response = $this->sendPoints(1, [$this->point('2026-11-26T17:05:00Z')]);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['tracking']);
        $this->assertSame(1, DB::table('attendance_location_pings')->count());
    }

    public function test_a_night_shift_with_overtime_keeps_sending_after_morning(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $this->scheduleShift(1, '2026-11-25', '22:00:00', '06:00:00');
        $this->attendance(1, '2026-11-25', '22:00:00');

        Carbon::setTestNow('2026-11-26 09:30:00');
        $this->assertSame(200, $this->sendPoints(1, [$this->point('2026-11-26T02:30:00Z')])->getStatusCode());

        Carbon::setTestNow('2026-11-26 14:05:00');
        $this->assertSame(409, $this->sendPoints(1, [$this->point('2026-11-26T07:05:00Z')])->getStatusCode());
    }

    public function test_hr_sees_past_working_hours_while_points_keep_coming(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $this->scheduleShift(1, '2026-11-26', '08:00:00', '17:00:00');
        $budi = $this->attendance(1, '2026-11-26', '08:00:00');
        $this->ping($budi, 1, '2026-11-26 20:55:00', -7.81, 110.37);

        Carbon::setTestNow('2026-11-26 21:00:00');
        $data = $this->asAdmin(9, fn () => (new AdminAttendanceController())->liveLocations(Request::create('/admin/attendance/live-locations')))
            ->getData(true);

        $this->assertSame(LiveLocation::STATUS_OFF_HOURS, $data['employees'][0]['status']);
        $this->assertSame('20:55', $data['employees'][0]['last']['time']);
    }

    public function test_a_request_made_in_advance_moves_the_reminder(): void
    {
        $this->scheduleShift(1, '2026-11-26', '08:00:00', '17:00:00');
        $this->scheduleShift(2, '2026-11-25', '22:00:00', '06:00:00');

        // Hari kerja, masih menunggu persetujuan: lembur 4 jam sesudah 17:00.
        $this->overtime(1, '2026-11-26', 'pending', ['post_shift_duration' => 240, 'total_duration' => 240]);
        // Security shift malam lembur 4 jam sesudah 06:00.
        $this->overtime(2, '2026-11-25', 'approved', ['post_shift_duration' => 240, 'total_duration' => 240]);
        // Hari libur tanpa jadwal: 08:00–21:00.
        $this->overtime(3, '2026-11-26', 'approved', ['overtime_type' => 'holiday', 'planned_start' => '08:00:00', 'planned_end' => '21:00:00', 'total_duration' => 780]);

        $day = $this->attendanceModel($this->attendance(1, '2026-11-26', '08:00:00'));
        $night = $this->attendanceModel($this->attendance(2, '2026-11-25', '22:00:00'));
        $holiday = $this->attendanceModel($this->attendance(3, '2026-11-26', '08:00:00'));

        $this->assertSame('2026-11-26 23:00:00', LiveLocation::reminderAt($day)->toDateTimeString());
        $this->assertSame('2026-11-26 12:00:00', LiveLocation::reminderAt($night)->toDateTimeString());
        $this->assertSame('2026-11-26 23:00:00', LiveLocation::reminderAt($holiday)->toDateTimeString());
    }

    public function test_a_very_long_overtime_request_extends_past_16_hours(): void
    {
        $this->overtime(1, '2026-11-26', 'approved', ['overtime_type' => 'holiday', 'planned_start' => '06:00:00', 'planned_end' => '23:30:00', 'total_duration' => 1050]);
        $att = $this->attendanceModel($this->attendance(1, '2026-11-26', '06:00:00'));

        $this->assertSame('2026-11-27 01:30:00', LiveLocation::reminderAt($att)->toDateTimeString());
        $this->assertSame('2026-11-27 01:30:00', LiveLocation::sessionDeadline($att)->toDateTimeString());
    }

    public function test_holiday_overtime_past_midnight_ends_the_next_day(): void
    {
        $this->overtime(1, '2026-11-26', 'pending', ['overtime_type' => 'holiday', 'planned_start' => '20:00:00', 'planned_end' => '08:00:00', 'total_duration' => 720]);
        $att = $this->attendanceModel($this->attendance(1, '2026-11-26', '20:00:00'));

        $this->assertSame('2026-11-27 10:00:00', LiveLocation::reminderAt($att)->toDateTimeString());
    }

    public function test_rejected_or_pre_shift_overtime_does_not_move_the_reminder(): void
    {
        $this->scheduleShift(1, '2026-11-26', '08:00:00', '17:00:00');
        $this->overtime(1, '2026-11-26', 'rejected', ['post_shift_duration' => 300, 'total_duration' => 300]);
        $this->overtime(1, '2026-11-26', 'approved', ['pre_shift_duration' => 60, 'total_duration' => 60]);
        $att = $this->attendanceModel($this->attendance(1, '2026-11-26', '07:00:00'));

        $this->assertSame('2026-11-26 19:00:00', LiveLocation::reminderAt($att)->toDateTimeString());
    }

    public function test_points_outside_the_work_session_are_skipped(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $this->attendance(1, '2026-11-26', '08:00:00');

        $response = $this->sendPoints(1, [
            $this->point('2026-11-26T00:30:00Z'), // 07:30 WIB, sebelum clock in
            $this->point('2026-11-26T02:30:00Z'), // 09:30 WIB, sah
            $this->point('2026-11-26T04:00:00Z'), // 11:00 WIB, masih di masa depan
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $response->getData(true)['saved']);
        $this->assertSame('2026-11-26 09:30:00', DB::table('attendance_location_pings')->value('recorded_at'));
    }

    public function test_invalid_points_are_rejected(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $this->attendance(1, '2026-11-26', '08:00:00');

        foreach ([
            [],
            [['latitude' => 120, 'longitude' => 110, 'recorded_at' => '2026-11-26T02:30:00Z']],
            [['latitude' => -7.8, 'longitude' => 110.4]],
            [['latitude' => -7.8, 'longitude' => 110.4, 'accuracy' => -1, 'recorded_at' => '2026-11-26T02:30:00Z']],
        ] as $points) {
            try {
                $this->sendPoints(1, $points);
                $this->fail('Titik tidak sah seharusnya ditolak.');
            } catch (ValidationException) {
                $this->assertSame(0, DB::table('attendance_location_pings')->count());
            }
        }
    }

    public function test_the_dashboard_tells_the_app_whether_to_track(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/Api/DashboardController.php'));

        $this->assertStringContainsString('...LiveLocation::appSettings($employee)', $source);
    }

    // ───────── Status untuk HR ─────────

    public function test_status_follows_the_last_point_and_clock_out(): void
    {
        Setting::setValue(LiveLocation::KEY_INTERVAL, '10');
        $now = Carbon::parse('2026-11-26 10:00:00');

        $this->assertSame(LiveLocation::STATUS_NONE, LiveLocation::status(null, false, $now));
        $this->assertSame(LiveLocation::STATUS_LIVE, LiveLocation::status($now->copy()->subMinutes(12), false, $now));
        $this->assertSame(LiveLocation::STATUS_LIVE, LiveLocation::status($now->copy()->subMinutes(20), false, $now));
        $this->assertSame(LiveLocation::STATUS_STALE, LiveLocation::status($now->copy()->subMinutes(21), false, $now));
        $this->assertSame(LiveLocation::STATUS_ENDED, LiveLocation::status($now->copy()->subMinutes(90), true, $now));
    }

    // ───────── Halaman admin ─────────

    public function test_hr_sees_the_last_position_of_each_employee_today(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $budi = $this->attendance(1, '2026-11-26', '08:00:00');
        $sari = $this->attendance(2, '2026-11-26', '08:05:00');
        $other = $this->attendance(3, '2026-11-26', '08:00:00');
        $this->ping($budi, 1, '2026-11-26 09:00:00', -7.80, 110.36);
        $this->ping($budi, 1, '2026-11-26 09:50:00', -7.81, 110.37, mocked: true);
        $this->ping($sari, 2, '2026-11-26 09:10:00', -7.70, 110.40); // lebih dari 2x interval lalu
        $this->ping($other, 3, '2026-11-26 09:55:00', -6.20, 106.80);

        $data = $this->asAdmin(9, fn () => (new AdminAttendanceController())->liveLocations(Request::create('/admin/attendance/live-locations')))
            ->getData(true);

        $this->assertTrue($data['enabled']);
        $byName = collect($data['employees'])->keyBy('name');
        $this->assertSame(['Budi', 'Sari'], $byName->keys()->sort()->values()->all());

        $this->assertSame('live', $byName['Budi']['status']);
        $this->assertSame(2, $byName['Budi']['count']);
        $this->assertSame('09:50', $byName['Budi']['last']['time']);
        $this->assertEquals(-7.81, $byName['Budi']['last']['lat']);
        $this->assertTrue($byName['Budi']['last']['is_mocked']);

        $this->assertSame('stale', $byName['Sari']['status']);
        // Presensi hari ini sudah ada di tabel halaman; detailnya tidak dikirim ulang.
        $this->assertNull($byName['Budi']['detail']);
    }

    public function test_the_map_gets_the_photo_of_each_employee(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        DB::table('employees')->where('id', 1)->update(['photo' => 'photos/budi.jpg']);
        $this->ping($this->attendance(1, '2026-11-26', '08:00:00'), 1, '2026-11-26 09:50:00', -7.81, 110.37);
        $this->ping($this->attendance(2, '2026-11-26', '08:05:00'), 2, '2026-11-26 09:50:00', -7.70, 110.40);

        $data = $this->asAdmin(9, fn () => (new AdminAttendanceController())->liveLocations(Request::create('/admin/attendance/live-locations')))
            ->getData(true);

        $byName = collect($data['employees'])->keyBy('name');
        $this->assertSame(asset('storage/photos/budi.jpg'), $byName['Budi']['photo']);
        // Tanpa foto: peta memakai inisial nama.
        $this->assertNull($byName['Sari']['photo']);
    }

    public function test_hr_still_sees_a_night_shift_after_midnight(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        // Budi: shift malam kemarin, masih mengirim titik pagi ini.
        $night = $this->attendance(1, '2026-11-25', '22:00:00');
        $this->ping($night, 1, '2026-11-25 23:50:00', -7.80, 110.36);
        $this->ping($night, 1, '2026-11-26 09:55:00', -7.81, 110.37);
        // Sari: shift siang kemarin lupa clock out; titiknya berhenti sebelum tengah malam.
        $forgot = $this->attendance(2, '2026-11-25', '08:00:00');
        $this->ping($forgot, 2, '2026-11-25 16:50:00', -7.70, 110.40);

        $data = $this->asAdmin(9, fn () => (new AdminAttendanceController())->liveLocations(Request::create('/admin/attendance/live-locations')))
            ->getData(true);

        $this->assertSame(['Budi'], collect($data['employees'])->pluck('name')->all());
        $this->assertSame($night, $data['employees'][0]['attendance_id']);
        $this->assertSame('live', $data['employees'][0]['status']);
        $this->assertSame(2, $data['employees'][0]['count']);

        // Tidak ada di tabel halaman (hanya hari ini): data panel detail ikut dikirim untuk jejaknya.
        $detail = $data['employees'][0]['detail'];
        $this->assertSame($night, $detail['id']);
        $this->assertSame('2026-11-25', $detail['date']);
        $this->assertSame('Budi', $detail['name']);
        $this->assertSame('22:00:00', $detail['clock_in']);
        $this->assertSame(2, $detail['live_location']['count']);
    }

    public function test_todays_attendance_wins_over_yesterdays_open_one(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $yesterday = $this->attendance(1, '2026-11-25', '22:00:00');
        $this->ping($yesterday, 1, '2026-11-26 00:30:00', -7.80, 110.36);
        $today = $this->attendance(1, '2026-11-26', '08:00:00');
        $this->ping($today, 1, '2026-11-26 09:55:00', -7.81, 110.37);

        $data = $this->asAdmin(9, fn () => (new AdminAttendanceController())->liveLocations(Request::create('/admin/attendance/live-locations')))
            ->getData(true);

        $this->assertSame([$today], collect($data['employees'])->pluck('attendance_id')->all());
    }

    public function test_a_manager_only_sees_their_own_department(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $this->employee(10, 'Manajer Lapangan', 1, 1, 'manager');
        $budi = $this->attendance(1, '2026-11-26', '08:00:00');
        $sari = $this->attendance(2, '2026-11-26', '08:05:00');
        $this->ping($budi, 1, '2026-11-26 09:50:00', -7.81, 110.37);
        $this->ping($sari, 2, '2026-11-26 09:50:00', -7.70, 110.40);

        $data = $this->asAdmin(10, fn () => (new AdminAttendanceController())->liveLocations(Request::create('/admin/attendance/live-locations')))
            ->getData(true);

        $this->assertSame(['Budi'], collect($data['employees'])->pluck('name')->all());

        $this->expectException(ModelNotFoundException::class);
        $this->asAdmin(10, fn () => (new AdminAttendanceController())->locationTrail(Request::create('/'), $sari));
    }

    public function test_hr_sees_the_trail_in_time_order(): void
    {
        $budi = $this->attendance(1, '2026-11-26', '08:00:00', '09:58:00');
        $this->ping($budi, 1, '2026-11-26 09:20:00', -7.82, 110.38);
        $this->ping($budi, 1, '2026-11-26 09:00:00', -7.80, 110.36);

        $data = $this->asAdmin(9, fn () => (new AdminAttendanceController())->locationTrail(Request::create('/'), $budi))
            ->getData(true);

        $this->assertSame('ended', $data['status']);
        $this->assertSame(['09:00', '09:20'], array_column($data['points'], 'time'));
    }

    public function test_hr_cannot_open_another_companys_trail(): void
    {
        $other = $this->attendance(3, '2026-11-26', '08:00:00');

        $this->expectException(ModelNotFoundException::class);
        $this->asAdmin(9, fn () => (new AdminAttendanceController())->locationTrail(Request::create('/'), $other));
    }

    public function test_the_realtime_page_shows_live_location_and_escapes_text(): void
    {
        $view = file_get_contents(resource_path('views/admin/attendance/realtime.blade.php'));

        $this->assertStringContainsString("route('admin.attendance.live-locations')", $view);
        $this->assertStringContainsString("route('admin.attendance.location-trail'", $view);
        $this->assertStringContainsString('esc(att.remote_notes)', $view);
        $this->assertStringContainsString('esc(emp.name)', $view);
        // Penanda shift malam membuka panel dari data yang dikirim peta.
        $this->assertStringContainsString('attendanceData[emp.attendance_id] = emp.detail', $view);
        // Nama, foto, dan inisial masuk HTML penanda dan daftar di samping peta.
        $this->assertStringContainsString('esc(shortName(emp.name))', $view);
        $this->assertStringContainsString('esc(initials(emp.name))', $view);
        $this->assertStringContainsString('esc(emp.photo)', $view);
    }

    public function test_the_realtime_page_renders_its_detail_data(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '1');
        $budi = $this->attendance(1, '2026-11-26', '08:00:00');
        $this->ping($budi, 1, '2026-11-26 09:50:00', -7.81, 110.37);

        // Layout admin asli butuh banyak tabel lain; yang diuji hanya isi halaman.
        $stubDir = storage_path('framework/testing/live-location-views');
        File::ensureDirectoryExists($stubDir.'/admin/layouts');
        File::put($stubDir.'/admin/layouts/app.blade.php', "@yield('content')");
        View::getFinder()->prependLocation($stubDir);
        View::getFinder()->flush();

        $html = $this->asAdmin(9, fn () => (new AdminAttendanceController())->realtime(Request::create('/admin/attendance/realtime')))
            ->render();
        File::deleteDirectory($stubDir);

        $this->assertStringContainsString('"date":"2026-11-26"', $html);
        $this->assertStringContainsString('const TODAY = "2026-11-26"', $html);
        $this->assertStringContainsString('id="liveSearch"', $html);
        $this->assertStringContainsString('id="liveList"', $html);
    }

    public function test_the_realtime_page_has_no_map_while_live_location_is_off(): void
    {
        Setting::setValue(LiveLocation::KEY_ENABLED, '0');

        $stubDir = storage_path('framework/testing/live-location-off-views');
        File::ensureDirectoryExists($stubDir.'/admin/layouts');
        File::put($stubDir.'/admin/layouts/app.blade.php', "@yield('content')");
        View::getFinder()->prependLocation($stubDir);
        View::getFinder()->flush();

        $html = $this->asAdmin(9, fn () => (new AdminAttendanceController())->realtime(Request::create('/admin/attendance/realtime')))
            ->render();
        File::deleteDirectory($stubDir);

        $this->assertStringNotContainsString('id="liveMap"', $html);
        $this->assertStringNotContainsString('id="liveList"', $html);
    }

    // ───────── Pembantu ─────────

    private function employee(int $id, string $name, ?int $departmentId, int $companyId = 1, string $role = 'employee'): void
    {
        DB::table('employees')->insert([
            'id' => $id,
            'company_id' => $companyId,
            'department_id' => $departmentId,
            'employee_code' => 'EMP'.$id,
            'full_name' => $name,
            'email' => "emp{$id}@example.test",
            'password' => 'x',
            'role' => $role,
        ]);
    }

    private function attendance(int $employeeId, string $date, string $clockIn, ?string $clockOut = null): int
    {
        return DB::table('attendances')->insertGetId([
            'employee_id' => $employeeId,
            'date' => $date,
            'clock_in' => $clockIn,
            'clock_out' => $clockOut,
        ]);
    }

    private function overtime(int $employeeId, string $date, string $status, array $fields): void
    {
        if (! Schema::hasTable('overtime_requests')) {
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
                $table->integer('approved_duration')->nullable();
                $table->text('reason')->nullable();
                $table->string('status')->default('pending');
                $table->timestamps();
            });
        }

        DB::table('overtime_requests')->insert($fields + ['employee_id' => $employeeId, 'date' => $date, 'status' => $status, 'reason' => 'Lembur']);
    }

    private function attendanceModel(int $id): \App\Models\Attendance
    {
        return \App\Models\Attendance::with('employee')->findOrFail($id);
    }

    /** Jadwal per tanggal (override), seperti jadwal security. */
    private function scheduleShift(int $employeeId, string $date, string $start, string $end): void
    {
        if (! Schema::hasTable('shifts')) {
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
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        $shiftId = DB::table('shifts')->insertGetId(['name' => "{$start}-{$end}", 'start_time' => $start, 'end_time' => $end]);
        DB::table('schedule_assignments')->insert(['employee_id' => $employeeId, 'shift_id' => $shiftId, 'date' => $date]);
    }

    private function ping(int $attendanceId, int $employeeId, string $recordedAt, float $lat, float $lng, bool $mocked = false): void
    {
        DB::table('attendance_location_pings')->insert([
            'attendance_id' => $attendanceId,
            'employee_id' => $employeeId,
            'latitude' => $lat,
            'longitude' => $lng,
            'accuracy_meters' => 9.5,
            'is_mocked' => $mocked,
            'recorded_at' => $recordedAt,
        ]);
    }

    private function point(string $recordedAt, ?float $accuracy = 9.0, bool $mocked = false): array
    {
        return [
            'latitude' => -7.7956,
            'longitude' => 110.3695,
            'accuracy' => $accuracy,
            'is_mocked' => $mocked,
            'recorded_at' => $recordedAt,
        ];
    }

    private function sendPoints(int $employeeId, array $points)
    {
        $request = Request::create('/api/attendance/location-pings', 'POST', ['points' => $points]);
        $request->setUserResolver(fn () => Employee::findOrFail($employeeId));

        return (new AttendanceLocationPingController())->store($request);
    }

    private function asAdmin(int $adminId, callable $callback)
    {
        session(['admin_id' => $adminId]);

        return $callback();
    }

    private function updateSettings(array $fields)
    {
        $request = Request::create('/admin/attendance-settings', 'PUT', $fields + [
            'office_latitude' => '1.0456',
            'office_longitude' => '104.0305',
            'office_radius_meters' => '100',
        ]);

        return (new AttendanceSettingController())->update($request);
    }
}
