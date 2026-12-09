<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class ApprovalLog extends Model
{
    protected $fillable = [
        'approvable_type', 'approvable_id', 'approver_id', 'acted_by_id',
        'action', 'step_order', 'approval_rule_id', 'notes',
    ];

    public function approvable(): MorphTo
    {
        return $this->morphTo();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'approver_id');
    }

    /**
     * The user who actually performed the action when it differs from the
     * configured approver (e.g. a superadmin acting on the approver's behalf).
     */
    public function actedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'acted_by_id');
    }

    /**
     * Nama pelaku sebenarnya bila berbeda dari approver yang tercatat
     * (kasus superadmin approve menggantikan approver asli). Null jika
     * approver asli yang menekan sendiri.
     */
    public function getViaLabelAttribute(): ?string
    {
        if ($this->acted_by_id && $this->acted_by_id !== $this->approver_id) {
            return $this->actedBy?->full_name ?? 'Superadmin';
        }

        return null;
    }

    /**
     * Apakah $actorId baru saja memutuskan pengajuan ini? Pelaku = acted_by_id, atau approver_id
     * bila ia menekan sendiri (acted_by_id null).
     *
     * Dipakai menahan request ganda dari superadmin: ia boleh bertindak di step mana pun, jadi
     * tap dua kali atau retry app akan menyetujui step berikutnya atas nama approver lain.
     * ponytail: cek jendela waktu, bukan lock; dua request yang benar-benar bersamaan masih bisa
     * lolos keduanya (hasilnya log ganda di step yang sama, bukan loncat step). Naikkan ke
     * lockForUpdate di transaksi bila perlu.
     */
    public static function actedRecently(string $type, int $id, int $actorId, int $seconds = 10): bool
    {
        return static::where('approvable_type', $type)
            ->where('approvable_id', $id)
            ->where('created_at', '>=', now()->subSeconds($seconds))
            ->where(fn ($q) => $q->where('acted_by_id', $actorId)
                ->orWhere(fn ($q) => $q->whereNull('acted_by_id')->where('approver_id', $actorId)))
            ->exists();
    }

    public function approvalRule(): BelongsTo
    {
        return $this->belongsTo(ApprovalRule::class);
    }
}
