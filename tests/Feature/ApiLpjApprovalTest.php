<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ApprovalController;
use App\Models\Employee;
use App\Models\Lpj;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Persetujuan LPJ untuk app mobile: antrean, detail, setuju/tolak, dan tanggal transfer yang diisi
 * finance. Aturannya sama dengan portal employee (Employee\ApprovalController).
 */
class ApiLpjApprovalTest extends TestCase
{
    private const OWNER = 1;
    private const OUTSIDER = 2;
    private const MANAGER = 3;
    private const FINANCE = 4;
    private const DIRECTOR = 5;
    private const SUPERADMIN = 6;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'notifications', 'approval_logs', 'employee_approvers', 'lpj_items', 'lpj_disbursements', 'lpj_revisions', 'lpjs', 'travel_reports',
            'budget_request_participants', 'budget_request_items', 'budget_requests', 'leave_requests',
            'overtime_requests', 'attendance_requests', 'data_change_requests', 'departments', 'companies', 'employees',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        // Kop Excel LPJ membaca perusahaan pertama.
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        DB::table('companies')->insert(['name' => 'PT Beacon', 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('approver_id')->nullable();
            $table->string('full_name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('employee');
            $table->string('position')->nullable();
            $table->string('photo')->nullable();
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
            $table->string('surat_tugas_no')->nullable();
            $table->date('surat_tugas_date')->nullable();
            $table->unsignedBigInteger('assignment_letter_id')->nullable();
            $table->string('rejection_reason')->nullable();
            $table->integer('distance_km')->nullable();
            $table->unsignedBigInteger('travel_zone_id')->nullable();
            $table->date('departure_date')->nullable();
            $table->date('return_date')->nullable();
            $table->integer('lhp_deadline_days')->nullable();
            $table->timestamps();
        });
        // Excel LPJ menghitung peserta perjalanan.
        Schema::create('budget_request_participants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('budget_request_id')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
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
        Schema::create('travel_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('budget_request_id')->nullable();
            $table->string('destination_city');
            $table->string('status')->default('pending');
            $table->timestamps();
        });
        Schema::create('lpjs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('budget_request_id');
            $table->unsignedBigInteger('resubmission_of_id')->nullable();
            $table->unsignedBigInteger('travel_report_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->string('nomor_lpj')->nullable();
            $table->decimal('total_anggaran', 15, 2)->default(0);
            $table->decimal('total_realisasi', 15, 2)->default(0);
            $table->decimal('sisa', 15, 2)->default(0);
            $table->string('status')->default('draft');
            $table->unsignedTinyInteger('current_step')->default(1);
            $table->string('rejection_reason')->nullable();
            $table->text('catatan')->nullable();
            $table->json('kategori_notes')->nullable();
            $table->date('transfer_date')->nullable();
            $table->timestamps();
        });
        Schema::create('lpj_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('lpj_id');
            $table->unsignedBigInteger('budget_request_item_id')->nullable();
            $table->string('uraian');
            $table->string('kategori')->nullable();
            $table->string('satuan')->nullable();
            $table->decimal('volume', 10, 2)->default(1);
            $table->decimal('harga_satuan', 15, 2)->default(0);
            $table->decimal('anggaran', 15, 2)->default(0);
            $table->decimal('realisasi', 15, 2)->default(0);
            $table->string('bukti_file')->nullable();
            $table->string('keterangan')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::create('lpj_disbursements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('lpj_id');
            $table->date('transferred_at');
            $table->decimal('amount', 15, 2);
            $table->string('notes')->nullable();
            $table->string('proof_file')->nullable();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('lpj_revisions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('lpj_id');
            $table->unsignedBigInteger('editor_id')->nullable();
            $table->unsignedTinyInteger('step_order')->nullable();
            $table->json('before');
            $table->json('after');
            $table->text('notes')->nullable();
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
            $table->unsignedBigInteger('approval_rule_id')->nullable();
            $table->text('notes')->nullable();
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

        $this->person(self::OWNER, 'Shandy', 'Staff IT');
        $this->person(self::OUTSIDER, 'Rina', 'Staff HR');
        $this->person(self::MANAGER, 'Budi Atasan', 'Manager Operasional');
        $this->person(self::FINANCE, 'Fina Keuangan', 'Finance Staff');
        $this->person(self::DIRECTOR, 'Direktur Utama', 'Direktur');
        $this->person(self::SUPERADMIN, 'Admin Sistem', 'Superadmin', role: 'superadmin');

        // Rantai LPJ Shandy: manager, lalu finance (final).
        $this->chain(self::OWNER, [self::MANAGER, self::FINANCE]);
    }

    // ── antrean ───────────────────────────────────────────────────────────────

    public function test_the_inbox_lists_lpjs_waiting_for_me_at_my_step(): void
    {
        $mine = $this->lpj(step: 1);
        $this->lpj(step: 2);
        $this->lpj(status: 'approved');

        $rows = $this->invoke('index', self::MANAGER)['data']['lpj'];

        $this->assertSame([$mine], array_column($rows, 'id'));
        $this->assertSame('Shandy', $rows[0]['employee']['full_name']);
        $this->assertSame('Perjalanan Surabaya', $rows[0]['budget_request']['title']);
    }

    public function test_the_inbox_shows_a_later_step_to_the_approver_of_that_step(): void
    {
        $waitingForFinance = $this->lpj(step: 2, status: 'in_review');

        $this->assertSame([], $this->invoke('index', self::MANAGER)['data']['lpj']);
        $this->assertSame([$waitingForFinance], array_column($this->invoke('index', self::FINANCE)['data']['lpj'], 'id'));
        $this->assertSame([], $this->invoke('index', self::OUTSIDER)['data']['lpj']);
    }

    // ── detail ────────────────────────────────────────────────────────────────

    public function test_an_approver_sees_the_full_lpj_with_numbers_not_text(): void
    {
        $id = $this->lpj(catatan: 'Semua nota terlampir');
        DB::table('lpj_items')->insert([
            'lpj_id' => $id, 'uraian' => 'Tiket kereta', 'kategori' => 'transport', 'volume' => 2,
            'realisasi' => 150000.5, 'bukti_file' => 'lpj-bukti/tiket.pdf', 'sort_order' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('lpjs')->where('id', $id)->update(['total_realisasi' => 150000.5, 'sisa' => 49999.5]);

        $data = $this->invoke('show', self::MANAGER, [], 'lpj', $id)['data'];

        $this->assertSame($id, $data['id']);
        $this->assertSame('pending', $data['status']);
        $this->assertSame('Shandy', $data['employee']['full_name']);
        $this->assertSame('Staff IT', $data['employee']['position']);
        $this->assertSame('Perjalanan Surabaya', $data['budget_request']['title']);
        $this->assertSame('Semua nota terlampir', $data['catatan']);
        $this->assertSame(1, $data['current_step']);
        $this->assertSame(2, $data['total_steps']);
        $this->assertNull($data['transfer_date']);
        $this->assertIsFloat($data['total_realisasi']);
        $this->assertEquals(150000.5, $data['total_realisasi']);
        $this->assertSame('Tiket kereta', $data['items'][0]['uraian']);
        $this->assertTrue($data['items'][0]['bukti_url'] !== null && str_ends_with($data['items'][0]['bukti_url'], 'lpj-bukti/tiket.pdf'));
        $this->assertFalse($data['items'][0]['bukti_is_image']);
        $this->assertArrayHasKey('per_kategori', $data['summary']);
    }

    public function test_the_detail_carries_the_decisions_made_so_far(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review');
        $this->log($id, self::MANAGER, 'approved', 1, 'Nota lengkap');

        $logs = $this->invoke('show', self::FINANCE, [], 'lpj', $id)['data']['approval_logs'];

        $this->assertCount(1, $logs);
        $this->assertSame('approved', $logs[0]['action']);
        $this->assertSame(1, $logs[0]['step_order']);
        $this->assertSame('Nota lengkap', $logs[0]['notes']);
        $this->assertSame('Budi Atasan', $logs[0]['approver']['full_name']);
    }

    public function test_the_detail_of_a_resubmitted_lpj_carries_why_the_previous_one_was_rejected(): void
    {
        $old = $this->lpj(status: 'rejected');
        $this->log($old, self::MANAGER, 'rejected', 1, 'Nota parkir belum ada');
        $new = $this->lpj();
        DB::table('lpjs')->where('id', $new)->update(['resubmission_of_id' => $old]);

        $info = $this->invoke('show', self::MANAGER, [], 'lpj', $new)['data']['resubmission_info'];

        $this->assertSame($old, $info['id']);
        $this->assertSame('Nota parkir belum ada', $info['rejection_notes']);
        $this->assertSame('Budi Atasan', $info['rejected_by']);
        $this->assertNull($this->invoke('show', self::MANAGER, [], 'lpj', $old)['data']['resubmission_info']);
    }

    public function test_the_transfer_date_comes_as_a_plain_date(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review', transferDate: '2026-10-08');

        $this->assertSame('2026-10-08', $this->invoke('show', self::FINANCE, [], 'lpj', $id)['data']['transfer_date']);
    }

    public function test_only_people_who_belong_to_the_lpj_can_open_it(): void
    {
        $id = $this->lpj();

        $this->assertSame(200, $this->respond('show', self::OWNER, [], 'lpj', $id)->getStatusCode(), 'pemohon');
        $this->assertSame(200, $this->respond('show', self::MANAGER, [], 'lpj', $id)->getStatusCode(), 'approver di rantai');
        $this->assertSame(200, $this->respond('show', self::FINANCE, [], 'lpj', $id)->getStatusCode(), 'approver step lain di rantai');
        $this->assertSame(200, $this->respond('show', self::SUPERADMIN, [], 'lpj', $id)->getStatusCode(), 'superadmin');
        $this->assertSame(403, $this->respond('show', self::OUTSIDER, [], 'lpj', $id)->getStatusCode(), 'orang lain');
    }

    public function test_someone_who_once_decided_can_still_open_it_after_the_chain_changed(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review');
        $this->log($id, self::DIRECTOR, 'approved', 1);

        $this->assertSame(200, $this->respond('show', self::DIRECTOR, [], 'lpj', $id)->getStatusCode());
    }

    public function test_an_unknown_lpj_is_not_found(): void
    {
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        $this->invoke('show', self::MANAGER, [], 'lpj', 999);
    }

    // ── siapa yang boleh mengisi tanggal transfer ──────────────────────────────

    public function test_only_finance_at_the_active_step_is_offered_the_transfer_date(): void
    {
        $atFinance = $this->lpj(step: 2, status: 'in_review');
        $atManager = $this->lpj(step: 1);

        $this->assertTrue($this->canSet(self::FINANCE, $atFinance), 'finance di step aktif');
        $this->assertFalse($this->canSet(self::FINANCE, $atManager), 'finance, tetapi bukan step aktif');
        $this->assertFalse($this->canSet(self::MANAGER, $atManager), 'approver aktif yang bukan finance');
        $this->assertFalse($this->canSet(self::OWNER, $atFinance), 'pemohon');
        $this->assertSame(403, $this->respond('show', self::OUTSIDER, [], 'lpj', $atFinance)->getStatusCode(), 'orang lain tidak bisa membukanya');
    }

    public function test_a_finished_lpj_no_longer_offers_the_transfer_date(): void
    {
        foreach (['approved', 'rejected'] as $status) {
            $id = $this->lpj(step: 2, status: $status);

            $this->assertFalse($this->canSet(self::FINANCE, $id), $status);
        }
    }

    public function test_the_superadmin_acting_for_finance_is_offered_the_transfer_date(): void
    {
        $atFinance = $this->lpj(step: 2, status: 'in_review');
        $atManager = $this->lpj(step: 1);

        $this->assertTrue($this->canSet(self::SUPERADMIN, $atFinance), 'menggantikan finance');
        $this->assertFalse($this->canSet(self::SUPERADMIN, $atManager), 'menggantikan manager yang bukan finance');
    }

    // ── tautan unduh Excel ────────────────────────────────────────────────────

    public function test_everyone_who_can_open_the_lpj_gets_a_signed_excel_link(): void
    {
        $id = $this->lpj();

        foreach ([self::OWNER, self::MANAGER, self::FINANCE, self::SUPERADMIN] as $who) {
            $response = $this->respond('lpjExcelLink', $who, [], $id);

            $this->assertSame(200, $response->getStatusCode(), "pengguna $who");
            $data = $response->getData(true)['data'];
            $this->assertStringContainsString("/files/lpj/{$id}/excel", $data['url']);
            $this->assertStringContainsString('signature=', $data['url']);
            $this->assertStringContainsString('expires=', $data['url']);
            $this->assertSame(30, $data['expires_in_minutes']);
        }
    }

    public function test_an_outsider_gets_no_excel_link(): void
    {
        $response = $this->respond('lpjExcelLink', self::OUTSIDER, [], $this->lpj());

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['success']);
        $this->assertArrayNotHasKey('data', $response->getData(true));
    }

    public function test_someone_who_once_decided_still_gets_the_excel_link(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review');
        $this->log($id, self::DIRECTOR, 'approved', 1);

        $this->assertSame(200, $this->respond('lpjExcelLink', self::DIRECTOR, [], $id)->getStatusCode());
    }

    public function test_the_excel_link_of_an_unknown_lpj_is_not_found(): void
    {
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        $this->respond('lpjExcelLink', self::MANAGER, [], 999);
    }

    public function test_the_signed_link_downloads_the_excel_without_any_token(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review', transferDate: '2026-10-08');
        $url = $this->respond('lpjExcelLink', self::FINANCE, [], $id)->getData(true)['data']['url'];

        $response = $this->get($this->pathOf($url));

        $response->assertOk();
        $this->assertStringContainsString('spreadsheetml.sheet', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('.xlsx', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_the_link_cannot_be_pointed_at_another_lpj(): void
    {
        $mine = $this->lpj();
        $other = $this->lpj();
        $url = $this->respond('lpjExcelLink', self::OWNER, [], $mine)->getData(true)['data']['url'];

        $tampered = str_replace("/files/lpj/{$mine}/excel", "/files/lpj/{$other}/excel", $this->pathOf($url));

        $this->get($tampered)->assertForbidden();
    }

    public function test_a_link_without_its_signature_is_refused(): void
    {
        $id = $this->lpj();

        $this->get("/files/lpj/{$id}/excel")->assertForbidden();
    }

    public function test_a_validly_signed_link_for_an_unknown_lpj_is_not_found(): void
    {
        $url = url(URL::temporarySignedRoute('lpj.link.excel', now()->addMinutes(5), ['id' => 999], false));

        $this->get($this->pathOf($url))->assertNotFound();
    }

    public function test_the_link_expires(): void
    {
        $id = $this->lpj();
        $url = $this->respond('lpjExcelLink', self::OWNER, [], $id)->getData(true)['data']['url'];

        $this->travel(29)->minutes();
        $this->get($this->pathOf($url))->assertOk();

        $this->travel(2)->minutes();
        $this->get($this->pathOf($url))->assertForbidden();
    }

    // ── setuju ────────────────────────────────────────────────────────────────

    public function test_approving_a_middle_step_forwards_it_and_notifies_the_next_approver(): void
    {
        $id = $this->lpj();

        $response = $this->respond('approve', self::MANAGER, ['notes' => 'Nota lengkap'], 'lpj', $id);

        $this->assertSame(200, $response->getStatusCode());
        $lpj = Lpj::findOrFail($id);
        $this->assertSame('in_review', $lpj->status);
        $this->assertSame(2, (int) $lpj->current_step);
        $this->assertDatabaseHas('approval_logs', [
            'approvable_type' => Lpj::class, 'approvable_id' => $id, 'approver_id' => self::MANAGER,
            'action' => 'approved', 'step_order' => 1, 'notes' => 'Nota lengkap',
        ]);
        $this->assertDatabaseHas('notifications', [
            'employee_id' => self::FINANCE, 'type' => 'approval', 'reference_type' => Lpj::class, 'reference_id' => $id,
        ]);
        $this->assertDatabaseHas('notifications', [
            'employee_id' => self::OWNER, 'reference_type' => Lpj::class, 'reference_id' => $id,
        ]);
    }

    public function test_the_final_approval_completes_the_lpj_and_tells_the_owner(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review');

        $this->assertSame(200, $this->respond('approve', self::FINANCE, [], 'lpj', $id)->getStatusCode());

        $this->assertSame('approved', Lpj::findOrFail($id)->status);
        $notification = DB::table('notifications')->where('employee_id', self::OWNER)->first();
        $this->assertSame('Pengajuan LPJ Disetujui', $notification->title);
        $this->assertSame(Lpj::class, $notification->reference_type);
    }

    public function test_finance_saves_the_transfer_date_together_with_approving(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review');

        $this->respond('approve', self::FINANCE, ['transfer_date' => '2026-10-23T15:45:00'], 'lpj', $id);

        $lpj = Lpj::findOrFail($id);
        $this->assertSame('approved', $lpj->status);
        $this->assertSame('2026-10-23', $lpj->transfer_date->toDateString());
        $this->assertOnlyTheDateIsStored($id, '2026-10-23');
    }

    public function test_a_transfer_date_from_a_non_finance_approver_is_ignored(): void
    {
        $id = $this->lpj();

        $response = $this->respond('approve', self::MANAGER, ['transfer_date' => '2026-10-23'], 'lpj', $id);

        $this->assertSame(200, $response->getStatusCode());
        $lpj = Lpj::findOrFail($id);
        $this->assertSame('in_review', $lpj->status);
        $this->assertNull($lpj->transfer_date);
    }

    public function test_the_superadmin_cannot_approve_the_step_of_finance_from_the_app(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review');

        $response = $this->respond('approve', self::SUPERADMIN, ['transfer_date' => '2026-10-23'], 'lpj', $id);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('Fina Keuangan', $response->getData(true)['message']);
        $lpj = Lpj::findOrFail($id);
        $this->assertSame(2, (int) $lpj->current_step, 'finance masih menunggu gilirannya');
        $this->assertSame('in_review', $lpj->status);
        $this->assertNull($lpj->transfer_date);
        $this->assertSame(0, DB::table('approval_logs')->where('approvable_id', $id)->count());
    }

    public function test_the_superadmin_cannot_reject_the_step_of_someone_else_from_the_app(): void
    {
        $id = $this->lpj();

        $response = $this->respond('reject', self::SUPERADMIN, ['notes' => 'tidak sesuai'], 'lpj', $id);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('pending', Lpj::findOrFail($id)->status);
        $this->assertSame(0, DB::table('approval_logs')->where('approvable_id', $id)->count());
    }

    public function test_a_repeated_request_from_the_superadmin_cannot_approve_the_next_step_too(): void
    {
        // Kejadian nyata: Direktur (superadmin) tercatat di step 1, lalu app mengirim approve dua kali.
        DB::table('employee_approvers')->where('employee_id', self::OWNER)->where('step_order', 1)->update(['approver_id' => self::SUPERADMIN]);
        $id = $this->lpj();

        $this->assertSame(200, $this->respond('approve', self::SUPERADMIN, [], 'lpj', $id)->getStatusCode());
        $second = $this->respond('approve', self::SUPERADMIN, [], 'lpj', $id);

        $this->assertSame(403, $second->getStatusCode(), 'step 2 bukan jatahnya');
        $this->assertSame(2, (int) Lpj::findOrFail($id)->current_step, 'finance masih menunggu gilirannya');
        $this->assertSame(1, DB::table('approval_logs')->where('approvable_id', $id)->count());

        $this->travel(11)->seconds();

        $this->assertSame(403, $this->respond('approve', self::SUPERADMIN, [], 'lpj', $id)->getStatusCode(), 'juga setelah jeda');
        $this->assertSame('in_review', Lpj::findOrFail($id)->status);
    }

    public function test_the_superadmin_still_approves_his_own_step_from_the_app(): void
    {
        DB::table('employee_approvers')->where('employee_id', self::OWNER)->where('step_order', 1)->update(['approver_id' => self::SUPERADMIN]);
        $id = $this->lpj();

        $this->assertSame(200, $this->respond('approve', self::SUPERADMIN, [], 'lpj', $id)->getStatusCode());
        $this->assertDatabaseHas('approval_logs', [
            'approvable_id' => $id, 'approver_id' => self::SUPERADMIN, 'acted_by_id' => null, 'action' => 'approved', 'step_order' => 1,
        ]);
    }

    public function test_an_ordinary_approver_is_not_slowed_down_by_the_guard(): void
    {
        $id = $this->lpj();

        $this->assertSame(200, $this->respond('approve', self::MANAGER, [], 'lpj', $id)->getStatusCode());
        $this->assertSame(200, $this->respond('approve', self::FINANCE, [], 'lpj', $id)->getStatusCode());
        $this->assertSame('approved', Lpj::findOrFail($id)->status);
    }

    public function test_an_invalid_transfer_date_stops_the_approval(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review');

        try {
            $this->respond('approve', self::FINANCE, ['transfer_date' => 'bukan tanggal'], 'lpj', $id);
            $this->fail('Tanggal rusak seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('transfer_date', $e->errors());
        }

        $this->assertSame('in_review', Lpj::findOrFail($id)->status);
        $this->assertSame(0, DB::table('approval_logs')->count());
    }

    public function test_someone_who_is_not_the_active_approver_cannot_approve(): void
    {
        $id = $this->lpj();

        foreach ([self::FINANCE, self::OUTSIDER, self::OWNER] as $who) {
            $response = $this->respond('approve', $who, ['transfer_date' => '2026-10-23'], 'lpj', $id);

            $this->assertSame(403, $response->getStatusCode(), "pengguna $who");
        }

        $lpj = Lpj::findOrFail($id);
        $this->assertSame('pending', $lpj->status);
        $this->assertNull($lpj->transfer_date);
        $this->assertSame(0, DB::table('approval_logs')->count());
    }

    public function test_an_already_processed_lpj_cannot_be_approved_again(): void
    {
        $id = $this->lpj(step: 2, status: 'approved');

        $this->assertSame(422, $this->respond('approve', self::FINANCE, [], 'lpj', $id)->getStatusCode());
        $this->assertSame(422, $this->respond('reject', self::FINANCE, [], 'lpj', $id)->getStatusCode());
    }

    // ── tolak ─────────────────────────────────────────────────────────────────

    public function test_rejecting_closes_the_lpj_and_tells_the_owner_why(): void
    {
        $id = $this->lpj();

        $this->assertSame(200, $this->respond('reject', self::MANAGER, ['notes' => 'Nota hotel belum ada'], 'lpj', $id)->getStatusCode());

        $this->assertSame('rejected', Lpj::findOrFail($id)->status);
        $this->assertDatabaseHas('approval_logs', [
            'approvable_type' => Lpj::class, 'approvable_id' => $id, 'action' => 'rejected', 'notes' => 'Nota hotel belum ada',
        ]);
        $this->assertSame('Pengajuan LPJ Ditolak', DB::table('notifications')->where('employee_id', self::OWNER)->value('title'));
    }

    public function test_the_reason_for_rejecting_is_optional(): void
    {
        $id = $this->lpj();

        $this->assertSame(200, $this->respond('reject', self::MANAGER, [], 'lpj', $id)->getStatusCode());
        $this->assertSame('rejected', Lpj::findOrFail($id)->status);
    }

    public function test_someone_who_is_not_the_active_approver_cannot_reject(): void
    {
        $id = $this->lpj();

        $this->assertSame(403, $this->respond('reject', self::FINANCE, [], 'lpj', $id)->getStatusCode());
        $this->assertSame('pending', Lpj::findOrFail($id)->status);
    }

    // ── simpan tanggal transfer ───────────────────────────────────────────────

    public function test_finance_can_save_the_transfer_date_without_approving(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review');

        $response = $this->respond('saveLpjTransferDate', self::FINANCE, ['transfer_date' => '2026-10-23'], $id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('2026-10-23', $response->getData(true)['data']['transfer_date']);
        $lpj = Lpj::findOrFail($id);
        $this->assertSame('2026-10-23', $lpj->transfer_date->toDateString());
        $this->assertSame('in_review', $lpj->status, 'belum menyetujui');
        $this->assertSame(0, DB::table('approval_logs')->count());
    }

    public function test_saving_again_replaces_the_date(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review', transferDate: '2026-10-20');

        $this->respond('saveLpjTransferDate', self::FINANCE, ['transfer_date' => '2026-10-25'], $id);

        $this->assertSame('2026-10-25', Lpj::findOrFail($id)->transfer_date->toDateString());
    }

    public function test_only_the_date_is_kept_when_a_time_comes_along(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review');

        $this->respond('saveLpjTransferDate', self::FINANCE, ['transfer_date' => '2026-10-23T15:45:00'], $id);

        $this->assertSame('2026-10-23', Lpj::findOrFail($id)->transfer_date->toDateString());
        $this->assertOnlyTheDateIsStored($id, '2026-10-23');
    }

    public function test_the_transfer_date_is_required_to_save(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review');

        try {
            $this->respond('saveLpjTransferDate', self::FINANCE, [], $id);
            $this->fail('Tanggal kosong seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame(['Isi tanggal transfer dulu.'], $e->errors()['transfer_date']);
        }
    }

    public function test_an_invalid_transfer_date_is_rejected_when_saving(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review');

        $this->expectException(ValidationException::class);

        $this->respond('saveLpjTransferDate', self::FINANCE, ['transfer_date' => 'bukan tanggal'], $id);
    }

    public function test_nobody_else_can_save_the_transfer_date(): void
    {
        $atFinance = $this->lpj(step: 2, status: 'in_review');
        $atManager = $this->lpj(step: 1);

        foreach ([
            'manager yang bukan finance' => [self::MANAGER, $atManager],
            'finance bukan di step aktif' => [self::FINANCE, $atManager],
            'pemohon' => [self::OWNER, $atFinance],
            'orang lain' => [self::OUTSIDER, $atFinance],
            'approver non-finance di LPJ lain' => [self::MANAGER, $atFinance],
        ] as $label => [$who, $lpj]) {
            $response = $this->respond('saveLpjTransferDate', $who, ['transfer_date' => '2026-10-23'], $lpj);

            $this->assertSame(403, $response->getStatusCode(), $label);
        }

        $this->assertSame(0, DB::table('lpjs')->whereNotNull('transfer_date')->count());
    }

    public function test_the_transfer_date_cannot_be_saved_after_the_lpj_is_processed(): void
    {
        foreach (['approved', 'rejected'] as $status) {
            $id = $this->lpj(step: 2, status: $status);

            $this->assertSame(422, $this->respond('saveLpjTransferDate', self::FINANCE, ['transfer_date' => '2026-10-23'], $id)->getStatusCode(), $status);
        }

        $this->assertSame(0, DB::table('lpjs')->whereNotNull('transfer_date')->count());
    }

    public function test_the_superadmin_can_save_the_date_for_the_finance_step(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review');

        $this->assertSame(200, $this->respond('saveLpjTransferDate', self::SUPERADMIN, ['transfer_date' => '2026-10-23'], $id)->getStatusCode());
        $this->assertNotNull(Lpj::findOrFail($id)->transfer_date);
    }

    // ── edit tabel pengeluaran oleh finance ───────────────────────────────────

    public function test_finance_edits_the_table_adding_changing_and_removing_rows(): void
    {
        Storage::fake('public');
        [$id, $parkir, $makan] = $this->lpjWithItems();

        $response = $this->respond('editLpjItems', self::FINANCE, [
            'items' => [
                ['id' => $parkir, 'kategori' => 'transport', 'uraian' => 'Parkir bandara', 'satuan' => 'hari', 'volume' => 2, 'realisasi' => 20000, 'keterangan' => 'Sesuai nota'],
                ['kategori' => 'operasional', 'uraian' => 'Tol', 'realisasi' => 35000, 'bukti_file' => UploadedFile::fake()->image('tol.jpg')],
                // Makan tidak dikirim, jadi terhapus.
            ],
            'notes' => 'Sesuai nota',
        ], $id);

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true)['data'];
        $this->assertTrue($data['changed']);
        $this->assertEquals(55000, $data['total_realisasi']);
        $this->assertEquals(145000, $data['sisa']);
        $this->assertSame(['Parkir bandara', 'Tol'], array_column($data['items'], 'uraian'));
        $this->assertNotNull($data['items'][1]['bukti_url']);

        $this->assertDatabaseMissing('lpj_items', ['id' => $makan]);
        $this->assertCount(1, Storage::disk('public')->files('lpj-bukti'));

        $lpj = Lpj::findOrFail($id);
        $this->assertSame('in_review', $lpj->status, 'belum menyetujui');
        $this->assertSame(0, DB::table('approval_logs')->count());
        $this->assertDatabaseHas('lpj_revisions', ['lpj_id' => $id, 'editor_id' => self::FINANCE, 'notes' => 'Sesuai nota']);
        $this->assertSame('Rincian LPJ Diubah Finance', DB::table('notifications')->where('employee_id', self::OWNER)->value('title'));
    }

    public function test_the_detail_offers_editing_only_to_active_finance_and_lists_revisions(): void
    {
        [$id, $parkir, $makan] = $this->lpjWithItems();

        $this->assertTrue($this->invoke('show', self::FINANCE, [], 'lpj', $id)['data']['can_edit_items']);
        $this->assertFalse($this->invoke('show', self::MANAGER, [], 'lpj', $id)['data']['can_edit_items']);
        $this->assertFalse($this->invoke('show', self::OWNER, [], 'lpj', $id)['data']['can_edit_items']);

        $this->respond('editLpjItems', self::FINANCE, ['items' => [
            ['id' => $parkir, 'kategori' => 'transport', 'uraian' => 'Parkir', 'realisasi' => 20000],
            ['id' => $makan, 'kategori' => 'meal', 'uraian' => 'Makan', 'realisasi' => 50000],
        ]], $id);

        $data = $this->invoke('show', self::OWNER, [], 'lpj', $id)['data'];
        $this->assertEquals(50000, $data['items'][0]['anggaran']);
        $this->assertCount(1, $data['revisions']);
        $this->assertSame('Fina Keuangan', $data['revisions'][0]['editor']);
        $this->assertEquals(120000, $data['revisions'][0]['total_before']);
        $this->assertEquals(70000, $data['revisions'][0]['total_after']);
        $this->assertSame('changed', $data['revisions'][0]['changes'][0]['kind']);
    }

    public function test_an_edit_with_no_difference_leaves_no_trace(): void
    {
        [$id, $parkir, $makan] = $this->lpjWithItems();

        $response = $this->respond('editLpjItems', self::FINANCE, ['items' => [
            ['id' => $parkir, 'kategori' => 'transport', 'uraian' => 'Parkir', 'realisasi' => 70000],
            ['id' => $makan, 'kategori' => 'meal', 'uraian' => 'Makan', 'realisasi' => 50000],
        ]], $id);

        $this->assertFalse($response->getData(true)['data']['changed']);
        $this->assertSame(0, DB::table('lpj_revisions')->count());
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_nobody_else_can_edit_the_table(): void
    {
        [$atFinance, $parkir] = $this->lpjWithItems();
        $body = ['items' => [['id' => $parkir, 'kategori' => 'transport', 'uraian' => 'Parkir', 'realisasi' => 1]]];

        foreach ([
            'manager yang bukan finance' => self::MANAGER,
            'pemohon' => self::OWNER,
            'orang lain' => self::OUTSIDER,
        ] as $label => $who) {
            $this->assertSame(403, $this->respond('editLpjItems', $who, $body, $atFinance)->getStatusCode(), $label);
        }

        $this->assertEquals(70000, DB::table('lpj_items')->where('id', $parkir)->value('realisasi'));
        $this->assertSame(0, DB::table('lpj_revisions')->count());
    }

    public function test_finance_cannot_edit_an_lpj_that_is_not_at_the_finance_step_or_is_processed(): void
    {
        $atManager = $this->lpj(step: 1);
        $done = $this->lpj(step: 2, status: 'approved');
        $body = ['items' => [['id' => 1, 'kategori' => 'meal', 'uraian' => 'X', 'realisasi' => 1]]];

        $this->assertSame(403, $this->respond('editLpjItems', self::FINANCE, $body, $atManager)->getStatusCode());
        $this->assertSame(422, $this->respond('editLpjItems', self::FINANCE, $body, $done)->getStatusCode());
    }

    public function test_the_superadmin_can_edit_on_behalf_of_finance_and_it_is_logged_as_finance(): void
    {
        [$id, $parkir] = $this->lpjWithItems();

        $response = $this->respond('editLpjItems', self::SUPERADMIN, ['items' => [
            ['id' => $parkir, 'kategori' => 'transport', 'uraian' => 'Parkir', 'realisasi' => 20000],
        ]], $id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertDatabaseHas('lpj_revisions', ['lpj_id' => $id, 'editor_id' => self::FINANCE]);
    }

    public function test_rows_of_another_lpj_are_refused(): void
    {
        [$id] = $this->lpjWithItems();
        [, $foreign] = $this->lpjWithItems();

        $response = $this->respond('editLpjItems', self::FINANCE, ['items' => [
            ['id' => $foreign, 'kategori' => 'meal', 'uraian' => 'X', 'realisasi' => 1],
        ]], $id);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertEquals(70000, DB::table('lpj_items')->where('id', $foreign)->value('realisasi'));
    }

    public function test_every_row_needs_a_category_a_description_and_a_valid_amount(): void
    {
        [$id, $parkir] = $this->lpjWithItems();

        foreach ([
            'items.0.realisasi' => ['kategori' => 'transport', 'uraian' => 'Parkir', 'realisasi' => -1],
            'items.0.kategori' => ['kategori' => 'bukan-kategori', 'uraian' => 'Parkir', 'realisasi' => 1],
            'items.0.uraian' => ['kategori' => 'transport', 'uraian' => '', 'realisasi' => 1],
        ] as $errorKey => $row) {
            try {
                $this->respond('editLpjItems', self::FINANCE, ['items' => [['id' => $parkir] + $row]], $id);
                $this->fail("Baris tidak sah seharusnya ditolak: $errorKey");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($errorKey, $e->errors());
            }
        }

        $this->assertEquals(70000, DB::table('lpj_items')->where('id', $parkir)->value('realisasi'));
    }

    public function test_an_lpj_cannot_be_emptied(): void
    {
        [$id] = $this->lpjWithItems();

        $this->expectException(ValidationException::class);

        $this->respond('editLpjItems', self::FINANCE, ['items' => []], $id);
    }

    // ── dana transfer (finance) ───────────────────────────────────────────────

    public function test_finance_records_the_transferred_money_without_touching_the_realisation(): void
    {
        Storage::fake('public');
        [$id] = $this->lpjWithItems();

        $response = $this->respond('editLpjDisbursements', self::FINANCE, ['disbursements' => [
            ['transferred_at' => '2026-12-10', 'amount' => 150000, 'notes' => 'Transfer pertama', 'proof_file' => UploadedFile::fake()->image('tf.jpg')],
            ['transferred_at' => '2026-12-12', 'amount' => 50000],
        ]], $id);

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true)['data'];
        $this->assertEquals(200000, $data['total']);
        $this->assertSame(['2026-12-10', '2026-12-12'], array_column($data['disbursements'], 'transferred_at'));
        $this->assertTrue($data['disbursements'][0]['proof_is_image']);
        $this->assertNull($data['disbursements'][1]['proof_url']);
        $this->assertCount(1, Storage::disk('public')->files('lpj-transfer-bukti'));
        $this->assertSame(self::FINANCE, (int) DB::table('lpj_disbursements')->value('recorded_by'));

        $this->assertEquals(120000, DB::table('lpjs')->where('id', $id)->value('total_realisasi'), 'realisasi pengaju tetap');
        $this->assertSame('in_review', Lpj::findOrFail($id)->status, 'belum menyetujui');
    }

    public function test_saving_the_disbursements_again_updates_adds_and_removes_rows(): void
    {
        Storage::fake('public');
        [$id] = $this->lpjWithItems();
        $this->respond('editLpjDisbursements', self::FINANCE, ['disbursements' => [
            ['transferred_at' => '2026-12-10', 'amount' => 150000, 'proof_file' => UploadedFile::fake()->image('tf.jpg')],
            ['transferred_at' => '2026-12-12', 'amount' => 50000],
        ]], $id);
        [$first, $second] = DB::table('lpj_disbursements')->orderBy('id')->pluck('id')->all();

        $data = $this->respond('editLpjDisbursements', self::FINANCE, ['disbursements' => [
            ['id' => $first, 'transferred_at' => '2026-12-11', 'amount' => 175000],
            ['transferred_at' => '2026-12-13', 'amount' => 25000],
        ]], $id)->getData(true)['data'];

        $this->assertDatabaseMissing('lpj_disbursements', ['id' => $second]);
        $this->assertSame('2026-12-11', $data['disbursements'][0]['transferred_at']);
        $this->assertNotNull($data['disbursements'][0]['proof_url'], 'bukti lama tetap bila tidak diganti');
        $this->assertEquals(200000, $data['total']);

        $this->respond('editLpjDisbursements', self::FINANCE, ['disbursements' => []], $id);
        $this->assertSame(0, DB::table('lpj_disbursements')->count());
        $this->assertCount(0, Storage::disk('public')->files('lpj-transfer-bukti'), 'bukti ikut terhapus');
    }

    public function test_the_detail_lists_disbursements_only_for_active_finance(): void
    {
        [$id] = $this->lpjWithItems();
        $this->respond('editLpjDisbursements', self::FINANCE, ['disbursements' => [
            ['transferred_at' => '2026-12-10', 'amount' => 150000],
        ]], $id);

        $finance = $this->invoke('show', self::FINANCE, [], 'lpj', $id)['data'];
        $this->assertTrue($finance['can_edit_disbursements']);
        $this->assertCount(1, $finance['disbursements']);
        $this->assertEquals(150000, $finance['disbursements'][0]['amount']);
        $this->assertSame('Transportasi', $finance['categories']['transport']);

        $manager = $this->invoke('show', self::MANAGER, [], 'lpj', $id)['data'];
        $this->assertFalse($manager['can_edit_disbursements']);
        $this->assertSame([], $manager['disbursements']);
        $this->assertSame([], $manager['categories']);
    }

    public function test_nobody_but_active_finance_records_disbursements(): void
    {
        [$id] = $this->lpjWithItems();

        foreach ([self::MANAGER, self::OWNER, self::OUTSIDER] as $who) {
            $response = $this->respond('editLpjDisbursements', $who, ['disbursements' => [
                ['transferred_at' => '2026-12-10', 'amount' => 1],
            ]], $id);
            $this->assertSame(403, $response->getStatusCode(), "employee $who");
        }

        DB::table('lpjs')->where('id', $id)->update(['status' => 'approved']);
        $this->assertSame(422, $this->respond('editLpjDisbursements', self::FINANCE, ['disbursements' => []], $id)->getStatusCode());
        $this->assertSame(0, DB::table('lpj_disbursements')->count());
    }

    public function test_a_disbursement_row_of_another_lpj_cannot_be_changed(): void
    {
        [$id] = $this->lpjWithItems();
        $other = $this->lpj(step: 2, status: 'in_review');
        $foreign = DB::table('lpj_disbursements')->insertGetId([
            'lpj_id' => $other, 'transferred_at' => '2026-12-01', 'amount' => 10000, 'sort_order' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->respond('editLpjDisbursements', self::FINANCE, ['disbursements' => [
            ['id' => $foreign, 'transferred_at' => '2026-12-10', 'amount' => 99],
        ]], $id);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertEquals(10000, DB::table('lpj_disbursements')->where('id', $foreign)->value('amount'));
    }

    public function test_every_disbursement_row_needs_a_date_and_an_amount(): void
    {
        [$id] = $this->lpjWithItems();

        $this->expectException(ValidationException::class);

        $this->respond('editLpjDisbursements', self::FINANCE, ['disbursements' => [['amount' => 5]]], $id);
    }

    // ── monitor (superadmin) ──────────────────────────────────────────────────

    public function test_the_monitor_lists_lpjs_with_their_own_approval_chain(): void
    {
        $id = $this->lpj(step: 2, status: 'in_review');
        $this->log($id, self::MANAGER, 'approved', 1);

        $rows = $this->invoke('monitor', self::SUPERADMIN, ['type' => 'lpj'])['data'];

        $this->assertCount(1, $rows);
        $this->assertSame('lpj', $rows[0]['type']);
        $this->assertSame('LPJ', $rows[0]['type_label']);
        $this->assertSame(2, $rows[0]['total_steps']);
        $this->assertSame(['Budi Atasan', 'Fina Keuangan'], array_column($rows[0]['chain'], 'approver_name'));
        $this->assertSame(['approved', 'waiting'], array_column($rows[0]['chain'], 'action'));
    }

    // ── rute ──────────────────────────────────────────────────────────────────

    public function test_the_routes_exist_behind_sanctum_and_resolve_to_the_right_actions(): void
    {
        foreach ([
            ['GET', 'api/approvals/lpj/12', 'show'],
            ['POST', 'api/approvals/lpj/12/approve', 'approve'],
            ['POST', 'api/approvals/lpj/12/reject', 'reject'],
            ['POST', 'api/approvals/lpj/12/transfer-date', 'saveLpjTransferDate'],
            ['POST', 'api/approvals/lpj/12/items', 'editLpjItems'],
            ['POST', 'api/approvals/lpj/12/disbursements', 'editLpjDisbursements'],
            ['POST', 'api/approvals/budget/12/items', 'editBudgetItems'],
            ['GET', 'api/approvals/lpj/12/excel-link', 'lpjExcelLink'],
        ] as [$method, $uri, $action]) {
            $route = Route::getRoutes()->match(Request::create('/'.$uri, $method));

            $this->assertSame(ApprovalController::class.'@'.$action, $route->getActionName(), "$method $uri");
            $this->assertContains('auth:sanctum', $route->gatherMiddleware(), "$method $uri harus butuh login");
        }
    }

    public function test_the_transfer_date_route_only_takes_a_numeric_id(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        Route::getRoutes()->match(Request::create('/api/approvals/lpj/abc/transfer-date', 'POST'));
    }

    public function test_the_excel_link_route_only_takes_a_numeric_id(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        Route::getRoutes()->match(Request::create('/api/approvals/lpj/abc/excel-link', 'GET'));
    }

    public function test_the_signed_download_route_is_public_but_requires_a_signature(): void
    {
        $route = Route::getRoutes()->match(Request::create('/files/lpj/12/excel', 'GET'));

        $this->assertSame(ApprovalController::class.'@lpjExcelFromLink', $route->getActionName());
        $this->assertContains('signed:relative', $route->gatherMiddleware());
        $this->assertNotContains('auth:sanctum', $route->gatherMiddleware(), 'dibuka di browser tanpa token API');
    }

    // ── bantuan ───────────────────────────────────────────────────────────────

    private function person(int $id, string $name, string $position, string $role = 'employee'): void
    {
        DB::table('employees')->insert([
            'id' => $id, 'full_name' => $name, 'email' => "e{$id}@example.test", 'password' => 'x',
            'position' => $position, 'role' => $role, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Rantai approver LPJ milik $employeeId: urutan array = urutan step. */
    private function chain(int $employeeId, array $approverIds): void
    {
        foreach ($approverIds as $index => $approverId) {
            DB::table('employee_approvers')->insert([
                'employee_id' => $employeeId, 'request_type' => 'lpj', 'step_order' => $index + 1,
                'approver_id' => $approverId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function lpj(int $step = 1, string $status = 'pending', ?string $catatan = null, ?string $transferDate = null): int
    {
        $budget = DB::table('budget_requests')->insertGetId([
            'employee_id' => self::OWNER, 'title' => 'Perjalanan Surabaya', 'status' => 'approved', 'total_amount' => 200000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('lpjs')->insertGetId([
            'budget_request_id' => $budget, 'employee_id' => self::OWNER, 'total_anggaran' => 200000,
            'total_realisasi' => 0, 'sisa' => 200000, 'status' => $status, 'current_step' => $step,
            'catatan' => $catatan, 'transfer_date' => $transferDate, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** LPJ di step finance dengan dua item: parkir (anggaran 50rb, realisasi 70rb) dan makan (50rb/50rb). */
    private function lpjWithItems(): array
    {
        $id = $this->lpj(step: 2, status: 'in_review');
        DB::table('lpjs')->where('id', $id)->update(['total_realisasi' => 120000, 'sisa' => 80000]);
        $parkir = DB::table('lpj_items')->insertGetId([
            'lpj_id' => $id, 'uraian' => 'Parkir', 'kategori' => 'transport', 'anggaran' => 50000, 'realisasi' => 70000,
            'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $makan = DB::table('lpj_items')->insertGetId([
            'lpj_id' => $id, 'uraian' => 'Makan', 'kategori' => 'meal', 'anggaran' => 50000, 'realisasi' => 50000,
            'sort_order' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$id, $parkir, $makan];
    }

    private function log(int $lpjId, int $approverId, string $action, int $step, ?string $notes = null): void
    {
        DB::table('approval_logs')->insert([
            'approvable_type' => Lpj::class, 'approvable_id' => $lpjId, 'approver_id' => $approverId,
            'action' => $action, 'step_order' => $step, 'notes' => $notes,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Kolom tanggal tidak boleh membawa jam dari isian (sqlite menambahkan 00:00:00, MySQL memotongnya). */
    private function assertOnlyTheDateIsStored(int $lpjId, string $date): void
    {
        $stored = (string) DB::table('lpjs')->where('id', $lpjId)->value('transfer_date');

        $this->assertSame($date, substr($stored, 0, 10));
        $this->assertStringNotContainsString('15:45', $stored, 'jam dari isian tidak ikut tersimpan');
    }

    /** Path dan query tautan, tanpa host (tes memanggil aplikasi langsung). */
    private function pathOf(string $url): string
    {
        $parts = parse_url($url);

        return $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    private function canSet(int $as, int $lpjId): bool
    {
        return $this->invoke('show', $as, [], 'lpj', $lpjId)['data']['can_set_transfer_date'];
    }

    private function respond(string $method, int $as, array $body, ...$args): JsonResponse
    {
        $request = Request::create('/api/approvals', 'POST', $body);
        $request->setUserResolver(fn () => Employee::findOrFail($as));

        return (new ApprovalController())->{$method}($request, ...$args);
    }

    private function invoke(string $method, int $as, array $query = [], ...$args): array
    {
        $request = Request::create('/api/approvals', 'GET', $query);
        $request->setUserResolver(fn () => Employee::findOrFail($as));

        return (new ApprovalController())->{$method}($request, ...$args)->getData(true);
    }
}
