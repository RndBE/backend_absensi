<?php

namespace Tests\Unit;

use App\Support\PayslipBenefits;
use PHPUnit\Framework\TestCase;

class PayslipBenefitKesehatanCapTest extends TestCase
{
    public function test_imported_rate_above_cap_is_limited_to_the_salary_cap(): void
    {
        $benefits = $this->benefitsFor(15_850_000);

        $this->assertSame(480_000.0, $this->kesehatan($benefits));
        $this->assertSame(32_852_040.0, (float) $benefits['total']);
        $this->assertContains(
            ['label' => 'BPJS Kesehatan Perusahaan', 'detail' => '4% x Rp 12.000.000'],
            $benefits['notes']
        );
    }

    public function test_imported_rate_below_cap_is_unchanged(): void
    {
        $this->assertSame(464_255.0, $this->kesehatan($this->benefitsFor(11_606_387)));
    }

    private function kesehatan(array $benefits): float
    {
        return (float) array_column($benefits['items'], 'amount', 'label')['BPJS Kesehatan Perusahaan'];
    }

    private function benefitsFor(int $rate): array
    {
        return PayslipBenefits::from([], [
            ['name' => 'Rate BPJS Kesehatan', 'type' => 'info', 'amount' => $rate],
            ['name' => 'Rate BPJS Ketenagakerjaan', 'type' => 'info', 'amount' => $rate],
        ]);
    }
}
