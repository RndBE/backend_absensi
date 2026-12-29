<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\RequestAttachment;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Saat sinyal putus setelah kiriman masuk, orangnya menekan Kirim lagi. Kiriman ulang dengan
 * nomor `X-Submission-Id` yang sama tidak boleh membuat pengajuan kedua.
 */
class ApiDuplicateSubmissionTest extends TestCase
{
    private const ID = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['request_attachments', 'employee_approvers', 'overtime_requests', 'employees'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->string('employee_code')->unique();
            $t->string('full_name');
            $t->string('email')->unique();
            $t->string('password');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('overtime_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('employee_id');
            $t->date('date');
            $t->string('overtime_type')->default('workday');
            foreach (['pre_shift_duration', 'pre_shift_break', 'post_shift_duration', 'post_shift_break', 'break_duration', 'total_duration'] as $column) {
                $t->integer($column)->nullable();
            }
            $t->text('reason');
            $t->string('status')->default('pending');
            $t->integer('current_step')->default(1);
            $t->timestamps();
        });
        Schema::create('employee_approvers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('employee_id');
            $t->unsignedBigInteger('approver_id');
            $t->string('request_type');
            $t->integer('step_order');
            $t->timestamps();
        });
        Schema::create('request_attachments', function (Blueprint $t) {
            $t->id();
            $t->morphs('attachable');
            $t->string('file_path');
            $t->string('file_name');
            $t->unsignedBigInteger('file_size')->nullable();
            $t->timestamps();
        });

        Storage::fake('public');
        $this->actingAsEmployee(1);
    }

    private function actingAsEmployee(int $number): Employee
    {
        $employee = Employee::create([
            'employee_code' => "EMP-$number",
            'full_name' => "Karyawan $number",
            'email' => "karyawan$number@t.test",
            'password' => Hash::make('secret'),
        ]);
        Sanctum::actingAs($employee);

        return $employee;
    }

    private function submit(?string $id = self::ID, array $changes = [], string $photo = 'foto.jpg'): TestResponse
    {
        return $this->post('/api/overtime/requests', array_merge([
            'date' => '2026-12-22',
            'overtime_type' => 'workday',
            'post_shift_duration' => '120',
            'reason' => 'Setting logger',
            'attachments' => [UploadedFile::fake()->create($photo, 20)],
        ], $changes), array_filter(['Accept' => 'application/json', 'X-Submission-Id' => $id]));
    }

    public function test_resending_the_same_submission_returns_the_first_reply_without_a_second_request(): void
    {
        $first = $this->submit()->assertCreated();
        $second = $this->submit()->assertCreated()->assertHeader('Content-Type', 'application/json');

        $this->assertSame($first->json(), $second->json());
        $this->assertSame(1, OvertimeRequest::count());
        $this->assertSame(1, RequestAttachment::count());
        $this->assertCount(1, Storage::disk('public')->allFiles());
    }

    public function test_same_submission_with_changed_content_is_refused_with_an_explanation(): void
    {
        $this->submit()->assertCreated();

        foreach ([$this->submit(changes: ['reason' => 'Alasan lain']), $this->submit(photo: 'lain.jpg')] as $response) {
            $response->assertStatus(409)
                ->assertJson(['success' => false, 'message' => 'Pengajuan ini sudah terkirim sebelumnya dengan isian yang berbeda. Cek daftar pengajuan Anda.']);
        }
        $this->assertSame(1, OvertimeRequest::count());
    }

    public function test_rejected_submission_can_be_corrected_and_sent_again(): void
    {
        $this->submit(changes: ['reason' => ''])->assertUnprocessable();
        $this->submit()->assertCreated();

        $this->assertSame(1, OvertimeRequest::count());
    }

    public function test_different_forms_and_different_employees_are_recorded_separately(): void
    {
        $this->submit()->assertCreated();
        $this->submit(str_repeat('b', 32))->assertCreated();
        $second = $this->actingAsEmployee(2);
        $this->submit()->assertCreated();

        $this->assertSame(3, OvertimeRequest::count());
        $this->assertSame(1, OvertimeRequest::where('employee_id', $second->id)->count());
    }

    #[DataProvider('unusableIds')]
    public function test_without_a_usable_id_submissions_work_as_before(?string $id): void
    {
        $this->submit($id)->assertCreated();
        $this->submit($id)->assertCreated();

        $this->assertSame(2, OvertimeRequest::count());
    }

    public static function unusableIds(): array
    {
        return ['app versi lama' => [null], 'terlalu pendek' => ['abc'], 'karakter aneh' => [str_repeat('a', 20).'/../']];
    }

    public function test_lock_is_released_after_a_server_error(): void
    {
        Schema::rename('overtime_requests', 'overtime_requests_off');
        $this->submit()->assertStatus(500);
        Schema::rename('overtime_requests_off', 'overtime_requests');

        $this->submit()->assertCreated();
    }

    public function test_every_form_of_the_app_is_protected(): void
    {
        $protected = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('submit.once', $route->gatherMiddleware(), true))
            ->map(fn ($route) => $route->methods()[0].' '.$route->uri())
            ->sort()->values()->all();

        $this->assertSame([
            'POST api/attendance-requests',
            'POST api/budget/requests',
            'POST api/data-change-requests',
            'POST api/leave/requests',
            'POST api/lpj',
            'POST api/overtime/requests',
            'POST api/travel-reports',
            'PUT api/travel-reports/{id}',
        ], $protected);
    }

    public function test_file_cache_used_on_the_server_supports_the_same_protection(): void
    {
        config(['cache.default' => 'file', 'cache.stores.file.path' => $path = storage_path('framework/testing/submission-cache'), 'cache.stores.file.lock_path' => $path]);
        Cache::purge('file');

        try {
            $this->submit()->assertCreated();
            $this->submit()->assertCreated();
            $this->assertSame(1, OvertimeRequest::count());
        } finally {
            app('files')->deleteDirectory($path);
        }
    }
}
