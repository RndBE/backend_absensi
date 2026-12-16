<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ApprovalController;
use App\Models\Employee;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The approver at the active step adjusts budget items from the mobile app, with the same rules as the
 * "Sesuaikan item" form of the employee portal (BudgetApproverEditor).
 */
class ApiBudgetApprovalEditTest extends TestCase
{
    private const OWNER = 1;
    private const PARTICIPANT = 2;
    private const MANAGER = 3;
    private const HR = 4;
    private const OUTSIDER = 5;
    private const SUPERADMIN = 6;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'notifications', 'approval_logs', 'employee_approvers', 'request_attachments', 'budget_request_revisions',
            'budget_request_participants', 'budget_request_items', 'budget_requests', 'employees',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('full_name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('employee');
            $table->string('position')->nullable();
            $table->string('fcm_token')->nullable();
            $table->timestamps();
        });
        Schema::create('budget_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('type')->default('budget');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('status')->default('pending');
            $table->unsignedTinyInteger('current_step')->default(1);
            $table->decimal('total_amount', 15, 2)->default(0);
            $table->unsignedBigInteger('travel_zone_id')->nullable();
            $table->timestamps();
        });
        Schema::create('budget_request_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('budget_request_id');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('type');
            $table->string('description');
            $table->decimal('amount', 15, 2)->default(0);
            $table->timestamps();
        });
        Schema::create('budget_request_participants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('budget_request_id');
            $table->unsignedBigInteger('employee_id');
            $table->timestamps();
        });
        Schema::create('budget_request_revisions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('budget_request_id');
            $table->unsignedBigInteger('editor_id')->nullable();
            $table->unsignedTinyInteger('step_order')->nullable();
            $table->json('before');
            $table->json('after');
            $table->text('notes')->nullable();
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
            $table->unsignedTinyInteger('step_order');
            $table->unsignedBigInteger('approver_id');
            $table->timestamps();
        });
        Schema::create('approval_logs', function (Blueprint $table) {
            $table->id();
            $table->string('approvable_type');
            $table->unsignedBigInteger('approvable_id');
            $table->unsignedBigInteger('approver_id')->nullable();
            $table->unsignedBigInteger('acted_by_id')->nullable();
            $table->string('action');
            $table->unsignedTinyInteger('step_order')->default(1);
            $table->text('notes')->nullable();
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

        foreach ([
            self::OWNER => ['Shandy', 'employee'],
            self::PARTICIPANT => ['Bayu', 'employee'],
            self::MANAGER => ['Budi Atasan', 'employee'],
            self::HR => ['Hana HR', 'employee'],
            self::OUTSIDER => ['Rina', 'employee'],
            self::SUPERADMIN => ['Admin Sistem', 'superadmin'],
        ] as $id => [$name, $role]) {
            DB::table('employees')->insert([
                'id' => $id, 'full_name' => $name, 'email' => "e{$id}@example.test", 'password' => 'x',
                'role' => $role, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Budget chain of Shandy: manager, then HR.
        foreach ([self::MANAGER, self::HR] as $index => $approverId) {
            DB::table('employee_approvers')->insert([
                'employee_id' => self::OWNER, 'request_type' => 'budget', 'step_order' => $index + 1,
                'approver_id' => $approverId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_the_active_approver_adds_changes_and_removes_items(): void
    {
        [$id, $bensin, $makan] = $this->budget(step: 2, status: 'in_review');

        $response = $this->respond('editBudgetItems', self::HR, [
            'items' => [
                ['id' => $bensin, 'type' => 'transport', 'description' => 'Bensin PP', 'amount' => 150000],
                ['type' => 'lumpsum', 'description' => 'Tunjangan luar kota', 'amount' => 200000, 'employee_id' => self::PARTICIPANT],
                // Makan is not sent, so it is removed.
            ],
            'notes' => 'Tunjangan diisi HR',
        ], $id);

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true)['data'];
        $this->assertTrue($data['changed']);
        $this->assertEquals(350000, $data['total_amount']);
        $this->assertSame(['Bensin PP', 'Tunjangan luar kota'], array_column($data['items'], 'description'));
        $this->assertSame('Bayu', $data['items'][1]['employee']['full_name']);
        $this->assertCount(1, $data['revisions']);
        $this->assertSame('Hana HR', $data['revisions'][0]['editor']);
        $this->assertEquals(200000, $data['revisions'][0]['total_before']);
        $this->assertEquals(350000, $data['revisions'][0]['total_after']);

        $this->assertDatabaseMissing('budget_request_items', ['id' => $makan]);
        $this->assertEquals(350000, DB::table('budget_requests')->where('id', $id)->value('total_amount'));
        $this->assertSame('in_review', DB::table('budget_requests')->where('id', $id)->value('status'), 'not approved yet');
        $this->assertSame(0, DB::table('approval_logs')->count());
        $this->assertDatabaseHas('budget_request_revisions', ['budget_request_id' => $id, 'editor_id' => self::HR, 'step_order' => 2, 'notes' => 'Tunjangan diisi HR']);

        $notification = DB::table('notifications')->where('employee_id', self::OWNER)->first();
        $this->assertSame('Pengajuan Anggaran Disesuaikan', $notification->title);
        $this->assertStringContainsString('Rp 200.000 → Rp 350.000', $notification->message);
    }

    public function test_the_owner_of_the_budget_is_stored_as_a_shared_cost(): void
    {
        [$id, $bensin] = $this->budget();

        $this->respond('editBudgetItems', self::MANAGER, ['items' => [
            ['id' => $bensin, 'type' => 'transport', 'description' => 'Bensin', 'amount' => 100000, 'employee_id' => self::OWNER],
        ]], $id);

        $this->assertNull(DB::table('budget_request_items')->where('id', $bensin)->value('employee_id'));
    }

    public function test_an_item_cannot_belong_to_someone_outside_the_trip(): void
    {
        [$id, $bensin] = $this->budget();

        try {
            $this->respond('editBudgetItems', self::MANAGER, ['items' => [
                ['id' => $bensin, 'type' => 'transport', 'description' => 'Bensin', 'amount' => 100000, 'employee_id' => self::OUTSIDER],
            ]], $id);
            $this->fail('An owner outside the trip should be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items.0.employee_id', $e->errors());
        }

        $this->assertSame(0, DB::table('budget_request_revisions')->count());
    }

    public function test_saving_without_a_difference_leaves_no_trace(): void
    {
        [$id, $bensin, $makan] = $this->budget();

        $data = $this->respond('editBudgetItems', self::MANAGER, ['items' => [
            ['id' => $bensin, 'type' => 'transport', 'description' => 'Bensin', 'amount' => 100000],
            ['id' => $makan, 'type' => 'meal', 'description' => 'Makan', 'amount' => 100000],
        ]], $id)->getData(true);

        $this->assertFalse($data['data']['changed']);
        $this->assertSame('Tidak ada perubahan pada item anggaran', $data['message']);
        $this->assertSame(0, DB::table('budget_request_revisions')->count());
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_only_the_approver_of_the_active_step_can_edit(): void
    {
        [$id, $bensin] = $this->budget(step: 2, status: 'in_review');
        $body = ['items' => [['id' => $bensin, 'type' => 'transport', 'description' => 'Bensin', 'amount' => 1]]];

        // Step 1 manager, the requester, an outsider, and the superadmin (who does not stand in from the app).
        foreach ([self::MANAGER, self::OWNER, self::OUTSIDER, self::SUPERADMIN] as $who) {
            $this->assertSame(403, $this->respond('editBudgetItems', $who, $body, $id)->getStatusCode(), "employee $who");
        }

        $this->assertEquals(100000, DB::table('budget_request_items')->where('id', $bensin)->value('amount'));
    }

    public function test_a_processed_budget_can_no_longer_be_edited(): void
    {
        [$id, $bensin] = $this->budget(status: 'approved');

        $response = $this->respond('editBudgetItems', self::MANAGER, ['items' => [
            ['id' => $bensin, 'type' => 'transport', 'description' => 'Bensin', 'amount' => 1],
        ]], $id);

        $this->assertSame(422, $response->getStatusCode());
    }

    public function test_an_item_of_another_budget_cannot_be_changed(): void
    {
        [$id] = $this->budget();
        [, $foreign] = $this->budget();

        $response = $this->respond('editBudgetItems', self::MANAGER, ['items' => [
            ['id' => $foreign, 'type' => 'transport', 'description' => 'Bensin', 'amount' => 1],
        ]], $id);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertEquals(100000, DB::table('budget_request_items')->where('id', $foreign)->value('amount'));
    }

    public function test_every_item_needs_a_known_type_and_an_amount_and_the_list_cannot_be_empty(): void
    {
        [$id, $bensin] = $this->budget();

        foreach ([
            'items.0.type' => ['items' => [['id' => $bensin, 'type' => 'bukan-jenis', 'amount' => 1]]],
            'items.0.amount' => ['items' => [['id' => $bensin, 'type' => 'transport', 'amount' => -1]]],
            'items' => ['items' => []],
        ] as $errorKey => $body) {
            try {
                $this->respond('editBudgetItems', self::MANAGER, $body, $id);
                $this->fail("Should be refused: $errorKey");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($errorKey, $e->errors());
            }
        }
    }

    public function test_the_detail_offers_editing_only_to_the_active_approver_with_types_and_revisions(): void
    {
        [$id, $bensin] = $this->budget();

        $manager = $this->invoke('show', self::MANAGER, 'budget', $id)['data'];
        $this->assertTrue($manager['can_edit_items']);
        $this->assertSame('Transportasi', $manager['item_types']['transport']);
        $this->assertSame([], $manager['revisions']);
        $this->assertSame(['Bayu'], array_column($manager['participants'], 'full_name'));

        $this->assertFalse($this->invoke('show', self::HR, 'budget', $id)['data']['can_edit_items']);
        $this->assertFalse($this->invoke('show', self::OWNER, 'budget', $id)['data']['can_edit_items']);

        $this->respond('editBudgetItems', self::MANAGER, ['items' => [
            ['id' => $bensin, 'type' => 'transport', 'description' => 'Bensin', 'amount' => 120000],
        ]], $id);

        $revision = $this->invoke('show', self::HR, 'budget', $id)['data']['revisions'][0];
        $this->assertSame('Budi Atasan', $revision['editor']);
        $this->assertSame(['changed', 'removed'], array_column($revision['changes'], 'kind'));
    }

    /** Budget of Shandy with Bayu along: fuel 100k (shared) and meals 100k. */
    private function budget(int $step = 1, string $status = 'pending'): array
    {
        $id = DB::table('budget_requests')->insertGetId([
            'employee_id' => self::OWNER, 'title' => 'Perjalanan Surabaya', 'status' => $status,
            'current_step' => $step, 'total_amount' => 200000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('budget_request_participants')->insert([
            'budget_request_id' => $id, 'employee_id' => self::PARTICIPANT, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $bensin = DB::table('budget_request_items')->insertGetId([
            'budget_request_id' => $id, 'type' => 'transport', 'description' => 'Bensin', 'amount' => 100000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $makan = DB::table('budget_request_items')->insertGetId([
            'budget_request_id' => $id, 'type' => 'meal', 'description' => 'Makan', 'amount' => 100000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$id, $bensin, $makan];
    }

    private function respond(string $method, int $as, array $body, ...$args): JsonResponse
    {
        $request = Request::create('/api/approvals', 'POST', $body);
        $request->setUserResolver(fn () => Employee::findOrFail($as));

        return (new ApprovalController())->{$method}($request, ...$args);
    }

    private function invoke(string $method, int $as, ...$args): array
    {
        $request = Request::create('/api/approvals', 'GET');
        $request->setUserResolver(fn () => Employee::findOrFail($as));

        return (new ApprovalController())->{$method}($request, ...$args)->getData(true);
    }
}
