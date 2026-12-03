<?php

namespace Tests\Feature;

use App\Services\HolidayImportCandidates;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tests\Unit\OnlineHolidayCalendarProviderTest;

/**
 * Import hari libur dua langkah: preview (SKB resmi, atau kalender online bila SKB belum dicatat)
 * lalu simpan hanya baris yang dicentang HR.
 */
class HolidayImportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('holidays');
        Schema::dropIfExists('employees');

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('full_name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('admin');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->date('date');
            $table->string('name');
            $table->boolean('is_national')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'date']);
        });

        DB::table('employees')->insert([
            'id' => 1,
            'company_id' => 10,
            'full_name' => 'Admin',
            'email' => 'admin@example.test',
            'password' => 'secret',
            'role' => 'admin',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        config(['services.holiday_calendar.ics_url' => 'https://calendar.example.test/holidays.ics']);
    }

    public function test_official_year_preselects_national_holidays_but_not_collective_leave_or_saved_dates(): void
    {
        Http::fake();
        $this->insertHoliday('2027-01-01', 'Tahun Baru');
        $this->insertHoliday('2027-12-24', 'Cuti Bersama Natal');

        $preview = app(HolidayImportCandidates::class)->forYear(10, 2027);
        $items = collect($preview['items'])->keyBy('date');

        $this->assertSame('official', $preview['source']);
        $this->assertStringContainsString('1205 Tahun 2026', $preview['reference']);
        $this->assertCount(26, $items);
        $this->assertSame(18, $items->where('category', 'national')->count());
        $this->assertSame(8, $items->where('category', 'collective')->count());

        $this->assertTrue($items['2027-03-10']['checked']);
        $this->assertTrue($items['2027-12-26']['checked']);
        $this->assertFalse($items['2027-03-09']['checked']);
        $this->assertFalse($items['2027-01-01']['checked']);
        $this->assertSame('Tahun Baru', $items['2027-01-01']['existing_name']);
        $this->assertSame('Cuti Bersama Natal', $items['2027-12-24']['existing_name']);
        $this->assertSame(array_values($items->keys()->sort()->all()), $items->keys()->all());

        Http::assertNothingSent();
    }

    public function test_year_without_skb_falls_back_to_the_online_calendar(): void
    {
        Http::fake(['calendar.example.test/*' => Http::response(OnlineHolidayCalendarProviderTest::ICS)]);

        $preview = app(HolidayImportCandidates::class)->forYear(10, 2028);
        $items = collect($preview['items'])->keyBy('date');

        $this->assertSame('online', $preview['source']);
        $this->assertTrue($items['2028-01-01']['checked']);
        $this->assertTrue($items['2028-05-05']['checked']);
        $this->assertFalse($items['2028-01-25']['checked']);
        $this->assertFalse($items['2028-04-16']['checked']);
    }

    public function test_preview_page_lists_the_official_dates(): void
    {
        $this->withoutMiddleware();
        $this->useBareAdminLayout();
        session(['admin_id' => 1]);

        $this->get(route('admin.holidays.import-preview', ['year' => 2027]))
            ->assertOk()
            ->assertSee('Sumber: SKB resmi.')
            ->assertSee('Isra Mikraj Nabi Muhammad SAW 1449 Hijriah')
            ->assertSee('Cuti Bersama Idul Fitri 1448 Hijriah');
    }

    public function test_preview_returns_to_the_list_when_the_online_calendar_fails(): void
    {
        $this->withoutMiddleware();
        session(['admin_id' => 1]);
        Http::fake(['calendar.example.test/*' => Http::response('', 503)]);

        $this->get(route('admin.holidays.import-preview', ['year' => 2029]))
            ->assertRedirect(route('admin.holidays.index', ['year' => 2029]))
            ->assertSessionHas('error');

        $this->assertSame(0, DB::table('holidays')->count());
    }

    public function test_preview_returns_to_the_list_when_the_online_calendar_has_no_dates_for_the_year(): void
    {
        $this->withoutMiddleware();
        session(['admin_id' => 1]);
        Http::fake(['calendar.example.test/*' => Http::response(OnlineHolidayCalendarProviderTest::ICS)]);

        $this->get(route('admin.holidays.import-preview', ['year' => 2031]))
            ->assertRedirect(route('admin.holidays.index', ['year' => 2031]))
            ->assertSessionHas('error');
    }

    public function test_saves_only_checked_rows_with_the_names_hr_typed(): void
    {
        $this->withoutMiddleware();
        session(['admin_id' => 1]);
        $this->insertHoliday('2027-01-01', 'Nama Lama');

        $this->post(route('admin.holidays.import-national'), [
            'year' => 2027,
            'items' => [
                ['date' => '2027-01-01', 'name' => 'Tahun Baru 2027 Masehi', 'selected' => '1'],
                ['date' => '2027-03-09', 'name' => 'Cuti Bersama Idul Fitri 1448 Hijriah'],
                ['date' => '2027-12-24', 'name' => '  Cuti Bersama Natal  ', 'selected' => '1'],
            ],
        ])->assertRedirect(route('admin.holidays.index', ['year' => 2027]))
            ->assertSessionHas('success');

        $this->assertSame(
            ['2027-01-01' => 'Tahun Baru 2027 Masehi', '2027-12-24' => 'Cuti Bersama Natal'],
            DB::table('holidays')->where('company_id', 10)->orderBy('date')->get()
                ->mapWithKeys(fn ($h) => [substr($h->date, 0, 10) => $h->name])->all(),
        );
    }

    public function test_rejects_rows_outside_the_year_or_without_a_name_and_saves_nothing(): void
    {
        $this->withoutMiddleware();
        session(['admin_id' => 1]);

        foreach ([
            [['date' => '2027-05-01', 'name' => 'Hari Buruh', 'selected' => '1'], ['date' => '2028-01-01', 'name' => 'Tahun Baru', 'selected' => '1']],
            [['date' => '2027-05-01', 'name' => ' ', 'selected' => '1']],
            [['date' => '2027-05-01', 'name' => 'Hari Buruh']],
        ] as $items) {
            $this->from(route('admin.holidays.import-preview', ['year' => 2027]))
                ->post(route('admin.holidays.import-national'), ['year' => 2027, 'items' => $items])
                ->assertRedirect(route('admin.holidays.import-preview', ['year' => 2027]))
                ->assertSessionHas('error');
        }

        $this->assertSame(0, DB::table('holidays')->count());
    }

    /** Layout admin asli butuh data dari middleware; untuk test cukup bagian konten halaman. */
    private function useBareAdminLayout(): void
    {
        $dir = sys_get_temp_dir().'/hris-test-views-'.getmypid();
        @mkdir($dir.'/admin/layouts', 0777, true);
        file_put_contents($dir.'/admin/layouts/app.blade.php', "@yield('content')");
        app('view')->getFinder()->prependLocation($dir);
        app('view')->getFinder()->flush();
    }

    private function insertHoliday(string $date, string $name): void
    {
        DB::table('holidays')->insert([
            'company_id' => 10, 'date' => $date, 'name' => $name, 'is_national' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
