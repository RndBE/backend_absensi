<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\PayrollRunController;
use App\Models\TravelReport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

/**
 * Rincian "Denda Keterlambatan LHP" di payroll menampilkan nomor surat tugas tiap LHP yang kena
 * denda: dari surat tugas yang ditautkan ke anggarannya, cadangannya nomor yang tersimpan di LHP
 * atau anggaran.
 */
class PayrollLhpLetterNumberTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-23 08:00:00');
        config(['services.payroll.lhp_late_penalty_from' => null]);

        foreach (['travel_reports', 'budget_requests', 'assignment_letters'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('assignment_letters', function (Blueprint $table) {
            $table->id();
            $table->string('number')->nullable();
            $table->timestamps();
        });

        Schema::create('budget_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('assignment_letter_id')->nullable();
            $table->string('surat_tugas_no')->nullable();
            $table->string('status')->default('approved');
            $table->timestamps();
        });

        Schema::create('travel_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('budget_request_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('resubmission_of_id')->nullable();
            $table->string('destination_city')->default('Solo');
            $table->string('surat_tugas_no')->nullable();
            $table->date('submission_deadline')->nullable();
            $table->boolean('is_late')->default(true);
            $table->string('status')->default('pending');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function budget(array $attributes = []): int
    {
        return DB::table('budget_requests')->insertGetId($attributes + [
            'employee_id' => 7, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function lateReport(array $attributes = []): TravelReport
    {
        $report = TravelReport::create($attributes + [
            'employee_id' => 7, 'destination_city' => 'Solo', 'submission_deadline' => '2026-06-10', 'is_late' => true,
        ]);
        DB::table('travel_reports')->where('id', $report->id)->update(['created_at' => '2026-06-15 09:00:00']);

        return $report;
    }

    private function lines(): array
    {
        $controller = new PayrollRunController;
        $method = (new ReflectionClass($controller))->getMethod('calculateLhpLatePenalty');
        $method->setAccessible(true);

        return $method->invoke($controller, 7, '2026-06-01', '2026-06-30', 20000.0)['lines'];
    }

    public function test_the_linked_assignment_letter_number_is_shown_on_the_fine_line(): void
    {
        $letter = DB::table('assignment_letters')->insertGetId(['number' => '087/ST-ATC/X/2026', 'created_at' => now(), 'updated_at' => now()]);
        $budget = $this->budget(['assignment_letter_id' => $letter, 'surat_tugas_no' => 'lama-di-anggaran']);
        $report = $this->lateReport(['budget_request_id' => $budget, 'surat_tugas_no' => 'lama-di-lhp']);

        $lines = $this->lines();

        $this->assertCount(1, $lines);
        $this->assertSame('087/ST-ATC/X/2026', $lines[0]['surat_tugas_no'], 'surat tugas yang ditautkan menjadi sumber');
        $this->assertSame($report->id, $lines[0]['report_id']);
        $this->assertSame('LHP ke Solo dikumpulkan setelah batas', $lines[0]['description']);
        $this->assertSame(20000.0, $lines[0]['amount']);
    }

    public function test_it_falls_back_to_the_number_stored_on_the_lhp_then_on_the_budget(): void
    {
        $withBudgetOnly = $this->budget(['surat_tugas_no' => 'ST-ANGGARAN-1']);
        $this->lateReport(['budget_request_id' => $withBudgetOnly, 'destination_city' => 'Kendal']);
        $this->lateReport(['budget_request_id' => $this->budget(['surat_tugas_no' => 'ST-ANGGARAN-2']), 'surat_tugas_no' => 'ST-LHP-2', 'destination_city' => 'Magelang']);

        $byCity = collect($this->lines())->mapWithKeys(
            fn ($line) => [str_replace(['LHP ke ', ' dikumpulkan setelah batas'], '', $line['description']) => $line['surat_tugas_no']]
        )->all();

        $this->assertSame('ST-ANGGARAN-1', $byCity['Kendal']);
        $this->assertSame('ST-LHP-2', $byCity['Magelang']);
    }

    public function test_a_report_without_any_letter_number_still_gets_fined_with_an_empty_number(): void
    {
        $this->lateReport(['destination_city' => 'Tanpa surat']);

        $lines = $this->lines();

        $this->assertCount(1, $lines);
        $this->assertNull($lines[0]['surat_tugas_no']);
    }
}
