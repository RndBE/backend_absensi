<?php

namespace Tests\Feature;

use App\Models\CompanyEvent;
use App\Models\Employee;
use App\Support\CompanyCalendar;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Kalender kantor: isi untuk karyawan (app dan portal) dan pengelolaan acara oleh HR. */
class CompanyCalendarTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('schedule_template_id')->nullable();
            $table->unsignedBigInteger('work_schedule_id')->nullable();
            $table->string('full_name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('employee');
            $table->date('birth_date')->nullable();
            $table->date('join_date')->nullable();
            $table->date('resign_date')->nullable();
            $table->date('last_working_date')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_off')->default(false);
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->timestamps();
        });
        Schema::create('schedule_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('schedule_template_days', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('template_id');
            $table->unsignedTinyInteger('day_of_week');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->timestamps();
        });
        Schema::create('schedule_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('date');
            $table->unsignedBigInteger('shift_id');
            $table->timestamps();
        });
        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->date('date');
            $table->string('name');
            $table->boolean('is_national')->default(true);
            $table->timestamps();
        });
        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('leave_type_id');
            $table->date('start_date');
            $table->date('end_date');
            $table->text('reason')->nullable();
            $table->string('status')->default('approved');
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_30_090000_create_company_events_table.php'))->up();
        (require database_path('migrations/2026_12_30_120000_add_repeat_to_company_events_table.php'))->up();

        DB::table('companies')->insert([['id' => 1, 'name' => 'PT Satu'], ['id' => 2, 'name' => 'PT Dua']]);
        DB::table('departments')->insert(['id' => 1, 'name' => 'RnD']);
        DB::table('shifts')->insert([
            ['id' => 1, 'name' => 'Pagi', 'is_off' => false, 'start_time' => '08:00:00', 'end_time' => '17:00:00'],
            ['id' => 2, 'name' => 'OFF', 'is_off' => true, 'start_time' => null, 'end_time' => null],
            ['id' => 3, 'name' => 'Malam', 'is_off' => false, 'start_time' => '22:00:00', 'end_time' => '06:00:00'],
        ]);
        DB::table('schedule_templates')->insert(['id' => 1, 'name' => '5 Hari Kerja']);
        foreach (range(1, 7) as $day) {
            DB::table('schedule_template_days')->insert(['template_id' => 1, 'day_of_week' => $day, 'shift_id' => $day <= 5 ? 1 : 2]);
        }
        DB::table('leave_types')->insert([
            ['id' => 1, 'name' => 'Cuti Tahunan'],
            ['id' => 2, 'name' => 'Work From Home'],
            ['id' => 3, 'name' => 'Izin Datang Terlambat'],
        ]);
        $this->employee(1, 'Budi');

        Carbon::setTestNow('2026-12-30 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function employee(int $id, string $name, array $attributes = []): void
    {
        DB::table('employees')->insert($attributes + [
            'id' => $id,
            'company_id' => 1,
            'department_id' => 1,
            'schedule_template_id' => 1,
            'full_name' => $name,
            'email' => "emp$id@example.test",
            'password' => 'x',
        ]);
    }

    private function event(array $attributes = []): CompanyEvent
    {
        return CompanyEvent::create($attributes + [
            'company_id' => 1,
            'title' => 'Rapat Kerja',
            'start_date' => '2027-01-12',
            'end_date' => $attributes['start_date'] ?? '2027-01-12',
        ]);
    }

    private function leave(int $employeeId, int $typeId, string $from, string $to, string $status = 'approved'): void
    {
        DB::table('leave_requests')->insert([
            'employee_id' => $employeeId, 'leave_type_id' => $typeId,
            'start_date' => $from, 'end_date' => $to, 'status' => $status, 'reason' => 'alasan rahasia',
        ]);
    }

    /** @return array<string, array<string, mixed>> Hari-hari satu bulan menurut tanggalnya. */
    private function days(string $month): array
    {
        $calendar = CompanyCalendar::month(Employee::findOrFail(1), Carbon::parse("$month-01"));

        return array_column($calendar['days'], null, 'date');
    }

    private function titles(array $day): array
    {
        return array_map(fn (array $item) => $item['type'].': '.$item['title'], $day['items']);
    }

    public function test_the_month_lists_every_date_with_the_own_schedule(): void
    {
        DB::table('holidays')->insert(['company_id' => 1, 'date' => '2027-01-01', 'name' => 'Tahun Baru 2027']);
        DB::table('schedule_assignments')->insert(['employee_id' => 1, 'date' => '2027-01-09', 'shift_id' => 3]);

        $days = $this->days('2027-01');

        $this->assertCount(31, $days);
        $this->assertSame('Jumat, 1 Januari 2027', $days['2027-01-01']['date_label']);
        $this->assertSame(['name' => 'Libur', 'time' => null, 'is_off' => true], $days['2027-01-01']['schedule']);
        $this->assertSame(['name' => 'Pagi', 'time' => '08:00 - 17:00', 'is_off' => false], $days['2027-01-04']['schedule']);
        $this->assertTrue($days['2027-01-03']['schedule']['is_off'], 'Minggu menurut template');
        $this->assertSame('22:00 - 06:00', $days['2027-01-09']['schedule']['time'], 'jadwal khusus mengalahkan template');
    }

    public function test_a_holiday_tells_the_app_which_picture_to_show(): void
    {
        DB::table('holidays')->insert([
            ['company_id' => 1, 'date' => '2027-03-10', 'name' => 'Hari Raya Idul Fitri 1448 Hijriah', 'is_national' => true],
            ['company_id' => 1, 'date' => '2027-03-12', 'name' => 'Cuti Bersama Idul Fitri 1448 Hijriah', 'is_national' => true],
            ['company_id' => 1, 'date' => '2027-03-15', 'name' => 'Libur Kantor', 'is_national' => false],
        ]);

        $days = $this->days('2027-03');
        $picture = fn (string $date) => collect($days[$date]['items'][0])->only('detail', 'theme', 'is_collective_leave')->all();

        $this->assertSame(['detail' => 'Libur nasional', 'theme' => 'eid_al_fitr', 'is_collective_leave' => false], $picture('2027-03-10'));
        $this->assertSame(['detail' => 'Cuti bersama', 'theme' => 'eid_al_fitr', 'is_collective_leave' => true], $picture('2027-03-12'));
        $this->assertSame(['detail' => 'Libur perusahaan', 'theme' => null, 'is_collective_leave' => false], $picture('2027-03-15'));
    }

    public function test_a_shift_on_a_holiday_keeps_both_the_shift_and_the_holiday(): void
    {
        DB::table('holidays')->insert(['company_id' => 1, 'date' => '2027-01-01', 'name' => 'Tahun Baru 2027']);
        DB::table('schedule_assignments')->insert(['employee_id' => 1, 'date' => '2027-01-01', 'shift_id' => 1]);

        $day = $this->days('2027-01')['2027-01-01'];

        $this->assertFalse($day['schedule']['is_off']);
        $this->assertSame(['holiday: Tahun Baru 2027'], $this->titles($day));
    }

    public function test_dates_outside_the_employment_have_no_schedule(): void
    {
        DB::table('employees')->where('id', 1)->update(['join_date' => '2027-01-11', 'last_working_date' => '2027-01-20']);

        $days = $this->days('2027-01');

        $this->assertNull($days['2027-01-08']['schedule']);
        $this->assertNotNull($days['2027-01-11']['schedule']);
        $this->assertNotNull($days['2027-01-20']['schedule']);
        $this->assertNull($days['2027-01-21']['schedule']);
    }

    public function test_only_holidays_and_events_of_the_own_company_are_shown(): void
    {
        DB::table('holidays')->insert([
            ['company_id' => 1, 'date' => '2027-01-15', 'name' => 'Ulang Tahun Perusahaan', 'is_national' => false],
            ['company_id' => 2, 'date' => '2027-01-15', 'name' => 'Libur PT Dua', 'is_national' => false],
        ]);
        $this->event(['start_date' => '2027-01-15']);
        $this->event(['start_date' => '2027-01-15', 'title' => 'Acara PT Dua', 'company_id' => 2]);

        $day = $this->days('2027-01')['2027-01-15'];

        $this->assertSame(['holiday: Ulang Tahun Perusahaan', 'event: Rapat Kerja'], $this->titles($day));
        $this->assertSame('Libur perusahaan', $day['items'][0]['detail']);
    }

    public function test_an_event_over_several_days_appears_on_each_of_them_with_the_right_time(): void
    {
        $this->event([
            'title' => 'Gathering', 'start_date' => '2027-01-30', 'end_date' => '2027-02-01',
            'start_time' => '14:00', 'end_time' => '11:00', 'location' => 'Kaliurang',
        ]);

        $january = $this->days('2027-01');
        $february = $this->days('2027-02');

        $this->assertSame([], $january['2027-01-29']['items']);
        $this->assertSame('Mulai 14:00', $january['2027-01-30']['items'][0]['detail']);
        $this->assertSame('Sepanjang hari', $january['2027-01-31']['items'][0]['detail']);
        $this->assertSame('Sampai 11:00', $february['2027-02-01']['items'][0]['detail']);
        $this->assertSame([], $february['2027-02-02']['items']);
        $this->assertSame('30 Januari - 1 Februari 2027', $february['2027-02-01']['items'][0]['range']);
        $this->assertSame('Kaliurang', $february['2027-02-01']['items'][0]['location']);
    }

    public function test_the_time_and_range_of_an_event_are_readable(): void
    {
        $day = Carbon::parse('2027-01-12');

        $this->assertSame('Sepanjang hari', $this->event()->timeLabelOn($day));
        $this->assertSame('Mulai 09:00', $this->event(['start_time' => '09:00:00'])->timeLabelOn($day));
        $this->assertSame('09:00 - 12:30', $this->event(['start_time' => '09:00:00', 'end_time' => '12:30:00'])->timeLabelOn($day));
        $this->assertSame('5 - 7 Januari 2027', CompanyCalendar::rangeLabel(Carbon::parse('2027-01-05'), Carbon::parse('2027-01-07')));
        $this->assertSame('30 Desember 2026 - 2 Januari 2027', CompanyCalendar::rangeLabel(Carbon::parse('2026-12-30'), Carbon::parse('2027-01-02')));
    }

    public function test_only_own_approved_leave_is_shown_and_it_replaces_the_schedule(): void
    {
        $this->leave(1, 1, '2027-01-05', '2027-01-06');
        $this->leave(1, 2, '2027-01-07', '2027-01-07');
        $this->leave(1, 3, '2027-01-08', '2027-01-08');
        $this->leave(1, 1, '2027-01-12', '2027-01-12', 'pending');

        $days = $this->days('2027-01');

        $this->assertSame(['leave: Cuti Tahunan'], $this->titles($days['2027-01-05']));
        $this->assertSame('5 - 6 Januari 2027', $days['2027-01-06']['items'][0]['range']);
        $this->assertNull($days['2027-01-06']['schedule'], 'cuti sehari penuh');
        $this->assertSame(['wfh: Work From Home'], $this->titles($days['2027-01-07']));
        $this->assertNotNull($days['2027-01-07']['schedule'], 'WFH tetap hari kerja');
        $this->assertNotNull($days['2027-01-08']['schedule'], 'izin terlambat tetap hari kerja');
        $this->assertSame([], $days['2027-01-12']['items'], 'belum disetujui');
        $this->assertStringNotContainsString('alasan rahasia', json_encode($days));
    }

    public function test_own_leave_permission_and_sick_days_are_told_apart(): void
    {
        DB::table('leave_types')->insert([['id' => 4, 'name' => 'Sakit'], ['id' => 5, 'name' => 'Cuti Melahirkan']]);
        $this->leave(1, 1, '2027-01-05', '2027-01-05');
        $this->leave(1, 3, '2027-01-06', '2027-01-06');
        $this->leave(1, 4, '2027-01-07', '2027-01-07');
        $this->leave(1, 5, '2027-01-08', '2027-01-08');

        $days = $this->days('2027-01');
        $kind = fn (string $date) => collect($days[$date]['items'][0])->only('label', 'category', 'theme')->all();

        $this->assertSame(['label' => 'Cuti saya', 'category' => 'cuti', 'theme' => 'leave'], $kind('2027-01-05'));
        $this->assertSame(['label' => 'Izin saya', 'category' => 'izin', 'theme' => 'permission'], $kind('2027-01-06'));
        $this->assertSame(['label' => 'Sakit saya', 'category' => 'sakit', 'theme' => 'sick'], $kind('2027-01-07'));
        $this->assertSame(['label' => 'Cuti saya', 'category' => 'cuti', 'theme' => null], $kind('2027-01-08'));

        // Ikon di rincian, dan warnanya di kisi, rincian, serta keterangan.
        $this->withSession(['employee_id' => 1])->get('/employee/calendar?month=2027-01')
            ->assertOk()
            ->assertSeeInOrder(['beach_access', 'task', 'sick'])
            ->assertSee(['bg-amber-600', 'bg-lime-700', 'bg-sky-500', 'Cuti saya', 'Izin saya', 'Sakit saya']);
    }

    public function test_the_portal_opens_today_and_the_first_date_of_other_months(): void
    {
        $this->event(['start_date' => '2027-02-10', 'end_date' => '2027-02-10']);
        Carbon::setTestNow('2027-01-12 09:00:00');

        foreach (['2027-01' => '2027-01-12', '2027-02' => '2027-02-01'] as $month => $date) {
            $html = $this->withSession(['employee_id' => 1])->get("/employee/calendar?month=$month")->assertOk()->getContent();

            preg_match_all('/data-calendar-day="([^"]+)" aria-pressed="true"/', $html, $pressed);
            $this->assertSame([$date], $pressed[1]);
        }
    }

    public function test_the_portal_grid_slides_in_from_the_side_of_the_month(): void
    {
        $page = 'http://localhost/employee/calendar';

        // Hari ini 30 Desember 2026.
        foreach ([
            ["$page", '2027-01', 'cal-from-next'],
            ["$page?month=2027-03", '2027-01', 'cal-from-previous'],
            ["$page?month=2027-01", '2027-01', null],
            ["$page?month[]=1", '2026-12', null],
            ['http://localhost/employee/dashboard', '2027-01', null],
            ['http:///', '2027-01', null],
            [null, '2027-01', null],
        ] as [$from, $month, $expected]) {
            $html = $this->withSession(['employee_id' => 1])
                ->get("/employee/calendar?month=$month", array_filter(['referer' => $from]))
                ->assertOk()->getContent();

            preg_match('/cal-from-\w+/', $html, $class);
            $this->assertSame($expected, $class[0] ?? null, "dari $from ke $month");
        }
    }

    public function test_saturdays_are_grey_whatever_the_schedule_says(): void
    {
        DB::table('holidays')->insert(['company_id' => 1, 'date' => '2027-01-16', 'name' => 'Libur Contoh']);
        // Tanpa pola kerja, Sabtu tidak ditandai libur.
        DB::table('schedule_template_days')->delete();

        $html = $this->withSession(['employee_id' => 1])->get('/employee/calendar?month=2027-01')->assertOk()->getContent();
        preg_match_all('/data-calendar-day="2027-01-(\d+)".*?(text-(?:gray|red)-\d+)">\d+<\/span>/s', $html, $dates);
        $colours = array_combine($dates[1], $dates[2]);

        $this->assertSame('text-gray-800', $colours['08'], 'Jumat');
        $this->assertSame('text-gray-400', $colours['09'], 'Sabtu');
        $this->assertSame('text-red-600', $colours['10'], 'Minggu');
        $this->assertSame('text-red-600', $colours['16'], 'Sabtu yang libur');
    }

    public function test_leave_permission_and_sick_days_of_colleagues_are_told_apart(): void
    {
        DB::table('leave_types')->insert([['id' => 4, 'name' => 'Sakit'], ['id' => 5, 'name' => 'Izin Keluarga'], ['id' => 6, 'name' => 'Cuti Melahirkan']]);
        foreach ([[2, 'Andi', 4], [3, 'Budiman', 5], [4, 'Citra', 1], [5, 'Dewi', 6]] as [$id, $name, $type]) {
            $this->employee($id, $name);
            $this->leave($id, $type, '2027-01-12', '2027-01-12');
        }

        $this->assertSame(
            ['Citra' => 'cuti', 'Dewi' => 'cuti', 'Budiman' => 'izin', 'Andi' => 'sakit'],
            array_column($this->days('2027-01')['2027-01-12']['items'], 'category', 'title'),
        );

        $this->withSession(['employee_id' => 1])->get('/employee/calendar?month=2027-01')
            ->assertOk()
            ->assertSeeInOrder(['beach_access', 'Cuti rekan', 'Citra', 'Dewi', 'task', 'Izin rekan', 'Budiman', 'sick', 'Sakit rekan', 'Andi'])
            ->assertDontSee(['Cuti Melahirkan', 'Izin Keluarga', 'alasan rahasia']);
    }

    public function test_approved_leave_of_colleagues_is_shown_without_its_exact_type_or_reason(): void
    {
        DB::table('leave_types')->insert(['id' => 4, 'name' => 'Sakit']);
        $this->employee(2, 'Siti');
        $this->employee(3, 'Andi', ['department_id' => null]);
        $this->leave(2, 1, '2027-01-12', '2027-01-13');
        $this->leave(2, 4, '2027-01-13', '2027-01-14');
        $this->leave(3, 4, '2027-01-13', '2027-01-13');

        $days = $this->days('2027-01');

        $this->assertSame(['colleague: Siti'], $this->titles($days['2027-01-12']));
        $this->assertSame(['colleague: Siti', 'colleague: Andi'], $this->titles($days['2027-01-13']), 'cuti dulu, lalu sakit, satu kali per orang');
        $this->assertSame([
            'type' => 'colleague', 'label' => 'Cuti/izin rekan', 'title' => 'Siti', 'detail' => 'RnD',
            'range' => '12 - 13 Januari 2027', 'location' => null, 'description' => null, 'category' => 'cuti',
        ], $days['2027-01-12']['items'][0]);
        $this->assertNotNull($days['2027-01-13']['schedule'], 'jadwal sendiri tidak ikut hilang');

        $json = json_encode($days);
        foreach (['alasan rahasia', 'Sakit', 'Cuti Tahunan'] as $private) {
            $this->assertStringNotContainsString($private, $json);
        }
    }

    public function test_colleagues_who_still_work_or_are_not_colleagues_are_left_out(): void
    {
        $this->employee(2, 'Siti');
        $this->employee(3, 'Sudah Resign', ['is_active' => false]);
        $this->employee(4, 'Karyawan PT Dua', ['company_id' => 2]);
        foreach (['pending', 'rejected', 'cancelled'] as $status) {
            $this->leave(2, 1, '2027-01-12', '2027-01-12', $status);
        }
        $this->leave(2, 2, '2027-01-12', '2027-01-12');
        $this->leave(2, 3, '2027-01-12', '2027-01-12');
        $this->leave(3, 1, '2027-01-12', '2027-01-12');
        $this->leave(4, 1, '2027-01-12', '2027-01-12');

        $this->assertSame([], $this->days('2027-01')['2027-01-12']['items']);
    }

    public function test_birthdays_of_active_colleagues_are_shown_without_the_birth_year(): void
    {
        DB::table('employees')->where('id', 1)->update(['birth_date' => '1990-01-20']);
        $this->employee(2, 'Siti', ['birth_date' => '1995-01-20']);
        $this->employee(3, 'Sudah Resign', ['birth_date' => '1995-01-20', 'is_active' => false]);
        $this->employee(4, 'Karyawan PT Dua', ['birth_date' => '1995-01-20', 'company_id' => 2]);
        $this->employee(5, 'Kabisat', ['birth_date' => '1992-02-29']);

        $january = $this->days('2027-01');

        $this->assertSame(['birthday: Budi', 'birthday: Siti'], $this->titles($january['2027-01-20']));
        $this->assertSame('RnD', $january['2027-01-20']['items'][1]['detail']);
        $this->assertStringNotContainsString('1995', json_encode($january));
        $this->assertSame(['birthday: Kabisat'], $this->titles($this->days('2027-02')['2027-02-28']));
        $this->assertSame(['birthday: Kabisat'], $this->titles($this->days('2028-02')['2028-02-29']));
    }

    public function test_the_calendar_still_opens_before_the_events_table_exists(): void
    {
        Schema::drop('company_events');

        $this->assertCount(31, $this->days('2027-01'));
    }

    public function test_the_api_needs_a_login_and_returns_the_requested_month(): void
    {
        $this->getJson('/api/calendar?month=2027-01')->assertUnauthorized();

        Sanctum::actingAs(Employee::findOrFail(1));

        $this->getJson('/api/calendar?month=2027-02')
            ->assertOk()
            ->assertJsonPath('data.month', '2027-02')
            ->assertJsonPath('data.month_label', 'Februari 2027')
            ->assertJsonPath('data.today', '2026-12-30')
            ->assertJsonCount(28, 'data.days');
    }

    #[DataProvider('invalidMonths')]
    public function test_an_invalid_month_falls_back_to_this_month(string $query): void
    {
        Sanctum::actingAs(Employee::findOrFail(1));

        $this->getJson("/api/calendar$query")->assertOk()->assertJsonPath('data.month', '2026-12');
    }

    public static function invalidMonths(): array
    {
        return [[''], ['?month='], ['?month=2027-13'], ['?month=abc'], ['?month=9999-01'], ['?month[]=2027-01']];
    }

    public function test_the_portal_shows_the_month_and_escapes_what_hr_wrote(): void
    {
        $this->event(['title' => 'Rapat <b>Akbar</b>', 'description' => "Bawa laptop\nPakai batik"]);

        $this->get('/employee/calendar')->assertRedirect();
        $this->withSession(['employee_id' => 1])->get('/employee/calendar?month=2027-01')
            ->assertOk()
            ->assertSee('Januari 2027')
            ->assertSee('Rapat &lt;b&gt;Akbar&lt;/b&gt;', false)
            ->assertDontSee('Rapat <b>Akbar</b>', false)
            ->assertSee('Bawa laptop')
            ->assertSee('month=2026-12', false)
            ->assertSee('month=2027-02', false);

        // Semua tanggal ikut dikirim, tetapi hanya satu lembar dan satu rincian yang tampil.
        $html = $this->get('/employee/calendar?month=2027-01')->getContent();
        foreach (['data-calendar-sheet', 'data-calendar-detail'] as $part) {
            $this->assertSame(31, preg_match_all("/<div $part=\"[^>]*>/", $html));
            $this->assertSame(30, preg_match_all("/<div $part=\"[^>]* hidden\s*>/", $html));
        }
    }

    private function asHr(): static
    {
        $this->employee(9, 'HR', ['role' => 'superadmin']);

        return $this->withSession(['admin_id' => 9]);
    }

    public function test_hr_adds_changes_and_deletes_an_event(): void
    {
        $this->asHr()->post('/admin/company/events', [
            'title' => 'Pelatihan K3', 'start_date' => '2027-01-12', 'start_time' => '09:00', 'end_time' => '12:00', 'location' => 'Aula',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.company.events.index'));

        $event = CompanyEvent::sole();
        $this->assertSame([1, 9, '2027-01-12'], [$event->company_id, $event->created_by, $event->end_date->toDateString()]);

        $this->get('/admin/company/events')->assertOk()->assertSee('Pelatihan K3')->assertSee('09:00 - 12:00');

        $this->put("/admin/company/events/{$event->id}", [
            'event_id' => $event->id, 'title' => 'Pelatihan K3 Lanjutan', 'start_date' => '2027-01-12', 'end_date' => '2027-01-13',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['Pelatihan K3 Lanjutan', '2027-01-13', null], [
            $event->refresh()->title, $event->end_date->toDateString(), $event->start_time,
        ]);

        $this->delete("/admin/company/events/{$event->id}")->assertRedirect();
        $this->assertSame(0, CompanyEvent::count());
    }

    #[DataProvider('invalidEvents')]
    public function test_an_impossible_event_is_refused(array $input, string $field): void
    {
        $this->asHr()->post('/admin/company/events', $input + ['title' => 'Rapat', 'start_date' => '2027-01-12'])
            ->assertSessionHasErrors($field);
        $this->assertSame(0, CompanyEvent::count());
    }

    public static function invalidEvents(): array
    {
        return [
            'tanpa judul' => [['title' => ''], 'title'],
            'selesai sebelum mulai' => [['end_date' => '2027-01-11'], 'end_date'],
            'jam selesai sebelum jam mulai' => [['start_time' => '13:00', 'end_time' => '09:00'], 'end_time'],
            'jam selesai tanpa jam mulai' => [['end_time' => '09:00'], 'start_time'],
            'tanggal tidak ada' => [['start_date' => '2027-02-30'], 'start_date'],
            'pengulangan tidak dikenal' => [['repeat' => 'daily'], 'repeat'],
            'batas ulang sebelum mulai' => [['repeat' => 'weekly', 'repeat_until' => '2027-01-11'], 'repeat_until'],
            'ulangan mingguan lebih dari seminggu' => [['repeat' => 'weekly', 'end_date' => '2027-01-19'], 'end_date'],
            'ulangan bulanan lebih dari 28 hari' => [['repeat' => 'monthly', 'end_date' => '2027-02-09'], 'end_date'],
        ];
    }

    public function test_an_event_over_several_days_may_end_at_an_earlier_hour(): void
    {
        $this->asHr()->post('/admin/company/events', [
            'title' => 'Gathering', 'start_date' => '2027-01-12', 'end_date' => '2027-01-13', 'start_time' => '14:00', 'end_time' => '11:00',
        ])->assertSessionHasNoErrors();

        $this->get('/admin/company/events')->assertOk()->assertSee('14:00 (hari pertama) - 11:00 (hari terakhir)');
    }

    public function test_a_refused_change_reopens_its_own_form_with_the_last_input(): void
    {
        $first = $this->event(['title' => 'Rapat Satu']);
        $this->event(['title' => 'Rapat Dua']);

        $html = $this->asHr()->from('/admin/company/events')->followingRedirects()->put("/admin/company/events/{$first->id}", [
            'event_id' => $first->id, 'title' => 'Judul Baru', 'start_date' => '2027-01-12', 'end_date' => '2027-01-01',
        ])->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'value="Judul Baru"'), 'hanya di form ubah acara itu');
        preg_match_all('/id="edit-(\d+)" data-edit-modal\s+data-open-on-load/', $html, $opened);
        $this->assertSame([(string) $first->id], $opened[1]);
        $this->assertStringContainsString('value="Rapat Dua"', $html);
    }

    public function test_a_refused_new_event_keeps_its_input(): void
    {
        $this->event(['title' => 'Rapat Satu']);

        $html = $this->asHr()->from('/admin/company/events')->followingRedirects()->post('/admin/company/events', [
            'event_id' => '', 'title' => 'Judul Baru', 'start_date' => '2027-01-12', 'end_date' => '2027-01-01',
        ])->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'value="Judul Baru"'));
        $this->assertStringContainsString('value="Rapat Satu"', $html);
        $this->assertDoesNotMatchRegularExpression('/data-edit-modal\s+data-open-on-load/', $html);
    }

    public function test_a_weekly_meeting_appears_every_week_skips_holidays_and_stops_at_its_limit(): void
    {
        DB::table('holidays')->insert(['company_id' => 1, 'date' => '2027-01-18', 'name' => 'Libur Kantor', 'is_national' => false]);
        $this->event([
            'title' => 'Rapat Senin', 'start_date' => '2026-12-07', 'end_date' => '2026-12-07',
            'start_time' => '09:00', 'end_time' => '10:00', 'repeat' => 'weekly', 'repeat_until' => '2027-02-01',
        ]);

        $january = $this->days('2027-01');
        $mondays = array_keys(array_filter($january, fn (array $day) => in_array('event: Rapat Senin', $this->titles($day), true)));

        $this->assertSame(['2027-01-04', '2027-01-11', '2027-01-25'], $mondays, 'Senin libur 18 Januari dilewati');
        $this->assertSame('09:00 - 10:00', $january['2027-01-04']['items'][0]['detail']);
        $this->assertSame('Setiap Senin sampai 1 Februari 2027', $january['2027-01-04']['items'][0]['range']);
        $this->assertContains('event: Rapat Senin', $this->titles($this->days('2027-02')['2027-02-01']));
        $this->assertSame([], $this->days('2027-02')['2027-02-08']['items'], 'sesudah batasnya tidak diulang lagi');
        $this->assertSame([], $this->days('2026-11')['2026-11-30']['items'], 'tidak ada ulangan sebelum tanggal mulai');
    }

    public function test_a_yearly_anniversary_repeats_every_year_even_on_a_holiday(): void
    {
        DB::table('holidays')->insert(['company_id' => 1, 'date' => '2030-03-15', 'name' => 'Libur Nasional']);
        $this->event(['title' => 'Ulang Tahun Kantor', 'start_date' => '2020-03-15', 'end_date' => '2020-03-15', 'repeat' => 'yearly']);
        $this->event(['title' => 'Kabisat', 'start_date' => '2024-02-29', 'end_date' => '2024-02-29', 'repeat' => 'yearly']);

        $this->assertSame(['event: Ulang Tahun Kantor'], $this->titles($this->days('2027-03')['2027-03-15']));
        $this->assertSame('Setiap 15 Maret', $this->days('2027-03')['2027-03-15']['items'][0]['range']);
        $this->assertSame(['holiday: Libur Nasional', 'event: Ulang Tahun Kantor'], $this->titles($this->days('2030-03')['2030-03-15']));
        $this->assertSame(['event: Kabisat'], $this->titles($this->days('2027-02')['2027-02-28']), 'tahun tanpa 29 Februari');
        $this->assertSame(['event: Kabisat'], $this->titles($this->days('2028-02')['2028-02-29']));
    }

    public function test_a_monthly_event_on_the_31st_falls_on_the_last_day_of_shorter_months(): void
    {
        $this->event(['title' => 'Tutup Buku', 'start_date' => '2026-12-31', 'end_date' => '2026-12-31', 'repeat' => 'monthly']);

        $this->assertSame(['event: Tutup Buku'], $this->titles($this->days('2027-01')['2027-01-31']));
        $this->assertSame(['event: Tutup Buku'], $this->titles($this->days('2027-02')['2027-02-28']));
        $this->assertSame(['event: Tutup Buku'], $this->titles($this->days('2027-04')['2027-04-30']));
        $this->assertSame('Setiap tanggal 31', $this->days('2027-04')['2027-04-30']['items'][0]['range']);
    }

    public function test_a_repeating_event_over_several_days_keeps_its_length_and_times_across_months(): void
    {
        $this->event([
            'title' => 'Shift Proyek', 'start_date' => '2026-12-06', 'end_date' => '2026-12-07',
            'start_time' => '20:00', 'end_time' => '06:00', 'repeat' => 'weekly',
        ]);

        $january = $this->days('2027-01');
        $february = $this->days('2027-02');

        $this->assertSame('Mulai 20:00', $january['2027-01-03']['items'][0]['detail']);
        $this->assertSame('Sampai 06:00', $january['2027-01-04']['items'][0]['detail']);
        $this->assertSame([], $january['2027-01-05']['items']);
        $this->assertSame('Mulai 20:00', $january['2027-01-31']['items'][0]['detail']);
        $this->assertSame('Sampai 06:00', $february['2027-02-01']['items'][0]['detail'], 'ulangan yang mulai di bulan sebelumnya');
        $this->assertSame('31 Januari - 1 Februari 2027 · Setiap Minggu', $february['2027-02-01']['items'][0]['range']);
    }

    public function test_hr_creates_a_weekly_meeting_and_sees_its_next_date(): void
    {
        $this->asHr()->post('/admin/company/events', [
            'title' => 'Rapat Mingguan', 'start_date' => '2026-12-07', 'start_time' => '09:00', 'repeat' => 'weekly',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.company.events.index'));

        $event = CompanyEvent::sole();
        $this->assertSame(['weekly', null], [$event->repeat, $event->repeat_until]);

        $this->get('/admin/company/events')->assertOk()
            ->assertSee('Rapat Mingguan')
            ->assertSee('Setiap Senin')
            ->assertSee('Berikutnya Senin, 4 Januari 2027');
        $this->get('/admin/company/events?tampil=lewat')->assertDontSee('Rapat Mingguan');

        $this->put("/admin/company/events/{$event->id}", [
            'event_id' => $event->id, 'title' => 'Rapat Sekali', 'start_date' => '2027-01-12', 'repeat' => '', 'repeat_until' => '2027-03-01',
        ])->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$event->refresh()->repeat, $event->repeat_until], 'batas ulang dibuang bila tidak diulang');
    }

    public function test_a_repeating_event_moves_to_the_past_tab_only_after_its_last_occurrence(): void
    {
        $this->event(['title' => 'Senam Selesai', 'start_date' => '2026-11-06', 'repeat' => 'weekly', 'repeat_until' => '2026-12-25']);
        $this->event(['title' => 'Senam Jumat', 'start_date' => '2026-11-06', 'repeat' => 'weekly']);

        $this->asHr()->get('/admin/company/events')->assertSee('Senam Jumat')->assertDontSee('Senam Selesai');
        $this->get('/admin/company/events?tampil=lewat')->assertSee('Senam Selesai')->assertDontSee('Senam Jumat');
    }

    public function test_past_events_move_to_their_own_tab(): void
    {
        $this->event(['title' => 'Sudah Selesai', 'start_date' => '2026-12-20']);
        $this->event(['title' => 'Masih Berjalan', 'start_date' => '2026-12-28', 'end_date' => '2026-12-30']);

        $this->asHr()->get('/admin/company/events')->assertSee('Masih Berjalan')->assertDontSee('Sudah Selesai');
        $this->get('/admin/company/events?tampil=lewat')->assertSee('Sudah Selesai')->assertDontSee('Masih Berjalan');
    }

    public function test_events_of_another_company_cannot_be_touched(): void
    {
        $other = $this->event(['title' => 'Acara PT Dua', 'company_id' => 2]);

        $this->asHr()->get('/admin/company/events')->assertDontSee('Acara PT Dua');
        $this->put("/admin/company/events/{$other->id}", ['title' => 'Diubah', 'start_date' => '2027-01-12'])->assertForbidden();
        $this->delete("/admin/company/events/{$other->id}")->assertForbidden();
        $this->assertSame('Acara PT Dua', $other->refresh()->title);
    }

    public function test_an_admin_without_the_company_permission_is_refused(): void
    {
        $this->employee(8, 'Manager', ['role' => 'manager']);

        $this->withSession(['admin_id' => 8])->post('/admin/company/events', ['title' => 'Rapat', 'start_date' => '2027-01-12']);

        $this->assertSame(0, CompanyEvent::count());
    }
}
