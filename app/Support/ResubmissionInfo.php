<?php

namespace App\Support;

/**
 * Info pengajuan ulang LHP/LPJ untuk approver (app mobile): dokumen lama yang digantikan
 * beserta alasan penolakannya, supaya approver tahu apa yang seharusnya sudah diperbaiki.
 */
class ResubmissionInfo
{
    /**
     * Ringkasan pengajuan ulang untuk approver: LPJ/LHP lama yang digantikan beserta alasan
     * penolakannya. Null bila model ini bukan pengajuan ulang.
     *
     * @param  \App\Models\Lpj|\App\Models\TravelReport  $model
     */
    public static function for($model): ?array
    {
        if (! $model->resubmission_of_id) {
            return null;
        }

        // Diquery tersendiri (bukan load ke $model) supaya relasi tidak ikut terserialisasi.
        $original = $model->resubmissionOf()->with('latestRejection.approver:id,full_name')->first();
        $rejection = $original?->latestRejection;

        return [
            'id' => (int) $model->resubmission_of_id,
            'rejection_notes' => $rejection?->notes ?: $original?->getAttribute('rejection_reason'),
            'rejected_by' => $rejection?->approver?->full_name,
            'rejected_at' => $rejection?->created_at?->toIso8601String(),
        ];
    }
}
