<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\PayrollRunDetail;
use App\Support\PayslipLhpFineLines;
use Tests\TestCase;

class PayslipLhpFineLinesTest extends TestCase
{
    private function lhpFine(array $lines): array
    {
        return [
            'id' => null,
            'name' => 'Denda Keterlambatan LHP',
            'type' => 'deduction',
            'amount' => 50000 * count($lines),
            'lines' => $lines,
        ];
    }

    private function line(?string $number, string $city = 'Wonorejo'): array
    {
        return [
            'report_id' => 163,
            'surat_tugas_no' => $number,
            'date' => '2026-12-16',
            'date_label' => '16 Des 2026',
            'description' => 'LHP ke '.$city.' dikumpulkan setelah batas',
            'evidence' => 'Batas 15 Des 2026, dikumpulkan 16 Des 2026',
            'amount' => 50000,
        ];
    }

    public function test_each_late_lhp_becomes_one_line_with_its_assignment_letter(): void
    {
        $lines = PayslipLhpFineLines::forComponent($this->lhpFine([
            $this->line('101/ST-ATC/XI/2026'),
            $this->line(null, 'Surabaya'),
        ]));

        $this->assertSame([
            'ST 101/ST-ATC/XI/2026 · LHP ke Wonorejo · Batas 15 Des 2026, dikumpulkan 16 Des 2026',
            'Tanpa no. surat tugas · LHP ke Surabaya · Batas 15 Des 2026, dikumpulkan 16 Des 2026',
        ], $lines);
    }

    public function test_other_deductions_and_old_runs_without_lines_get_nothing(): void
    {
        $this->assertSame([], PayslipLhpFineLines::forComponent(null));
        $this->assertSame([], PayslipLhpFineLines::forComponent(['name' => 'Denda Keterlambatan', 'lines' => [$this->line('X')]]));
        $this->assertSame([], PayslipLhpFineLines::forComponent(['name' => 'Denda Keterlambatan LHP', 'amount' => 50000]));
    }

    public function test_lines_from_runs_that_never_stored_the_number_do_not_claim_there_is_none(): void
    {
        $line = $this->line(null, 'Kabupaten Kendal');
        unset($line['surat_tugas_no'], $line['report_id']);

        $this->assertSame(
            ['LHP ke Kabupaten Kendal · Batas 15 Des 2026, dikumpulkan 16 Des 2026'],
            PayslipLhpFineLines::forComponent($this->lhpFine([$line]))
        );
    }

    public function test_line_without_evidence_falls_back_to_the_submission_date(): void
    {
        $line = $this->line('084/ST-ATC/X/2026');
        unset($line['evidence']);

        $this->assertSame(
            ['ST 084/ST-ATC/X/2026 · LHP ke Wonorejo · dikumpulkan 16 Des 2026'],
            PayslipLhpFineLines::forComponent($this->lhpFine([$line]))
        );
    }

    public function test_the_payslip_pdf_lists_the_letter_number_under_the_lhp_fine(): void
    {
        $employee = new Employee(['employee_code' => 'BE-034', 'full_name' => 'Zaeni', 'position' => 'Teknisi']);
        $employee->setRelation('activePayroll', null);
        $employee->setRelation('department', null);

        $detail = new PayrollRunDetail([
            'basic_salary' => 5000000,
            'total_earning' => 5000000,
            'total_deduction' => 50000,
            'net_salary' => 4950000,
        ]);
        $detail->components = [
            ['name' => 'Gaji Pokok', 'type' => 'earning', 'amount' => 5000000],
            $this->lhpFine([$this->line('101/ST-ATC/XI/2026')]),
        ];
        $detail->setRelation('employee', $employee);
        $detail->setRelation('payrollRun', new PayrollRun(['period' => '2026-12']));

        $html = view('admin.payslips.pdf', [
            'detail' => $detail,
            'company' => new Company(['name' => 'PT Uji']),
            'logoBase64' => null,
            'bpjsData' => [],
            'loanSummary' => null,
        ])->render();

        $this->assertStringContainsString('Denda Keterlambatan LHP', $html);
        $this->assertStringContainsString('ST 101/ST-ATC/XI/2026 · LHP ke Wonorejo', $html);
    }

    public function test_the_app_api_sends_the_lines_with_each_deduction(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/Api/PayslipController.php'));

        $this->assertStringContainsString("'detail_lines' => PayslipLhpFineLines::forComponent(\$comp)", $source);
    }
}
