<?php

namespace Tests\Feature;

use App\Models\BudgetRequest;
use App\Models\Employee;
use App\Models\LeaveRequest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

/**
 * Monitor Approval di app mobile (superadmin): semua jenis pengajuan dalam satu daftar, terbaru di
 * atas, dengan jumlah query yang tidak bertambah mengikuti jumlah pengajuan.
 */
class ApiApprovalMonitorTest extends AssignmentLetterTestCase
{
    private const LEADER = 10;

    private const MANAGER = 11;

    private const SUPERADMIN = 14;

    protected function setUp(): void
    {
        parent::setUp();

        // Skema dasar belum memuat penanda chain Cuti Tahunan.
        Schema::table('leave_requests', fn (Blueprint $table) => $table->string('approval_type')->nullable());

        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        DB::table('leave_types')->insert([['id' => 1, 'name' => 'Cuti Tahunan'], ['id' => 5, 'name' => 'Sakit']]);

        $person = fn (int $id, string $name, string $role = 'employee') => [
            'id' => $id, 'company_id' => 1, 'department_id' => 1, 'full_name' => $name,
            'position' => 'Staff', 'job_level' => 3, 'employment_status' => 'permanent',
            'role' => $role, 'is_active' => true, 'employee_code' => sprintf('%03d/X/I/2024', $id),
        ];
        DB::table('employees')->insert([
            $person(self::LEADER, 'Leader Software'),
            $person(self::MANAGER, 'Manager Software'),
            $person(self::SUPERADMIN, 'Admin Sistem', 'superadmin'),
        ]);

        $step = fn (string $type, int $order, int $approver, int $employee = self::PERMANENT) => [
            'employee_id' => $employee, 'request_type' => $type, 'step_order' => $order, 'approver_id' => $approver,
        ];
        DB::table('employee_approvers')->insert([
            $step('leave', 1, self::LEADER),
            $step('leave', 2, self::MANAGER),
            $step('leave_annual', 1, self::LEADER),
            $step('leave_annual', 2, self::ADMIN),
            $step('leave_annual', 3, self::DIRECTOR),
            $step('budget', 1, self::MANAGER),
            $step('leave', 1, self::DIRECTOR, self::CONTRACT),
        ]);
    }

    private function leave(string $createdAt, array $extra = []): int
    {
        return DB::table('leave_requests')->insertGetId(array_merge([
            'employee_id' => self::PERMANENT, 'leave_type_id' => 1, 'start_date' => '2026-01-01',
            'end_date' => '2026-01-01', 'total_days' => 1, 'reason' => 'Keperluan keluarga',
            'status' => 'pending', 'current_step' => 1, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ], $extra));
    }

    private function budget(string $createdAt, array $extra = []): int
    {
        return DB::table('budget_requests')->insertGetId(array_merge([
            'employee_id' => self::PERMANENT, 'type' => 'budget', 'title' => 'Beli kabel', 'total_amount' => 50000,
            'status' => 'pending', 'current_step' => 1, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ], $extra));
    }

    private function monitor(array $query = []): array
    {
        Sanctum::actingAs(Employee::findOrFail(self::SUPERADMIN));

        return $this->getJson('/api/approvals/monitor?'.http_build_query($query))->assertOk()->json('data');
    }

    public function test_the_newest_request_comes_first_across_types_months_and_years(): void
    {
        $this->leave('2026-06-30 15:48:00');
        $this->budget('2025-12-31 09:00:00');
        $this->leave('2026-11-02 08:00:00');
        $this->budget('2026-11-18 13:28:00');
        $this->budget('2026-01-05 10:00:00');

        $this->assertSame([
            '18/11/2026 13:28',
            '02/11/2026 08:00',
            '30/06/2026 15:48',
            '05/01/2026 10:00',
            '31/12/2025 09:00',
        ], array_column($this->monitor(), 'created_at'));
    }

