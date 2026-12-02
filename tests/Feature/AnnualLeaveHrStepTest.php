<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ApprovalController as AdminApprovalController;
use App\Http\Controllers\Api\ApprovalController;
use App\Http\Controllers\Api\LeaveController;
use App\Models\Employee;
use App\Models\EmployeeApprover;
use App\Models\LeaveRequest;
use App\Support\LeaveApprovalChain;
use App\Support\PendingApprovalCounter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Cuti Tahunan punya chain sendiri (leave_annual): atasan -> HR -> direktur, terisi otomatis dari
 * chain Izin ('leave'). Jenis cuti lain dan pengajuan lama tetap memakai chain 'leave'.
 *
 * Pemeran: 1 Rasyid (staf), 2 Rhomadoni (L3), 3 Subarkah (L2), 4 Avissa (HR), 5 Sofyan (direktur, L1).
 */
class AnnualLeaveHrStepTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['approval_logs', 'notifications', 'request_attachments', 'employee_approvers', 'leave_balances',
            'leave_requests', 'leave_types', 'settings', 'companies', 'employees'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        DB::table('companies')->insert(['id' => 1, 'name' => 'Beacon', 'created_at' => now(), 'updated_at' => now()]);

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->default(1);
            $table->string('full_name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('employee');
            $table->string('position')->nullable();
            $table->integer('job_level')->nullable();
            $table->string('employment_status')->default('permanent');
            $table->boolean('is_active')->default(true);
            $table->string('fcm_token')->nullable();
            $table->string('phone')->nullable();
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('key');
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('max_days')->default(12);
            $table->timestamps();
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('leave_type_id');
            $table->unsignedBigInteger('delegate_to')->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->decimal('total_days', 4, 1)->default(1);
            $table->text('reason');
            $table->string('status')->default('pending');
            $table->integer('current_step')->nullable();
            $table->string('approval_type', 20)->nullable();
            $table->timestamps();
        });

        Schema::create('leave_balances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('leave_type_id');
            $table->integer('year');
            $table->integer('total_days')->default(12);
            $table->integer('used_days')->default(0);
            $table->integer('remaining_days')->default(12);
            $table->timestamps();
        });

        Schema::create('request_attachments', function (Blueprint $table) {
            $table->id();
            $table->string('attachable_type');
            $table->unsignedBigInteger('attachable_id');
            $table->string('file_path');
            $table->string('file_name');
            $table->integer('file_size')->default(0);
            $table->timestamps();
        });

        Schema::create('employee_approvers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('request_type');
            $table->integer('step_order');
            $table->unsignedBigInteger('approver_id');
            $table->boolean('is_custom')->default(false);
            $table->timestamps();
        });

        Schema::create('approval_logs', function (Blueprint $table) {
            $table->id();
            $table->string('approvable_type');
            $table->unsignedBigInteger('approvable_id');
            $table->unsignedBigInteger('approver_id');
            $table->unsignedBigInteger('acted_by_id')->nullable();
            $table->string('action');
            $table->integer('step_order')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('title');
            $table->text('message');
            $table->string('type')->default('info');
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestamps();
        });

        $people = [
            [1, 'Rasyid', 'employee', 4],
            [2, 'Rhomadoni', 'employee', 3],
            [3, 'Subarkah', 'manager', 2],
            [4, 'Avissa Nova', 'employee', 3],
            [5, 'Sofyan Ariyanto', 'manager', 1],
        ];
        foreach ($people as [$id, $name, $role, $level]) {
            DB::table('employees')->insert([
                'id' => $id, 'full_name' => $name, 'email' => "p{$id}@example.test", 'password' => 'secret',
                'role' => $role, 'job_level' => $level, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach ([[1, 'Cuti Tahunan'], [2, 'Sakit']] as [$id, $name]) {
            DB::table('leave_types')->insert(['id' => $id, 'name' => $name, 'max_days' => 12, 'created_at' => now(), 'updated_at' => now()]);
        }

        DB::table('leave_balances')->insert([
            'employee_id' => 1, 'leave_type_id' => 1, 'year' => now()->year,
            'total_days' => 12, 'used_days' => 0, 'remaining_days' => 12,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function enableHr(int $hrId = 4, ?string $startDate = null): void
    {
        foreach ([
            LeaveApprovalChain::KEY_ENABLED => '1',
            LeaveApprovalChain::KEY_HR_APPROVER => (string) $hrId,
            LeaveApprovalChain::KEY_START_DATE => (string) $startDate,
        ] as $key => $value) {
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $value, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function chain(int $employeeId, string $type): array
    {
        return EmployeeApprover::where('employee_id', $employeeId)->where('request_type', $type)
            ->orderBy('step_order')->pluck('approver_id')->map(fn ($id) => (int) $id)->all();
    }

    private function approveAs(int $approverId, int $leaveId)
    {
        $request = Request::create("/api/approvals/leave/{$leaveId}/approve", 'POST');
        $request->setUserResolver(fn () => Employee::findOrFail($approverId));

        return app(ApprovalController::class)->approve($request, 'leave', $leaveId);
    }

    private function leaveRequest(array $overrides = []): int
    {
        return DB::table('leave_requests')->insertGetId($overrides + [
            'employee_id' => 1, 'leave_type_id' => 1, 'start_date' => '2026-12-10', 'end_date' => '2026-12-10',
            'total_days' => 1, 'reason' => 'Acara keluarga', 'status' => 'pending', 'current_step' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_derive_puts_hr_before_the_director_or_at_the_end(): void
    {
        $this->assertSame([4, 5], LeaveApprovalChain::derive([5], 1, 4));
        $this->assertSame([2, 3, 4, 5], LeaveApprovalChain::derive([2, 3, 5], 1, 4));
        $this->assertSame([2, 3, 4], LeaveApprovalChain::derive([2, 3], 1, 4));
        $this->assertSame([2, 4, 5], LeaveApprovalChain::derive([2, 4, 5], 1, 4), 'HR sudah ada di chain: tidak digandakan');
        $this->assertSame([5], LeaveApprovalChain::derive([5], 4, 4), 'pemohon adalah HR: langkah HR dilewati');
        $this->assertSame([], LeaveApprovalChain::derive([], 1, 4));
    }

    public function test_saving_the_izin_chain_builds_the_cuti_chain_automatically(): void
    {
        $this->enableHr();

        EmployeeApprover::saveChain(1, 'leave', [2, 3]);
        $this->assertSame([2, 3, 4], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));

        EmployeeApprover::saveChain(1, 'leave', [5]);
        $this->assertSame([4, 5], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));
        $this->assertSame([5], $this->chain(1, 'leave'), 'chain Izin tidak ikut berubah');
        $this->assertFalse(LeaveApprovalChain::isCustom(1));
    }

    public function test_nothing_is_built_while_the_hr_rule_is_off(): void
    {
        EmployeeApprover::saveChain(1, 'leave', [2, 3]);

        $this->assertSame([], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));
        $this->assertSame('leave', LeaveApprovalChain::typeForNew(1, \App\Models\LeaveType::find(1)));
    }

    public function test_a_deactivated_hr_approver_switches_the_rule_off(): void
    {
        $this->enableHr();
        DB::table('employees')->where('id', 4)->update(['is_active' => false]);

        EmployeeApprover::saveChain(1, 'leave', [2, 3]);

        $this->assertFalse(LeaveApprovalChain::enabled());
        $this->assertSame([], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));
    }

    public function test_interns_have_no_cuti_tahunan_chain_but_keep_their_izin_chain(): void
    {
        DB::table('employees')->where('id', 1)->update(['employment_status' => 'intern']);
        $this->enableHr();

        EmployeeApprover::saveChain(1, 'leave', [3]);

        $this->assertSame([3], $this->chain(1, 'leave'), 'Izin/Sakit/WFH magang tetap ke atasannya');
        $this->assertSame([], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));
        $this->assertSame('leave', LeaveApprovalChain::typeForNew(1, \App\Models\LeaveType::find(1)));
    }

    public function test_sync_all_removes_an_existing_cuti_chain_of_an_intern(): void
    {
        EmployeeApprover::saveChain(1, 'leave', [3]);
        $this->enableHr();
        LeaveApprovalChain::syncAll();
        $this->assertSame([3, 4], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));

        DB::table('employees')->where('id', 1)->update(['employment_status' => 'intern']);
        LeaveApprovalChain::syncAll();

        $this->assertSame([], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));
        $this->assertSame([3], $this->chain(1, 'leave'));
    }

    public function test_changing_employment_status_adds_or_drops_the_cuti_chain(): void
    {
        $this->enableHr();
        EmployeeApprover::saveChain(1, 'leave', [3]);
        $this->assertSame([3, 4], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));

        Employee::findOrFail(1)->update(['employment_status' => 'intern']);
        $this->assertSame([], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));

        Employee::findOrFail(1)->update(['employment_status' => 'contract']);
        $this->assertSame([3, 4], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));
    }

    public function test_a_hand_made_cuti_chain_is_kept_until_it_is_cleared(): void
    {
        $this->enableHr();
        EmployeeApprover::saveChain(1, 'leave', [2, 3]);

        // Form karyawan mengirim ulang chain Cuti apa adanya: bukan perubahan manual.
        EmployeeApprover::saveChain(1, LeaveApprovalChain::TYPE_ANNUAL, [2, 3, 4]);
        $this->assertFalse(LeaveApprovalChain::isCustom(1));

        EmployeeApprover::saveChain(1, LeaveApprovalChain::TYPE_ANNUAL, [2, 4, 3]);
        $this->assertTrue(LeaveApprovalChain::isCustom(1));

        // Mengubah chain Izin tidak menimpa susunan tangan.
        EmployeeApprover::saveChain(1, 'leave', [3]);
        $this->assertSame([2, 4, 3], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));

        // Dikosongkan = kembali otomatis dari chain Izin yang baru.
        EmployeeApprover::saveChain(1, LeaveApprovalChain::TYPE_ANNUAL, []);
        $this->assertSame([3, 4], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));
        $this->assertFalse(LeaveApprovalChain::isCustom(1));
    }

    public function test_sync_all_skips_hand_made_chains_and_the_start_date_gates_new_requests(): void
    {
        EmployeeApprover::saveChain(1, 'leave', [2, 3]);
        EmployeeApprover::saveChain(2, 'leave', [3]);
        $this->enableHr(4, '2026-12-03');

        $this->assertSame(2, LeaveApprovalChain::syncAll());
        $this->assertSame([2, 3, 4], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));
        $this->assertSame([3, 4], $this->chain(2, LeaveApprovalChain::TYPE_ANNUAL));

        $annual = \App\Models\LeaveType::find(1);
        $this->assertSame('leave', LeaveApprovalChain::typeForNew(1, $annual, \Illuminate\Support\Carbon::parse('2026-12-02')));
        $this->assertSame('leave_annual', LeaveApprovalChain::typeForNew(1, $annual, \Illuminate\Support\Carbon::parse('2026-12-03')));
    }

    public function test_new_cuti_tahunan_request_takes_the_hr_chain_but_other_leave_types_do_not(): void
    {
        $this->enableHr();
        EmployeeApprover::saveChain(1, 'leave', [2, 3]);

        $submit = function (int $leaveTypeId) {
            $request = Request::create('/api/leave/requests', 'POST', [
                'leave_type_id' => $leaveTypeId, 'start_date' => '2026-12-10', 'end_date' => '2026-12-10',
                'total_days' => 1, 'reason' => 'Acara keluarga',
            ]);
            $request->setUserResolver(fn () => Employee::findOrFail(1));

            return (new LeaveController)->store($request)->getData(true)['data']['id'];
        };

        $annualId = $submit(1);
        $sickId = $submit(2);

        $this->assertSame('leave_annual', LeaveRequest::find($annualId)->approval_type);
        $this->assertNull(LeaveRequest::find($sickId)->approval_type);

        $request = Request::create("/api/leave/requests/{$annualId}", 'GET');
        $request->setUserResolver(fn () => Employee::findOrFail(1));
        $steps = (new LeaveController)->show($request, $annualId)->getData(true)['data']['approval_steps'];

        $this->assertSame([2, 3, 4], array_column($steps, 'approver_id'));
        $this->assertSame([false, false, true], array_column($steps, 'is_hr'));
        $this->assertSame(['pending', 'waiting', 'waiting'], array_column($steps, 'status'));
    }

    public function test_cuti_tahunan_runs_through_attasan_then_hr_then_the_director(): void
    {
        $this->enableHr();
        EmployeeApprover::saveChain(1, 'leave', [2, 5]);
        $this->assertSame([2, 4, 5], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));

        $id = $this->leaveRequest(['approval_type' => 'leave_annual']);

        $this->assertSame(403, $this->approveAs(4, $id)->getStatusCode(), 'HR belum gilirannya');
        $this->assertSame(403, $this->approveAs(5, $id)->getStatusCode(), 'direktur harus menunggu HR');

        $this->approveAs(2, $id);
        $this->assertDatabaseHas('leave_requests', ['id' => $id, 'status' => 'in_review', 'current_step' => 2]);

        $this->assertSame(403, $this->approveAs(5, $id)->getStatusCode());
        $this->approveAs(4, $id);
        $this->assertDatabaseHas('leave_requests', ['id' => $id, 'status' => 'in_review', 'current_step' => 3]);

        $this->approveAs(5, $id);
        $this->assertDatabaseHas('leave_requests', ['id' => $id, 'status' => 'approved', 'current_step' => 3]);
        $this->assertDatabaseHas('leave_balances', ['employee_id' => 1, 'used_days' => 1, 'remaining_days' => 11]);
    }

    public function test_a_request_without_approval_type_keeps_following_the_izin_chain(): void
    {
        $this->enableHr();
        EmployeeApprover::saveChain(1, 'leave', [2, 3]);

        // Pengajuan lama / jenis cuti lain: tidak ada langkah HR.
        $id = $this->leaveRequest(['leave_type_id' => 2]);

        $this->assertSame(403, $this->approveAs(4, $id)->getStatusCode());
        $this->approveAs(2, $id);
        $this->approveAs(3, $id);

        $this->assertDatabaseHas('leave_requests', ['id' => $id, 'status' => 'approved', 'current_step' => 2]);
    }

    public function test_admin_saves_the_hr_setting_and_every_chain_is_filled(): void
    {
        EmployeeApprover::saveChain(1, 'leave', [2, 5]);
        EmployeeApprover::saveChain(2, 'leave', [3]);

        $this->withoutMiddleware()
            ->withSession(['admin_id' => 3])
            ->post(route('admin.approval-rules.annual-leave.save'), [
                'enabled' => '1',
                'hr_approver_id' => 4,
                'start_date' => '2026-12-03',
            ])
            ->assertRedirect(route('admin.approval-rules.index', ['type' => 'leave_annual']))
            ->assertSessionHasNoErrors();

        $this->assertTrue(LeaveApprovalChain::enabled());
        $this->assertSame('2026-12-03', LeaveApprovalChain::startDate()->toDateString());
        $this->assertSame([2, 4, 5], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));
        $this->assertSame([3, 4], $this->chain(2, LeaveApprovalChain::TYPE_ANNUAL));
    }

    public function test_admin_cannot_switch_the_rule_on_without_an_hr_approver(): void
    {
        $this->withoutMiddleware()
            ->withSession(['admin_id' => 3])
            ->from(route('admin.approval-rules.index'))
            ->post(route('admin.approval-rules.annual-leave.save'), ['enabled' => '1'])
            ->assertRedirect(route('admin.approval-rules.index'))
            ->assertSessionHas('error');

        $this->assertFalse(LeaveApprovalChain::enabled());
    }

    public function test_admin_can_return_a_hand_made_chain_to_automatic(): void
    {
        $this->enableHr();
        EmployeeApprover::saveChain(1, 'leave', [2, 3]);
        EmployeeApprover::saveChain(1, LeaveApprovalChain::TYPE_ANNUAL, [3, 4]);
        $this->assertTrue(LeaveApprovalChain::isCustom(1));

        $this->withoutMiddleware()
            ->withSession(['admin_id' => 3])
            ->post(route('admin.approval-rules.annual-leave.reset', 1))
            ->assertSessionHasNoErrors();

        $this->assertFalse(LeaveApprovalChain::isCustom(1));
        $this->assertSame([2, 3, 4], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));
    }

    public function test_employee_form_saves_both_cuti_and_izin_chains(): void
    {
        $this->enableHr();
        EmployeeApprover::saveChain(1, 'leave', [2, 3]);

        // Form mengirim chain Cuti apa adanya dan chain Izin yang diubah: Cuti ikut otomatis.
        $this->withoutMiddleware()
            ->withSession(['admin_id' => 3])
            ->post(route('admin.employees.approvers.store', 1), [
                'chains' => ['leave_annual' => [2, 3, 4], 'leave' => [5]],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame([5], $this->chain(1, 'leave'));
        $this->assertSame([4, 5], $this->chain(1, LeaveApprovalChain::TYPE_ANNUAL));
        $this->assertFalse(LeaveApprovalChain::isCustom(1));
    }

    public function test_pending_lists_and_counter_follow_each_requests_own_chain(): void
    {
        $this->enableHr();
        EmployeeApprover::saveChain(1, 'leave', [2, 5]);

        // Cuti Tahunan menunggu HR (step 2 di chain Cuti); pengajuan lama menunggu step 2 chain Izin.
        $annual = $this->leaveRequest(['approval_type' => 'leave_annual', 'status' => 'in_review', 'current_step' => 2]);
        $legacy = $this->leaveRequest(['status' => 'in_review', 'current_step' => 2]);

        $pendingFor = function (int $approverId) {
            $method = new ReflectionMethod(AdminApprovalController::class, 'getMyPendingRequests');
            $method->setAccessible(true);

            return $method->invoke(app(AdminApprovalController::class), LeaveRequest::class, Employee::findOrFail($approverId))
                ->pluck('id')->all();
        };

        $this->assertSame([$annual], $pendingFor(4), 'HR hanya melihat cuti tahunan');
        $this->assertSame([$legacy], $pendingFor(5), 'direktur melihat pengajuan lama di step 2 chain Izin');

        $counter = app(PendingApprovalCounter::class);
        $this->assertSame(1, $counter->countForApprover(Employee::findOrFail(4)));
        $this->assertSame(1, $counter->countForApprover(Employee::findOrFail(5)));
        $this->assertSame(0, $counter->countForApprover(Employee::findOrFail(3)));
    }
}
