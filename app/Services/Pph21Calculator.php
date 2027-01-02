<?php

namespace App\Services;

use App\Models\TaxSetting;

class Pph21Calculator
{
    private array $brackets;
    private array $ptkpValues;
    private array $biayaJabatan;
    private array $terMonthly;

    public function __construct(?string $effectiveDate = null)
    {
        $date = $effectiveDate ?? now()->format('Y-m-d');

        $brackets = TaxSetting::getEffective('pph21_brackets', $date);
        $this->brackets = $brackets ? $brackets->value : [
            ['min' => 0, 'max' => 60000000, 'rate' => 5],
            ['min' => 60000000, 'max' => 250000000, 'rate' => 15],
            ['min' => 250000000, 'max' => 500000000, 'rate' => 25],
            ['min' => 500000000, 'max' => 5000000000, 'rate' => 30],
            ['min' => 5000000000, 'max' => null, 'rate' => 35],
        ];

        $ptkp = TaxSetting::getEffective('ptkp_values', $date);
        $this->ptkpValues = $ptkp ? $ptkp->value : ['TK/0' => 54000000];

        $bj = TaxSetting::getEffective('biaya_jabatan', $date);
        $this->biayaJabatan = $bj ? $bj->value : ['percentage' => 5, 'max_monthly' => 500000, 'max_annual' => 6000000];

        $ter = TaxSetting::getEffective('pph21_ter_monthly', $date);
        $this->terMonthly = $ter ? $ter->value : self::defaultTerMonthly();
    }

    /**
     * Hitung PPh 21 bulanan
     *
     * @param float $brutoMonthly Penghasilan bruto bulanan (sudah termasuk tunjangan, lembur, dll)
     * @param string $ptkpStatus Status PTKP (TK/0, K/1, dll)
     * @param string $taxMethod gross | gross_up | nett
     * @param float $bpjsEmployee Total iuran BPJS yang ditanggung karyawan (pengurang)
     * @return array
     */
    public function calculateMonthly(float $brutoMonthly, string $ptkpStatus, string $taxMethod = 'gross', float $bpjsEmployee = 0): array
    {
        return $this->calculateTerMonthly($brutoMonthly, $ptkpStatus, $taxMethod, $bpjsEmployee);
    }

    private function calculateTerMonthly(float $brutoMonthly, string $ptkpStatus, string $taxMethod, float $bpjsEmployee): array
    {
        $ptkpAnnual = $this->ptkpValues[$ptkpStatus] ?? $this->ptkpValues['TK/0'] ?? 54000000;

        $biayaJabatanPct = ($this->biayaJabatan['percentage'] ?? 5) / 100;
        $biayaJabatanMax = $this->biayaJabatan['max_monthly'] ?? 500000;
        $biayaJabatan = min($brutoMonthly * $biayaJabatanPct, $biayaJabatanMax);
        $nettoMonthly = $brutoMonthly - $biayaJabatan - $bpjsEmployee;
        $nettoAnnual = $nettoMonthly * 12;
        $pkp = max($nettoAnnual - $ptkpAnnual, 0);

        $terCategory = $this->terCategoryForPtkp($ptkpStatus);
        $terRate = $this->lookupTerMonthlyRate($brutoMonthly, $terCategory);
        $taxMonthly = round($brutoMonthly * ($terRate / 100), 0);
        $taxAnnualEstimate = $taxMonthly * 12;

        $tunjanganPajak = 0;
        if ($taxMethod === 'gross_up' && $taxMonthly > 0) {
            $tunjanganPajak = $this->grossUpTerIteration($brutoMonthly, $ptkpStatus);
            $brutoWithTunjangan = $brutoMonthly + $tunjanganPajak;
            $biayaJabatan = min($brutoWithTunjangan * $biayaJabatanPct, $biayaJabatanMax);
            $nettoMonthly = $brutoWithTunjangan - $biayaJabatan - $bpjsEmployee;
            $nettoAnnual = $nettoMonthly * 12;
            $pkp = max($nettoAnnual - $ptkpAnnual, 0);
            $terRate = $this->lookupTerMonthlyRate($brutoWithTunjangan, $terCategory);
            $taxMonthly = round($brutoWithTunjangan * ($terRate / 100), 0);
            $taxAnnualEstimate = $taxMonthly * 12;
        }

        return [
            'method' => 'ter_monthly',
            'bruto_monthly' => $brutoMonthly,
            'biaya_jabatan' => round($biayaJabatan, 0),
            'bpjs_employee' => round($bpjsEmployee, 0),
            'netto_monthly' => round($nettoMonthly, 0),
            'netto_annual' => round($nettoAnnual, 0),
            'ptkp_annual' => $ptkpAnnual,
            'ptkp_status' => $ptkpStatus,
            'pkp' => round($pkp, 0),
            'tax_annual' => round($taxAnnualEstimate, 0),
            'tax_monthly' => $taxMonthly,
            'ter_category' => $terCategory,
            'ter_rate' => $terRate,
            'tax_method' => $taxMethod,
            'tunjangan_pajak' => round($tunjanganPajak, 0),
            'pph21_deduction' => ($taxMethod === 'nett') ? 0 : $taxMonthly,
            'pph21_tunjangan' => $tunjanganPajak,
            'note' => 'Jan-Nov menggunakan TER bulanan sesuai PP 58/2023; Desember dihitung ulang tahunan.',
        ];
    }