    public function test_requests_from_the_same_minute_are_ordered_by_the_second(): void
    {
        $first = $this->leave('2026-11-18 13:28:05');
        $last = $this->budget('2026-11-18 13:28:50');
        $middle = $this->leave('2026-11-18 13:28:30');

        $this->assertSame([$last, $middle, $first], array_column($this->monitor(), 'id'));
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_requests(): void
    {
        $count = function (): int {
            Sanctum::actingAs(Employee::findOrFail(self::SUPERADMIN));
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/approvals/monitor')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $add = function (int $day): void {
            foreach ([self::PERMANENT, self::CONTRACT] as $employee) {
                $date = sprintf('2026-10-%02d 08:00:00', $day);
                $this->log($this->leave($date, ['employee_id' => $employee, 'status' => 'in_review', 'current_step' => 2]));
                $this->log($this->budget($date, ['employee_id' => $employee]), BudgetRequest::class);
            }
        };

        $add(1);
        $few = $count();
        foreach (range(2, 25) as $day) {
            $add($day);
        }

        $this->assertCount(100, $this->monitor());
        $this->assertSame($few, $count());
    }

    private function log(int $id, string $model = LeaveRequest::class): void
    {
        DB::table('approval_logs')->insert([
            'approvable_type' => $model, 'approvable_id' => $id, 'approver_id' => self::LEADER,
            'action' => 'approved', 'step_order' => 1, 'notes' => 'Oke',
            'created_at' => '2026-10-02 09:15:00', 'updated_at' => '2026-10-02 09:15:00',
        ]);
    }

    public function test_every_request_keeps_the_chain_of_its_own_employee_and_type(): void
    {
        $regular = $this->leave('2026-10-05 08:00:00', ['status' => 'in_review', 'current_step' => 2]);
        $this->log($regular);
        $this->leave('2026-10-04 08:00:00', ['approval_type' => 'leave_annual']);
        $this->budget('2026-10-03 08:00:00');
        $this->leave('2026-10-02 08:00:00', ['employee_id' => self::CONTRACT]);

        $rows = $this->monitor();

        $this->assertSame([
            ['Leader Software', 'Manager Software'],
            ['Leader Software', 'Admin HRD', 'Sofyan Ariyanto'],
            ['Manager Software'],
            ['Sofyan Ariyanto'],
        ], array_map(fn (array $row) => array_column($row['chain'], 'approver_name'), $rows));
        $this->assertSame([2, 3, 1, 1], array_column($rows, 'total_steps'));
        $this->assertSame(
            ['step' => 1, 'approver_name' => 'Leader Software', 'action' => 'approved', 'notes' => 'Oke', 'acted_at' => '02/10/2026 09:15'],
            $rows[0]['chain'][0],
        );
        $this->assertSame('waiting', $rows[0]['chain'][1]['action']);
    }

    public function test_a_request_without_a_chain_or_with_a_removed_approver_is_still_listed(): void
    {
        DB::table('employee_approvers')->insert([
            'employee_id' => self::CONTRACT, 'request_type' => 'budget', 'step_order' => 1, 'approver_id' => 999,
        ]);
        $this->budget('2026-10-03 08:00:00', ['employee_id' => self::CONTRACT]);
        $this->budget('2026-10-02 08:00:00', ['employee_id' => self::OUTSOURCING]);

        foreach ($this->monitor() as $row) {
            $this->assertSame(1, $row['total_steps']);
            $this->assertSame(['-'], array_column($row['chain'], 'approver_name'));
            $this->assertSame(['waiting'], array_column($row['chain'], 'action'));
        }
    }

    public function test_leave_shows_which_kind_of_leave_it_is(): void
    {
        $this->leave('2026-10-05 08:00:00');
        $this->leave('2026-10-04 08:00:00', ['leave_type_id' => 5]);
        // Jenis cutinya sudah dihapus.
        $this->leave('2026-10-03 08:00:00', ['leave_type_id' => 99]);
        $this->budget('2026-10-02 08:00:00');

        $rows = $this->monitor();

        $this->assertSame(['Cuti Tahunan', 'Sakit', 'Cuti', 'Anggaran'], array_column($rows, 'type_label'));
        $this->assertSame(['leave', 'leave', 'leave', 'budget'], array_column($rows, 'type'));
    }

    public function test_filters_still_apply(): void
    {
        $old = $this->leave('2026-05-31 23:59:00', ['status' => 'approved']);
        $june = $this->leave('2026-06-15 08:00:00', ['status' => 'rejected']);
        $active = $this->budget('2026-07-01 00:00:00');

        $this->assertSame([$active], array_column($this->monitor(['status' => 'active']), 'id'));
        $this->assertSame([$old], array_column($this->monitor(['status' => 'approved']), 'id'));
        $this->assertSame([$june, $old], array_column($this->monitor(['type' => 'leave']), 'id'));
        $this->assertSame([$june], array_column($this->monitor(['date_from' => '2026-06-01', 'date_to' => '2026-06-30']), 'id'));
    }

    public function test_only_a_superadmin_may_open_it(): void
    {
        Sanctum::actingAs(Employee::findOrFail(self::MANAGER));

        $this->getJson('/api/approvals/monitor')->assertForbidden();
    }
}
