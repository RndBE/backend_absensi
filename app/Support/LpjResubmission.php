<?php

namespace App\Support;

use App\Models\Lpj;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Pengajuan ulang LPJ, dipakai bersama portal employee dan API app mobile.
 *
 * LPJ lama tidak diubah (riwayat dan alasan penolakannya tetap arsip); LPJ baru merujuknya
 * lewat resubmission_of_id dan menjalani approval dari step 1.
 */
class LpjResubmission
{
    public const NOT_RESUBMITTABLE = 'LPJ ini tidak bisa diajukan ulang. Hanya LPJ yang ditolak dan belum pernah diajukan ulang.';

    public const BUDGET_NOT_APPROVED = 'Anggaran LPJ ini sudah tidak berstatus disetujui, jadi LPJ tidak bisa diajukan ulang.';

    /** LPJ ditolak milik karyawan yang boleh diajukan ulang, atau null. */
    public static function original(int $employeeId, $lpjId): ?Lpj
    {
        $original = Lpj::with('items')
            ->where('employee_id', $employeeId)
            ->find($lpjId);

        return $original && $original->canBeResubmitted() ? $original : null;
    }

    /**
     * Bukti lama untuk satu baris LPJ pengganti: disalin (bukan dipakai bersama) dari baris
     * LPJ lama yang dirujuk source_item_id, kecuali pengaju mencentang remove_bukti. LPJ lama
     * tetap arsip, jadi filenya tidak boleh ikut hilang bila LPJ baru dihapus.
     *
     * @param  Collection<int, \App\Models\LpjItem>  $sourceItems  baris LPJ lama, dikunci ID
     * @return string|null path file salinan di disk public
     */
    public static function copyProof(Collection $sourceItems, array $itemData): ?string
    {
        $sourceItem = $sourceItems->get((int) ($itemData['source_item_id'] ?? 0));

        if (! $sourceItem || filter_var($itemData['remove_bukti'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $sourceFile = $sourceItem->bukti_file;
        $disk = Storage::disk('public');

        if (! $sourceFile || ! $disk->exists($sourceFile)) {
            return null;
        }

        $extension = pathinfo($sourceFile, PATHINFO_EXTENSION);
        $copy = 'lpj-bukti/'.Str::uuid().($extension !== '' ? '.'.$extension : '');
        $disk->copy($sourceFile, $copy);

        return $copy;
    }
}