    /**
     * Hitung pajak progresif berdasarkan PKP tahunan
     */
    public function calculateProgressiveTax(float $pkp): float
    {
        $tax = 0;
        $remaining = $pkp;

        foreach ($this->brackets as $bracket) {
            if ($remaining <= 0) break;

            $min = $bracket['min'];
            $max = $bracket['max'];
            $rate = $bracket['rate'] / 100;

            $taxable = ($max !== null)
                ? min($remaining, $max - $min)
                : $remaining;

            $tax += $taxable * $rate;
            $remaining -= $taxable;
        }

        return $tax;
    }

    /**
     * Gross-up iteration: cari tunjangan pajak yang tepat
     * Sehingga PPh 21 = tunjangan pajak (perusahaan menanggung)
     */
    private function grossUpIteration(float $brutoMonthly, string $ptkpStatus, float $bpjsEmployee): float
    {
        $ptkpAnnual = $this->ptkpValues[$ptkpStatus] ?? 54000000;
        $biayaJabatanPct = ($this->biayaJabatan['percentage'] ?? 5) / 100;
        $biayaJabatanMax = $this->biayaJabatan['max_monthly'] ?? 500000;

        // Initial estimate
        $tunjangan = 0;
        for ($i = 0; $i < 20; $i++) {
            $bruto = $brutoMonthly + $tunjangan;
            $bj = min($bruto * $biayaJabatanPct, $biayaJabatanMax);
            $netto = $bruto - $bj - $bpjsEmployee;
            $annual = $netto * 12;
            $pkp = max($annual - $ptkpAnnual, 0);
            $taxAnnual = $this->calculateProgressiveTax($pkp);
            $taxMonthly = round($taxAnnual / 12, 0);

            if (abs($taxMonthly - $tunjangan) < 100) break;
            $tunjangan = $taxMonthly;
        }

        return $tunjangan;
    }

    private function grossUpTerIteration(float $brutoMonthly, string $ptkpStatus): float
    {
        $category = $this->terCategoryForPtkp($ptkpStatus);
        $tunjangan = 0;

        for ($i = 0; $i < 20; $i++) {
            $bruto = $brutoMonthly + $tunjangan;
            $rate = $this->lookupTerMonthlyRate($bruto, $category) / 100;
            $tax = round($bruto * $rate, 0);

            if ($tax === $tunjangan) {
                return $tax;
            }

            $tunjangan = $tax;
        }

        return $tunjangan;
    }

    public function terCategoryForPtkp(string $ptkpStatus): string
    {
        $categories = $this->terMonthly['ptkp_categories'] ?? [];

        return $categories[$ptkpStatus] ?? 'A';
    }

    /**
     * Premi BPJS yang dibayar pemberi kerja dan merupakan objek PPh 21
     * (kenikmatan/natura per UU HPP & PP 55/2022): JKK, JKM, dan BPJS
     * Kesehatan (4%). JHT & JP pemberi kerja DIKECUALIKAN karena ditangguhkan
     * (dipajaki saat pencairan manfaat).
     */
    public static function taxableEmployerBpjs(array $bpjs): float
    {
        return (float) ($bpjs['kesehatan']['company'] ?? 0)
            + (float) ($bpjs['jkk']['company'] ?? 0)
            + (float) ($bpjs['jkm']['company'] ?? 0);
    }

