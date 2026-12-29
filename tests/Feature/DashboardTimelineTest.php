<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Support\DashboardTimeline;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Timeline kantor di portal dan app: WFH tampil terpisah dari izin/cuti/sakit. */
class DashboardTimelineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['announcements', 'leave_requests', 'leave_types', 'employees', 'departments', 'companies'] as $table) {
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
            $table->string('full_name');
            $table->string('email')->unique();
            $table->string('password');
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
            $table->text('reason')->nullable();
            $table->string('status');
            $table->timestamps();
        });

        DB::table('companies')->insert(['id' => 1, 'name' => 'PT Uji']);
        DB::table('departments')->insert(['id' => 1, 'name' => 'RnD']);
        DB::table('leave_types')->insert([
            ['id' => 1, 'name' => 'Sakit'],
            ['id' => 2, 'name' => 'Work From Home'],
            ['id' => 3, 'name' => 'Izin Datang Terlambat'],
        ]);
        foreach ([1 => 'Ani', 2 => 'Budi', 3 => 'Citra', 4 => 'Dodi'] as $id => $name) {
            DB::table('employees')->insert([
                'id' => $id,
                'company_id' => 1,
                'department_id' => 1,
                'full_name' => $name,
                'email' => "karyawan{$id}@example.test",
                'password' => 'x',
                'is_active' => $id !== 4,
            ]);
        }
    }

    private function leave(int $employeeId, int $typeId, string $from, ?string $to = null): void
    {
        DB::table('leave_requests')->insert([
            'employee_id' => $employeeId,
            'leave_type_id' => $typeId,
            'start_date' => $from,
            'end_date' => $to ?? $from,
            'reason' => 'alasan pribadi',
            'status' => 'approved',
        ]);
    }

    private function timeline(): array
    {
        return DashboardTimeline::for(Employee::findOrFail(1), Carbon::parse('2026-12-29'));
    }

    public function test_wfh_is_its_own_entry_after_the_leave_of_the_same_date(): void
    {
        $this->leave(1, 1, '2026-12-28');
        $this->leave(3, 2, '2026-12-28', '2026-12-30');
        $this->leave(2, 2, '2026-12-28');
        $this->leave(2, 3, '2026-12-27');
        $this->leave(4, 2, '2026-12-26');

        $entries = collect($this->timeline()['entries'])
            ->map(fn (array $entry) => [
                $entry['type'],
                $entry['date'],
                array_map(fn (array $person) => [$person['name'], $person['detail']], $entry['people']),
            ])
            ->all();

        // Tanggal 30 belum tiba, izin datang terlambat tidak ditampilkan, dan Dodi sudah nonaktif.
        $this->assertSame([
            ['wfh', '2026-12-29', [['Citra', null]]],
            ['leave', '2026-12-28', [['Ani', 'Sakit']]],
            ['wfh', '2026-12-28', [['Budi', null], ['Citra', null]]],
        ], $entries);
    }

    public function test_portal_shows_wfh_in_a_separate_card(): void
    {
        $this->leave(1, 1, '2026-12-28');
        $this->leave(2, 2, '2026-12-28');

        $html = view('employee.partials.timeline', ['timeline' => $this->timeline()])->render();
        $cards = array_map(
            fn (string $card) => preg_replace('/\s+/', ' ', strip_tags('<article'.$card)),
            array_slice(explode('<article', $html), 1),
        );

        $this->assertCount(2, $cards);
        $this->assertStringContainsString('izin / cuti / sakit : Ani (RnD) - Sakit', $cards[0]);
        $this->assertStringNotContainsString('Budi', $cards[0]);
        $this->assertStringContainsString('Bekerja dari Rumah', $cards[1]);
        $this->assertStringContainsString('bekerja dari rumah (WFH) : Budi (RnD)', $cards[1]);
        $this->assertStringNotContainsString('Budi (RnD) -', $cards[1]);
        $this->assertStringNotContainsString('alasan pribadi', $html);
    }
}
