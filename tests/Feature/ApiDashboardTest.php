<?php

namespace Tests\Feature;

use App\Models\Employee;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Isi API dashboard yang dibaca beranda aplikasi. */
class ApiDashboardTest extends TestCase
{
    private const TODAY = '2026-12-29';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY.' 09:00:00');

        foreach (['announcements', 'employee_roles', 'roles', 'holidays', 'schedule_assignments', 'schedule_template_days', 'schedule_templates', 'shifts', 'settings', 'attendances', 'leave_requests', 'leave_types', 'employees', 'departments', 'companies'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('logo')->nullable();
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
            $table->unsignedBigInteger('work_schedule_id')->nullable();
            $table->unsignedBigInteger('schedule_template_id')->nullable();
            $table->unsignedBigInteger('kpi_level_id')->nullable();
            $table->string('full_name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('position')->nullable();
            $table->unsignedTinyInteger('job_level')->nullable();
            $table->string('role')->default('employee');
            $table->string('photo')->nullable();
            $table->date('birth_date')->nullable();
            $table->boolean('is_active')->default(true);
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
            $table->string('status');
            $table->timestamps();
        });
        Schema::create('attendances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('date');
            $table->time('clock_in')->nullable();
            $table->time('clock_out')->nullable();
            $table->string('status')->nullable();
            $table->boolean('is_late')->default(false);
            $table->boolean('is_remote')->default(false);
            $table->timestamps();
        });
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->boolean('is_off')->default(false);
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
            $table->unsignedBigInteger('shift_id');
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
            $table->timestamps();
        });
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('slug');
            $table->timestamps();
        });
        Schema::create('employee_roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('role_id');
            $table->timestamps();
        });

        DB::table('companies')->insert(['id' => 1, 'name' => 'PT Uji']);
        DB::table('departments')->insert(['id' => 1, 'name' => 'RnD']);
        DB::table('shifts')->insert([
            ['id' => 1, 'name' => 'Pagi', 'start_time' => '08:00', 'end_time' => '17:00', 'is_off' => false],
            ['id' => 2, 'name' => 'Libur', 'start_time' => null, 'end_time' => null, 'is_off' => true],
        ]);
        // Template 1: hari ini (Selasa) masuk. Template 2: hari ini libur.
        DB::table('schedule_templates')->insert([['id' => 1, 'name' => '5 Hari Kerja'], ['id' => 2, 'name' => 'Libur Selasa']]);
        DB::table('schedule_template_days')->insert([
            ['template_id' => 1, 'day_of_week' => 2, 'shift_id' => 1],
            ['template_id' => 2, 'day_of_week' => 2, 'shift_id' => 2],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(string $name, ?int $jobLevel = 4, string $role = 'employee', bool $active = true, ?int $template = 1): Employee
    {
        $id = DB::table('employees')->insertGetId([
            'company_id' => 1,
            'department_id' => 1,
            'schedule_template_id' => $template,
            'full_name' => $name,
            'email' => md5($name).'@example.test',
            'password' => 'x',
            'job_level' => $jobLevel,
            'role' => $role,
            'is_active' => $active,
        ]);

        return Employee::findOrFail($id);
    }

    private function leave(Employee $employee, string $type, string $from, string $to): void
    {
        DB::table('leave_requests')->insert([
            'employee_id' => $employee->id,
            'leave_type_id' => DB::table('leave_types')->insertGetId(['name' => $type]),
            'start_date' => $from,
            'end_date' => $to,
            'status' => 'approved',
        ]);
    }

    private function assign(Employee $employee, int $shiftId): void
    {
        DB::table('schedule_assignments')->insert(['employee_id' => $employee->id, 'date' => self::TODAY, 'shift_id' => $shiftId]);
    }

    /** @return array<int, string> */
    private function absentNames(Employee $viewer): array
    {
        return collect($this->dashboard($viewer)['absent_today'])->pluck('full_name')->sort()->values()->all();
    }

    private function dashboard(Employee $employee): array
    {
        Sanctum::actingAs($employee);

        return $this->getJson('/api/dashboard')->assertOk()->json('data');
    }

    public function test_absent_list_leaves_out_system_accounts_and_the_board(): void
    {
        $viewer = $this->employee('Ani');
        // Tanggal disimpan beserta jamnya di sqlite, sama seperti yang ditulis model Attendance.
        DB::table('attendances')->insert(['employee_id' => $viewer->id, 'date' => Carbon::today(), 'clock_in' => '07:50:00']);

        $this->employee('Komisaris', 1, 'admin');
        $this->employee('Direktur', 1);
        $this->employee('Superadmin', null, 'superadmin');
        $this->employee(Employee::APPLE_DEMO_NAME);
        $this->employee('Sudah Keluar', active: false);
        // Superadmin yang ditandai lewat tabel role tambahan, bukan kolom `role`.
        $extra = $this->employee('Admin Sistem');
        DB::table('employee_roles')->insert([
            'employee_id' => $extra->id,
            'role_id' => DB::table('roles')->insertGetId(['slug' => 'superadmin']),
        ]);

        $this->employee('Manajer', 2, 'manager');
        $this->employee('Staf');
        $this->employee('Tanpa Level', null);

        $absent = $this->dashboard($viewer)['absent_today'];

        $this->assertEqualsCanonicalizing(['Manajer', 'Staf', 'Tanpa Level'], array_column($absent, 'full_name'));
        $this->assertSame(['id', 'full_name', 'photo', 'department_id', 'department'], array_keys($absent[0]));
    }

    public function test_absent_list_keeps_people_on_leave_but_leaves_out_people_who_are_off(): void
    {
        $viewer = $this->employee('Penonton', template: null);

        // Libur menurut jadwal, termasuk yang cutinya melewati hari liburnya.
        $this->employee('Off Mingguan', template: 2);
        $this->assign($this->employee('Tukar Libur'), 2);
        $this->leave($this->employee('Cuti Saat Off', template: 2), 'Cuti Tahunan', '2026-12-28', '2026-12-31');

        // Seharusnya masuk hari ini, tetapi tidak datang seharian.
        $this->leave($this->employee('Cuti'), 'Cuti Tahunan', '2026-12-28', '2026-12-31');
        $this->leave($this->employee('Izin'), 'Izin Keperluan Pribadi', self::TODAY, self::TODAY);
        $this->leave($this->employee('Sakit'), 'Sakit', self::TODAY, self::TODAY);

        // Belum clock-in.
        $this->employee('Staf');
        $this->leave($this->employee('WFH'), 'Work From Home', self::TODAY, self::TODAY);
        $this->leave($this->employee('Izin Terlambat'), 'Izin Datang Terlambat', self::TODAY, self::TODAY);
        $this->assign($this->employee('Security', template: null), 1);

        $this->assertSame(['Cuti', 'Izin', 'Izin Terlambat', 'Sakit', 'Security', 'Staf', 'WFH'], $this->absentNames($viewer));

        // Tanggal merah: tinggal yang punya jadwal khusus hari itu.
        DB::table('holidays')->insert(['company_id' => 1, 'date' => self::TODAY, 'name' => 'Cuti Bersama']);

        $this->assertSame(['Security'], $this->absentNames($viewer));
    }

    public function test_absent_list_is_not_cut_off_when_most_people_have_not_clocked_in(): void
    {
        $viewer = $this->employee('Penonton', template: null);
        foreach (range(1, 25) as $number) {
            $this->employee("Staf {$number}");
        }
        $this->leave($this->employee('Cuti'), 'Cuti Tahunan', self::TODAY, self::TODAY);

        $names = $this->absentNames($viewer);

        $this->assertCount(26, $names);
        $this->assertContains('Cuti', $names);
    }

    public function test_today_leave_is_sent_only_for_full_day_leave(): void
    {
        $cuti = $this->employee('Cuti');
        $this->leave($cuti, 'Cuti Tahunan', '2026-12-28', '2026-12-31');
        $wfh = $this->employee('Rumah');
        $this->leave($wfh, 'Work From Home', self::TODAY, self::TODAY);

        $this->assertSame(
            ['name' => 'Cuti Tahunan', 'end_date' => '2026-12-31'],
            $this->dashboard($cuti)['today_leave'],
        );
        $this->assertNull($this->dashboard($wfh)['today_leave']);
    }
}