    /**
     * Nama komponen premi pemberi kerja yang menjadi objek pajak (baris info).
     */
    public static function isTaxableEmployerPremi(string $name): bool
    {
        foreach (['BPJS Kesehatan Perusahaan', 'JKK Perusahaan', 'JKM Perusahaan'] as $taxable) {
            if (str_contains($name, $taxable)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hitung penghasilan bruto yang menjadi dasar PPh 21 dari daftar komponen
     * payslip: gaji pokok + seluruh earning taxable + premi pemberi kerja yang
     * objek pajak (JKK, JKM, BPJS Kesehatan 4%). Potongan karyawan, earning
     * non-taxable, serta JHT/JP pemberi kerja tidak dihitung.
     *
     * Slip impor Jan-Mei 2026 bentuknya lain: Maret mencatat premi pemberi kerja (termasuk JHT)
     * sebagai earning taxable, bulan lainnya hanya menyimpan dasar upahnya di baris "Rate BPJS ...".
     */
    public static function taxableBrutoFromComponents(float $basic, array $components): float
    {
        $bruto = $basic;
        $legacyPremi = 0.0;
        $premiAsEarning = false;

        foreach ($components as $c) {
            $type = $c['type'] ?? '';
            $name = trim((string) ($c['name'] ?? ''));
            $amount = (float) ($c['amount'] ?? 0);

            if ($type === 'earning' && in_array($name, ['JHT Pemberi Kerja', 'JP Pemberi Kerja'], true)) {
                continue;
            }
            if ($type === 'earning' && in_array($name, ['Iuran BPJS Kes', 'JKK Pemberi Kerja', 'JKM Pemberi Kerja'], true)) {
                $premiAsEarning = true;
            }
            if ($type === 'info' && $name === 'Rate BPJS Kesehatan') {
                $legacyPremi += round(min($amount, 12000000) * 0.04);
            } elseif ($type === 'info' && $name === 'Rate BPJS Ketenagakerjaan') {
                $legacyPremi += round($amount * 0.0024) + round($amount * 0.003); // JKK + JKM
            }

            if ($type === 'earning' && ! empty($c['is_taxable'])) {
                $bruto += $amount;
            } elseif ($type === 'info' && self::isTaxableEmployerPremi($c['name'] ?? '')) {
                $bruto += $amount;
            }
        }

        return $premiAsEarning ? $bruto : $bruto + $legacyPremi;
    }

    public function lookupTerMonthlyRate(float $brutoMonthly, string $category): float
    {
        $rates = $this->terMonthly['rates'][$category] ?? $this->terMonthly['rates']['A'] ?? [];

        foreach ($rates as $row) {
            $min = (float) ($row['min'] ?? 0);
            $max = $row['max'] ?? null;

            if ($brutoMonthly <= $min) {
                continue;
            }

            if ($max === null || $brutoMonthly <= (float) $max) {
                return (float) ($row['rate'] ?? 0);
            }
        }

        $last = end($rates);

        return (float) (($last['rate'] ?? 0));
    }

    /**
     * Pajak setahun atas penghasilan sebenarnya. Dipakai PPh 21 Desember dan bukti potong, supaya
     * keduanya selalu sama.
     *
     * @param float $brutoAnnual   Bruto pajak setahun (lihat taxableBrutoFromComponents)
     * @param float $pensionAnnual Iuran JHT/JP yang dipotong dari karyawan setahun
     * @return array{biaya_jabatan: float, netto: float, ptkp: float, pkp: float, tax: float}
     */
    public function calculateAnnual(float $brutoAnnual, float $pensionAnnual, string $ptkpStatus, bool $roundPkp = true): array
    {
        $ptkp = (float) ($this->ptkpValues[$ptkpStatus] ?? 54000000);

        // Biaya jabatan: 5% dari total bruto, maksimal 6 juta setahun
        $biayaJabatan = min(
            $brutoAnnual * ($this->biayaJabatan['percentage'] ?? 5) / 100,
            $this->biayaJabatan['max_annual'] ?? 6000000
        );
        $netto = $brutoAnnual - $biayaJabatan - $pensionAnnual;
        // PKP dibulatkan ke bawah ke ribuan penuh (UU PPh Pasal 17 ayat 4).
        $pkp = round(max($netto - $ptkp, 0), 2);
        if ($roundPkp) {
            $pkp = floor($pkp / 1000) * 1000;
        }

        return [
            'biaya_jabatan' => (float) $biayaJabatan,
            'netto' => (float) $netto,
            'ptkp' => $ptkp,
            'pkp' => (float) $pkp,
            'tax' => (float) $this->calculateProgressiveTax($pkp),
        ];
    }

    /**
     * Hitung PPh 21 Bulan Desember (Penghitungan Kembali Tahunan).
     *
     * Sesuai PER-16/PJ/2016 yang diperbarui PMK-168/PMK.03/2023:
     * Pada bulan Desember, pajak dihitung berdasarkan PENGHASILAN SEBENARNYA
     * selama setahun (bukan annualized × 12 dari bulan Desember saja).
     *
     * Rumus:
     *   Bruto Jan-Des  = Bruto Jan-Nov (actual) + Bruto Desember
     *   BJ Setahun     = min(Bruto Setahun × 5%, 6.000.000)
     *   Netto Setahun  = Bruto Setahun - BJ Setahun - Iuran JHT/JP Karyawan Setahun
     *   PKP            = Netto Setahun - PTKP
     *   Pajak Setahun  = tarif progresif atas PKP
     *   PPh21 Des      = Pajak Setahun - Pajak Jan-Nov yang sudah dipotong
     *
     * Hasilnya bisa minus: kelebihan potong Jan-Nov dikembalikan lewat pph21_refund. Pada metode
     * gross_up tunjangan pajaknya ikut menambah (atau mengurangi) bruto setahun, jadi dicari sampai
     * tunjangan = selisih pajaknya; gaji bersih karyawan tidak berubah.
     *
     * @param float  $brutoDecember         Penghasilan bruto bulan Desember
     * @param float  $brutoJanToNov         Total bruto Jan-Nov (dari payslip aktual)
     * @param float  $pensionAnnual         Iuran JHT/JP yang benar-benar dipotong dari karyawan, Jan-Des
     * @param string $ptkpStatus            Status PTKP
     * @param string $taxMethod             gross | gross_up | nett
     * @param float  $taxJanToNov           PPh 21 yang sudah dipotong Jan-Nov
     * @return array
     */
    public function calculateDecember(
        float  $brutoDecember,
        float  $brutoJanToNov,
        float  $pensionAnnual,
        string $ptkpStatus,
        string $taxMethod = 'gross',
        float  $taxJanToNov = 0
    ): array {
        // Selisih pajak setahun dengan yang sudah dipotong. Selain gross_up cukup satu putaran.
        $taxDelta = 0.0;

        // Karena PKP dibulatkan ke ribuan, bisa ada dua tunjangan pajak yang sama-sama pas. Mulai dari
        // hasil gross up tanpa pembulatan, supaya yang dipakai yang terdekat dengan pajak sebenarnya.
        if ($taxMethod === 'gross_up') {
            for ($i = 0; $i < 50; $i++) {
                $previousDelta = $taxDelta;
                $unrounded = $this->calculateAnnual($brutoJanToNov + $brutoDecember + $taxDelta, $pensionAnnual, $ptkpStatus, false);
                $taxDelta = round($unrounded['tax'] - $taxJanToNov, 0);

                if ($taxDelta === $previousDelta) {
                    break;
                }
            }
        }

        for ($i = 0; $i < 50; $i++) {
            $tunjangan = $taxMethod === 'gross_up' ? $taxDelta : 0.0;

            // Total bruto setahun sesungguhnya (bukan × 12)
            $brutoAnnual = $brutoJanToNov + $brutoDecember + $tunjangan;

            $annual = $this->calculateAnnual($brutoAnnual, $pensionAnnual, $ptkpStatus);
            $taxAnnual = $annual['tax'];

            $previousDelta = $taxDelta;
            $taxDelta = round($taxAnnual - $taxJanToNov, 0);

            if ($taxMethod !== 'gross_up' || $taxDelta === $previousDelta) {
                break;
            }
        }

        // PPh 21 Desember = sisa pajak yang belum dibayar; kelebihannya dikembalikan.
        $taxDecember = max($taxDelta, 0);
        $taxRefund = $taxMethod === 'nett' ? 0 : max(-$taxDelta, 0);

        return [
            'method'                => 'december_annual',
            'bruto_december'        => round($brutoDecember, 0),
            'bruto_jan_to_nov'      => round($brutoJanToNov, 0),
            'bruto_annual_actual'   => round($brutoAnnual, 0),
            'biaya_jabatan_annual'  => round($annual['biaya_jabatan'], 0),
            'pension_annual'        => round($pensionAnnual, 0),
            'netto_annual_actual'   => round($annual['netto'], 0),
            'ptkp_annual'           => $annual['ptkp'],
            'ptkp_status'           => $ptkpStatus,
            'pkp'                   => round($annual['pkp'], 0),
            'tax_annual'            => round($taxAnnual, 0),
            'tax_jan_to_nov'        => round($taxJanToNov, 0),
            'tax_december'          => $taxDecember,
            'tax_method'            => $taxMethod,
            // Compat with callers that use pph21_deduction
            'pph21_deduction'       => ($taxMethod === 'nett') ? 0 : $taxDecember,
            'tunjangan_pajak'       => $taxMethod === 'gross_up' ? $taxDecember : 0,
            'pph21_refund'          => $taxRefund,
            'tax_for_period'        => round($taxAnnual, 0),
            'tax_already_paid'      => round($taxJanToNov, 0),
            'note'                  => 'Dihitung berdasarkan penghasilan sebenarnya setahun (bukan × 12)',
        ];
    }

    /**
     * Hitung PPh 21 bulan terakhir untuk karyawan resign di pertengahan tahun.
     *
     * Sesuai PMK-168/PMK.03/2023:
     * - Disetahunkan berdasarkan jumlah bulan aktual bekerja (bukan selalu x12)
     * - Pajak bulan terakhir = total pajak setahun (berdasarkan M bulan) - pajak yang sudah dibayar
     *
     * @param float  $avgBrutoMonthly   Rata-rata penghasilan bruto per bulan (atau bulan terakhir)
     * @param string $ptkpStatus        Status PTKP (TK/0, K/1, dll)
     * @param string $taxMethod         gross | gross_up | nett
     * @param float  $bpjsEmployee      Iuran BPJS karyawan per bulan
     * @param int    $monthsWorked      Jumlah bulan bekerja di tahun ini (1-12)
     * @param float  $taxAlreadyPaid    PPh 21 yang sudah dipotong bulan-bulan sebelumnya
     * @return array
     */
    public function calculateFinalMonth(
        float  $avgBrutoMonthly,
        string $ptkpStatus,
        string $taxMethod,
        float  $bpjsEmployee,
        int    $monthsWorked,
        float  $taxAlreadyPaid = 0
    ): array {
        $ptkpAnnual     = $this->ptkpValues[$ptkpStatus] ?? 54000000;
        $biayaBjPct     = ($this->biayaJabatan['percentage'] ?? 5) / 100;
        $biayaBjMax     = $this->biayaJabatan['max_monthly'] ?? 500000;

        $monthsWorked = max(1, min(12, $monthsWorked));

        // Biaya jabatan per bulan (capped)
        $biayaJabatan = min($avgBrutoMonthly * $biayaBjPct, $biayaBjMax);

        // Netto bulanan
        $nettoMonthly = $avgBrutoMonthly - $biayaJabatan - $bpjsEmployee;

        // Disetahunkan berdasarkan M bulan (bukan × 12)
        $nettoAnnualized = $nettoMonthly * $monthsWorked;

        // PKP berdasarkan periode aktual
        $pkp = max($nettoAnnualized - $ptkpAnnual, 0);

        // Pajak setahun (atas M bulan)
        $taxForPeriod = $this->calculateProgressiveTax($pkp);

        // PPh 21 bulan terakhir = selisih dari yang belum dibayar.
        // Jika sudah lebih dipotong, selisihnya dikembalikan di payroll final.
        $taxDelta = round($taxForPeriod - $taxAlreadyPaid, 0);
        $taxFinalMonth = max($taxDelta, 0);
        $taxRefund = max(-$taxDelta, 0);

        return [
            'avg_bruto_monthly'   => $avgBrutoMonthly,
            'months_worked'       => $monthsWorked,
            'biaya_jabatan'       => round($biayaJabatan, 0),
            'bpjs_employee'       => round($bpjsEmployee, 0),
            'netto_monthly'       => round($nettoMonthly, 0),
            'netto_annualized'    => round($nettoAnnualized, 0),  // netto × M (bukan × 12)
            'ptkp_annual'         => $ptkpAnnual,
            'ptkp_status'         => $ptkpStatus,
            'pkp'                 => round($pkp, 0),
            'tax_for_period'      => round($taxForPeriod, 0),     // pajak atas M bulan
            'tax_already_paid'    => round($taxAlreadyPaid, 0),
            'tax_final_month'     => $taxFinalMonth,              // yang harus dipotong bulan terakhir
            'pph21_refund'        => $taxRefund,                  // kelebihan potong yang dikembalikan
            'tax_method'          => $taxMethod,
            // Compat dengan caller yang memakai pph21_deduction / tunjangan_pajak
            'pph21_deduction'     => ($taxMethod === 'nett') ? 0 : $taxFinalMonth,
            'tunjangan_pajak'     => 0,  // gross-up iterasi tidak dihitung untuk bulan terakhir
            'note'                => "Dihitung berdasarkan {$monthsWorked} bulan bekerja (bukan 12 bulan)",
        ];
    }

    /**
     * Simulasi untuk kalkulator pajak
     */
    public function simulate(float $grossMonthly, string $ptkpStatus, string $taxMethod = 'gross'): array
    {
        $bpjsCalc = new BpjsCalculator();
        $bpjs = $bpjsCalc->calculate($grossMonthly);
        $bpjsEmployeeTotal = $bpjs['employee_total'];

        $result = $this->calculateMonthly($grossMonthly, $ptkpStatus, $taxMethod, $bpjsEmployeeTotal);
        $result['bpjs_detail'] = $bpjs;

        // Take-home pay
        if ($taxMethod === 'gross') {
            $result['take_home'] = round($grossMonthly - $result['tax_monthly'] - $bpjsEmployeeTotal, 0);
        } elseif ($taxMethod === 'gross_up') {
            $result['take_home'] = round($grossMonthly - $bpjsEmployeeTotal, 0);
        } else { // nett
            $result['take_home'] = round($grossMonthly - $bpjsEmployeeTotal, 0);
        }

        return $result;
    }

    public static function defaultTerMonthly(): array
    {
        return [
            'ptkp_categories' => [
                'TK/0' => 'A',
                'TK/1' => 'A',
                'K/0' => 'A',
                'TK/2' => 'B',
                'TK/3' => 'B',
                'K/1' => 'B',
                'K/2' => 'B',
                'K/3' => 'C',
                'K/I/0' => 'C',
                'K/I/1' => 'C',
                'K/I/2' => 'C',
                'K/I/3' => 'C',
            ],
            'rates' => [
                'A' => [
                    ['min' => 0, 'max' => 5400000, 'rate' => 0],
                    ['min' => 5400000, 'max' => 5650000, 'rate' => 0.25],
                    ['min' => 5650000, 'max' => 5950000, 'rate' => 0.5],
                    ['min' => 5950000, 'max' => 6300000, 'rate' => 0.75],
                    ['min' => 6300000, 'max' => 6750000, 'rate' => 1],
                    ['min' => 6750000, 'max' => 7500000, 'rate' => 1.25],
                    ['min' => 7500000, 'max' => 8550000, 'rate' => 1.5],
                    ['min' => 8550000, 'max' => 9650000, 'rate' => 1.75],
                    ['min' => 9650000, 'max' => 10050000, 'rate' => 2],
                    ['min' => 10050000, 'max' => 10350000, 'rate' => 2.25],
                    ['min' => 10350000, 'max' => 10700000, 'rate' => 2.5],
                    ['min' => 10700000, 'max' => 11050000, 'rate' => 3],
                    ['min' => 11050000, 'max' => 11600000, 'rate' => 3.5],
                    ['min' => 11600000, 'max' => 12500000, 'rate' => 4],
                    ['min' => 12500000, 'max' => 13750000, 'rate' => 5],
                    ['min' => 13750000, 'max' => 15100000, 'rate' => 6],
                    ['min' => 15100000, 'max' => 16950000, 'rate' => 7],
                    ['min' => 16950000, 'max' => 19750000, 'rate' => 8],
                    ['min' => 19750000, 'max' => 24150000, 'rate' => 9],
                    ['min' => 24150000, 'max' => 26450000, 'rate' => 10],
                    ['min' => 26450000, 'max' => 28000000, 'rate' => 11],
                    ['min' => 28000000, 'max' => 30050000, 'rate' => 12],
                    ['min' => 30050000, 'max' => 32400000, 'rate' => 13],
                    ['min' => 32400000, 'max' => 35400000, 'rate' => 14],
                    ['min' => 35400000, 'max' => 39100000, 'rate' => 15],
                    ['min' => 39100000, 'max' => 43850000, 'rate' => 16],
                    ['min' => 43850000, 'max' => 47800000, 'rate' => 17],
                    ['min' => 47800000, 'max' => 51400000, 'rate' => 18],
                    ['min' => 51400000, 'max' => 56300000, 'rate' => 19],
                    ['min' => 56300000, 'max' => 62200000, 'rate' => 20],
                    ['min' => 62200000, 'max' => 68600000, 'rate' => 21],
                    ['min' => 68600000, 'max' => 77500000, 'rate' => 22],
                    ['min' => 77500000, 'max' => 89000000, 'rate' => 23],
                    ['min' => 89000000, 'max' => 103000000, 'rate' => 24],
                    ['min' => 103000000, 'max' => 125000000, 'rate' => 25],
                    ['min' => 125000000, 'max' => 157000000, 'rate' => 26],
                    ['min' => 157000000, 'max' => 206000000, 'rate' => 27],
                    ['min' => 206000000, 'max' => 337000000, 'rate' => 28],
                    ['min' => 337000000, 'max' => 454000000, 'rate' => 29],
                    ['min' => 454000000, 'max' => 550000000, 'rate' => 30],
                    ['min' => 550000000, 'max' => 695000000, 'rate' => 31],
                    ['min' => 695000000, 'max' => 910000000, 'rate' => 32],
                    ['min' => 910000000, 'max' => 1400000000, 'rate' => 33],
                    ['min' => 1400000000, 'max' => null, 'rate' => 34],
                ],
                'B' => [
                    ['min' => 0, 'max' => 6200000, 'rate' => 0],
                    ['min' => 6200000, 'max' => 6500000, 'rate' => 0.25],
                    ['min' => 6500000, 'max' => 6850000, 'rate' => 0.5],
                    ['min' => 6850000, 'max' => 7300000, 'rate' => 0.75],
                    ['min' => 7300000, 'max' => 9200000, 'rate' => 1],
                    ['min' => 9200000, 'max' => 10750000, 'rate' => 1.5],
                    ['min' => 10750000, 'max' => 11250000, 'rate' => 2],
                    ['min' => 11250000, 'max' => 11600000, 'rate' => 2.5],
                    ['min' => 11600000, 'max' => 12600000, 'rate' => 3],
                    ['min' => 12600000, 'max' => 13600000, 'rate' => 4],
                    ['min' => 13600000, 'max' => 14950000, 'rate' => 5],
                    ['min' => 14950000, 'max' => 16400000, 'rate' => 6],
                    ['min' => 16400000, 'max' => 18450000, 'rate' => 7],
                    ['min' => 18450000, 'max' => 21850000, 'rate' => 8],
                    ['min' => 21850000, 'max' => 26000000, 'rate' => 9],
                    ['min' => 26000000, 'max' => 27700000, 'rate' => 10],
                    ['min' => 27700000, 'max' => 29350000, 'rate' => 11],
                    ['min' => 29350000, 'max' => 31450000, 'rate' => 12],
                    ['min' => 31450000, 'max' => 33950000, 'rate' => 13],
                    ['min' => 33950000, 'max' => 37100000, 'rate' => 14],
                    ['min' => 37100000, 'max' => 41100000, 'rate' => 15],
                    ['min' => 41100000, 'max' => 45800000, 'rate' => 16],
                    ['min' => 45800000, 'max' => 49500000, 'rate' => 17],
                    ['min' => 49500000, 'max' => 53800000, 'rate' => 18],
                    ['min' => 53800000, 'max' => 58500000, 'rate' => 19],
                    ['min' => 58500000, 'max' => 64000000, 'rate' => 20],
                    ['min' => 64000000, 'max' => 71000000, 'rate' => 21],
                    ['min' => 71000000, 'max' => 80000000, 'rate' => 22],
                    ['min' => 80000000, 'max' => 93000000, 'rate' => 23],
                    ['min' => 93000000, 'max' => 109000000, 'rate' => 24],
                    ['min' => 109000000, 'max' => 129000000, 'rate' => 25],
                    ['min' => 129000000, 'max' => 163000000, 'rate' => 26],
                    ['min' => 163000000, 'max' => 211000000, 'rate' => 27],
                    ['min' => 211000000, 'max' => 374000000, 'rate' => 28],
                    ['min' => 374000000, 'max' => 459000000, 'rate' => 29],
                    ['min' => 459000000, 'max' => 555000000, 'rate' => 30],
                    ['min' => 555000000, 'max' => 704000000, 'rate' => 31],
                    ['min' => 704000000, 'max' => 957000000, 'rate' => 32],
                    ['min' => 957000000, 'max' => 1405000000, 'rate' => 33],
                    ['min' => 1405000000, 'max' => null, 'rate' => 34],
                ],
                'C' => [
                    ['min' => 0, 'max' => 6600000, 'rate' => 0],
                    ['min' => 6600000, 'max' => 6950000, 'rate' => 0.25],
                    ['min' => 6950000, 'max' => 7350000, 'rate' => 0.5],
                    ['min' => 7350000, 'max' => 7800000, 'rate' => 0.75],
                    ['min' => 7800000, 'max' => 8850000, 'rate' => 1],
                    ['min' => 8850000, 'max' => 9800000, 'rate' => 1.25],
                    ['min' => 9800000, 'max' => 10950000, 'rate' => 1.5],
                    ['min' => 10950000, 'max' => 11200000, 'rate' => 1.75],
                    ['min' => 11200000, 'max' => 12050000, 'rate' => 2],
                    ['min' => 12050000, 'max' => 12950000, 'rate' => 3],
                    ['min' => 12950000, 'max' => 14150000, 'rate' => 4],
                    ['min' => 14150000, 'max' => 15550000, 'rate' => 5],
                    ['min' => 15550000, 'max' => 17050000, 'rate' => 6],
                    ['min' => 17050000, 'max' => 19500000, 'rate' => 7],
                    ['min' => 19500000, 'max' => 22700000, 'rate' => 8],
                    ['min' => 22700000, 'max' => 26600000, 'rate' => 9],
                    ['min' => 26600000, 'max' => 28100000, 'rate' => 10],
                    ['min' => 28100000, 'max' => 30100000, 'rate' => 11],
                    ['min' => 30100000, 'max' => 32600000, 'rate' => 12],
                    ['min' => 32600000, 'max' => 35400000, 'rate' => 13],
                    ['min' => 35400000, 'max' => 38900000, 'rate' => 14],
                    ['min' => 38900000, 'max' => 43000000, 'rate' => 15],
                    ['min' => 43000000, 'max' => 47400000, 'rate' => 16],
                    ['min' => 47400000, 'max' => 51200000, 'rate' => 17],
                    ['min' => 51200000, 'max' => 55800000, 'rate' => 18],
                    ['min' => 55800000, 'max' => 60400000, 'rate' => 19],
                    ['min' => 60400000, 'max' => 66700000, 'rate' => 20],
                    ['min' => 66700000, 'max' => 74500000, 'rate' => 21],
                    ['min' => 74500000, 'max' => 83200000, 'rate' => 22],
                    ['min' => 83200000, 'max' => 95600000, 'rate' => 23],
                    ['min' => 95600000, 'max' => 110000000, 'rate' => 24],
                    ['min' => 110000000, 'max' => 134000000, 'rate' => 25],
                    ['min' => 134000000, 'max' => 169000000, 'rate' => 26],
                    ['min' => 169000000, 'max' => 221000000, 'rate' => 27],
                    ['min' => 221000000, 'max' => 390000000, 'rate' => 28],
                    ['min' => 390000000, 'max' => 463000000, 'rate' => 29],
                    ['min' => 463000000, 'max' => 561000000, 'rate' => 30],
                    ['min' => 561000000, 'max' => 709000000, 'rate' => 31],
                    ['min' => 709000000, 'max' => 965000000, 'rate' => 32],
                    ['min' => 965000000, 'max' => 1419000000, 'rate' => 33],
                    ['min' => 1419000000, 'max' => null, 'rate' => 34],
                ],
            ],
        ];
    }
}
