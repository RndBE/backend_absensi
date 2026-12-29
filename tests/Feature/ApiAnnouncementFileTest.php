<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Support\DashboardTimeline;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Foto dan berkas pengumuman di Timeline app: hanya untuk karyawan yang memang melihat pengumumannya. */
class ApiAnnouncementFileTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        foreach (['announcements', 'leave_requests', 'employees', 'departments', 'companies'] as $table) {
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
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('title');
            $table->text('body');
            $table->string('image_path')->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->string('file_mime')->nullable();
            $table->string('link_url')->nullable();
            $table->dateTime('published_at');
            $table->dateTime('expires_at')->nullable();
            $table->boolean('is_pinned')->default(false);
            $table->boolean('is_visible')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        DB::table('companies')->insert([['id' => 1, 'name' => 'PT Satu'], ['id' => 2, 'name' => 'PT Dua']]);
        DB::table('departments')->insert([['id' => 1, 'name' => 'RnD'], ['id' => 2, 'name' => 'HRD']]);
        DB::table('employees')->insert([
            ['id' => 1, 'company_id' => 1, 'department_id' => 1, 'full_name' => 'Budi', 'email' => 'budi@example.test', 'password' => 'x'],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function announcement(array $attributes = []): int
    {
        Storage::disk('local')->put('announcements/foto.jpg', 'isi foto');
        Storage::disk('local')->put('announcements/edaran.pdf', 'isi edaran');

        return DB::table('announcements')->insertGetId(array_merge([
            'company_id' => 1,
            'title' => 'Libur Bersama',
            'body' => 'Kantor tutup.',
            'image_path' => 'announcements/foto.jpg',
            'file_path' => 'announcements/edaran.pdf',
            'file_name' => 'Surat Edaran.pdf',
            'published_at' => now()->subDay(),
        ], $attributes));
    }

    private function actAs(): void
    {
        Sanctum::actingAs(Employee::findOrFail(1));
    }

    public function test_requires_login(): void
    {
        $id = $this->announcement();

        $this->getJson("/api/announcements/$id/image")->assertUnauthorized();
        $this->getJson("/api/announcements/$id/file-link")->assertUnauthorized();
    }

    public function test_timeline_entry_carries_the_id_used_to_fetch_its_files(): void
    {
        $id = $this->announcement();

        $entry = DashboardTimeline::for(Employee::findOrFail(1))['entries'][0];

        $this->assertSame('announcement', $entry['type']);
        $this->assertSame($id, $entry['id']);
    }

    public function test_image_is_served_with_the_api_token(): void
    {
        $this->actAs();
        $id = $this->announcement();

        $response = $this->get("/api/announcements/$id/image")->assertOk();

        $this->assertSame('isi foto', $response->streamedContent());
    }

    public function test_file_link_opens_the_file_until_it_expires(): void
    {
        $this->actAs();
        $id = $this->announcement();

        $data = $this->getJson("/api/announcements/$id/file-link")
            ->assertOk()
            ->assertJsonPath('data.file_name', 'Surat Edaran.pdf')
            ->json('data');
        $signed = parse_url($data['url'], PHP_URL_PATH).'?'.parse_url($data['url'], PHP_URL_QUERY);

        $response = $this->get($signed)->assertOk();
        $this->assertSame('isi edaran', $response->streamedContent());
        $this->assertStringContainsString('Surat Edaran.pdf', $response->headers->get('content-disposition'));

        $this->get("/files/announcements/$id")->assertForbidden();
        $this->get($signed.'x')->assertForbidden();

        Carbon::setTestNow(now()->addMinutes(31));
        $this->get($signed)->assertForbidden();
    }

    public function test_file_link_stops_working_when_the_announcement_is_hidden(): void
    {
        $this->actAs();
        $id = $this->announcement();
        $url = $this->getJson("/api/announcements/$id/file-link")->json('data.url');

        DB::table('announcements')->where('id', $id)->update(['is_visible' => false]);

        $this->get(parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY))->assertNotFound();
    }

    public function test_files_follow_the_same_visibility_as_the_timeline(): void
    {
        $this->actAs();
        $own = $this->announcement(['department_id' => 1]);
        $this->getJson("/api/announcements/$own/image")->assertOk();
        $this->getJson("/api/announcements/$own/file-link")->assertOk();

        $refused = [
            'perusahaan lain' => $this->announcement(['company_id' => 2]),
            'departemen lain' => $this->announcement(['department_id' => 2]),
            'disembunyikan' => $this->announcement(['is_visible' => false]),
            'belum terbit' => $this->announcement(['published_at' => now()->addDays(2)]),
            'tanpa lampiran' => $this->announcement(['image_path' => null, 'file_path' => null]),
            'berkas hilang' => $this->announcement(['image_path' => 'announcements/x.jpg', 'file_path' => 'announcements/x.pdf']),
            'tidak ada' => 9999,
        ];

        foreach ($refused as $why => $id) {
            $this->assertSame(404, $this->getJson("/api/announcements/$id/image")->status(), "foto: $why");
            $this->assertSame(404, $this->getJson("/api/announcements/$id/file-link")->status(), "berkas: $why");
        }
    }
}
