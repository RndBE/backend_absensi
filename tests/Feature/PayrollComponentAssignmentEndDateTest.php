<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Form edit penugasan di halaman Komponen Payroll → Karyawan bisa mengisi, mengubah, dan
 * mengosongkan tanggal akhir. Tombol aktif/nonaktif tidak boleh menghapus tanggal akhir.
 */
class PayrollComponentAssignmentEndDateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('employee_payroll_components');
        Schema::create('employee_payroll_components', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('payroll_component_id');
            $table->decimal('amount', 15, 2)->default(0);
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::table('employee_payroll_components')->insert([
            'id' => 1, 'employee_id' => 7, 'payroll_component_id' => 23, 'amount' => 200000,
            'start_date' => '2026-11-01', 'end_date' => null, 'is_active' => true,
        ]);
    }

    private function putAssignment(array $data)
    {
        return $this->withoutMiddleware()
            ->withSession(['admin_id' => 1])
            ->from('/admin/payroll-components/23/employees')
            ->put(route('admin.payroll-components.update-assignment', [23, 1]), $data);
    }

    private function row(): object
    {
        return DB::table('employee_payroll_components')->find(1);
    }

    public function test_edit_form_sets_and_clears_end_date(): void
    {
        $this->putAssignment(['amount' => 200000, 'start_date' => '2026-11-01', 'end_date' => '2026-11-30', 'is_active' => 1])
            ->assertSessionHas('success');
        $this->assertSame('2026-11-30', substr((string) $this->row()->end_date, 0, 10));
        $this->assertSame(1, (int) $this->row()->is_active);

        $this->putAssignment(['amount' => 200000, 'start_date' => '2026-11-01', 'end_date' => '', 'is_active' => 1])
            ->assertSessionHas('success');
        $this->assertNull($this->row()->end_date);
    }

    public function test_toggle_keeps_end_date(): void
    {
        DB::table('employee_payroll_components')->where('id', 1)->update(['end_date' => '2026-11-30']);

        $this->putAssignment(['amount' => 200000, 'is_active' => 0])->assertSessionHas('success');

        $this->assertSame('2026-11-30', substr((string) $this->row()->end_date, 0, 10));
        $this->assertSame(0, (int) $this->row()->is_active);
    }

    public function test_end_date_before_start_date_is_rejected(): void
    {
        $this->putAssignment(['amount' => 200000, 'start_date' => '2026-11-01', 'end_date' => '2026-10-31', 'is_active' => 1])
            ->assertSessionHas('error', 'Tanggal akhir tidak boleh sebelum tanggal mulai.');

        $this->assertNull($this->row()->end_date);
    }
}
