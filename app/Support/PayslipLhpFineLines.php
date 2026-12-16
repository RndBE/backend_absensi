<?php

namespace App\Support;

/**
 * Rincian "Denda Keterlambatan LHP" di slip gaji: satu baris per LHP yang terlambat, berisi nomor
 * surat tugasnya, supaya karyawan tahu LHP mana yang didenda. Datanya `lines` yang disimpan saat
 * payroll dibuat (lihat PayrollRunController::calculateLhpLatePenalty); slip tidak menghitung ulang.
 */
class PayslipLhpFineLines
{
    public const COMPONENT_NAME = 'Denda Keterlambatan LHP';

    /** @return list<string> */
    public static function forComponent(?array $component): array
    {
        if (! $component || ($component['name'] ?? null) !== self::COMPONENT_NAME) {
            return [];
        }

        $lines = $component['lines'] ?? null;
        if (! is_array($lines)) {
            return [];
        }

        $texts = [];
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $number = trim((string) ($line['surat_tugas_no'] ?? ''));
            $place = trim(preg_replace('/\s+dikumpulkan setelah batas$/u', '', (string) ($line['description'] ?? '')));
            $evidence = trim((string) ($line['evidence'] ?? ''));
            if ($evidence === '' && filled($line['date_label'] ?? null)) {
                $evidence = 'dikumpulkan '.$line['date_label'];
            }

            $texts[] = implode(' · ', array_filter([
                $number !== '' ? 'ST '.$number : 'Tanpa no. surat tugas',
                $place,
                $evidence,
            ], fn ($part) => $part !== ''));
        }

        return $texts;
    }
}
