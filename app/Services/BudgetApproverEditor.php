<?php

namespace App\Services;

use App\Http\Controllers\Employee\BudgetRequestController;
use App\Models\BudgetRequest;
use App\Models\BudgetRequestRevision;
use App\Models\Employee;
use App\Models\Notification;
use App\Support\BudgetItemOwners;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The approver at the active step adjusts the items of a budget request before deciding, for example
 * HR filling in the out-of-town allowance. Shared by the employee portal and the mobile API.
 *
 * Items with an `id` are updated in place so their attachments and ids (used by LPJ) stay; items
 * without an `id` are added; old items that are not sent are removed with their attachments. Every
 * save that changes something is recorded as a BudgetRequestRevision and the requester is told.
 */
class BudgetApproverEditor
{
    /** Validation rules shared by the portal and the API. */
    public static function rules(): array
    {
        return [
            'items' => 'required|array|min:1',
            'items.*.id' => 'nullable|integer',
            'items.*.type' => 'required|in:'.implode(',', array_keys(BudgetRequestController::ITEM_TYPES)),
            'items.*.description' => 'nullable|string|max:500',
            'items.*.amount' => 'required|numeric|min:0',
            'items.*.employee_id' => 'nullable|integer',
            'notes' => 'nullable|string|max:1000',
        ];
    }

    public static function messages(): array
    {
        return [
            'items.required' => 'Anggaran minimal punya satu item.',
            'items.min' => 'Anggaran minimal punya satu item.',
            'items.*.type.required' => 'Jenis tiap item wajib dipilih.',
            'items.*.type.in' => 'Jenis item tidak valid.',
            'items.*.amount.required' => 'Jumlah tiap item wajib diisi.',
            'items.*.amount.numeric' => 'Jumlah item harus berupa angka.',
        ];
    }

    /**
     * @param  array<int, array{id?: int|string|null, type: string, description?: string|null, amount: int|float|string, employee_id?: int|string|null}>  $rows
     * @return BudgetRequestRevision|null  null when nothing changed
     *
     * @throws InvalidArgumentException when an item does not belong to this budget request
     * @throws ValidationException when an item owner is not a participant of the budget request
     */
    public static function update(BudgetRequest $budgetRequest, Employee $editor, array $rows, ?string $notes = null): ?BudgetRequestRevision
    {
        $budgetRequest->loadMissing(['employee', 'items.employee:id,full_name']);
        $rows = array_values($rows);

        $itemOwners = BudgetItemOwners::resolve(
            $rows,
            (int) $budgetRequest->employee_id,
            $budgetRequest->participants()->pluck('employees.id')->all(),
        );

        $existing = $budgetRequest->items->keyBy('id');
        $keptIds = collect($rows)->pluck('id')->filter()->map(fn ($itemId) => (int) $itemId);

        if ($keptIds->diff($existing->keys())->isNotEmpty()) {
            throw new InvalidArgumentException('Ada item yang bukan milik pengajuan ini.');
        }

        $before = self::snapshot($budgetRequest->items);

        DB::transaction(function () use ($budgetRequest, $rows, $existing, $keptIds, $itemOwners) {
            // An item removed by the approver takes its attachment records with it, as when the requester edits.
            $existing->except($keptIds->all())->each(function ($item) {
                $item->attachments()->delete();
                $item->delete();
            });

            foreach ($rows as $index => $data) {
                $values = [
                    'employee_id' => $itemOwners[$index],
                    'type' => $data['type'],
                    'description' => $data['description'] ?? '',
                    'amount' => (float) $data['amount'],
                ];

                filled($data['id'] ?? null)
                    ? $existing->get((int) $data['id'])->update($values)
                    : $budgetRequest->items()->create($values);
            }

            $budgetRequest->recalculateTotal();
        });

        $after = self::snapshot($budgetRequest->items()->with('employee:id,full_name')->get());
        $budgetRequest->unsetRelation('items');

        if ($before === $after) {
            return null;
        }

        $revision = $budgetRequest->revisions()->create([
            'editor_id' => $editor->id,
            'step_order' => (int) ($budgetRequest->current_step ?? 1),
            'before' => $before,
            'after' => $after,
            'notes' => filled($notes) ? $notes : null,
        ]);

        if ($budgetRequest->employee) {
            $format = fn (float $amount) => 'Rp '.number_format($amount, 0, ',', '.');
            $notification = Notification::create([
                'employee_id' => $budgetRequest->employee_id,
                'title' => 'Pengajuan Anggaran Disesuaikan',
                'message' => "{$editor->full_name} menyesuaikan item \"{$budgetRequest->title}\": "
                    .$format($before['total']).' → '.$format($after['total'])
                    .(filled($notes) ? ". Catatan: {$notes}" : ''),
                'type' => 'info',
                'reference_type' => BudgetRequest::class,
                'reference_id' => $budgetRequest->id,
            ]);

            FcmService::sendToEmployee($budgetRequest->employee, $notification->title, $notification->message);
        }

        return $revision;
    }

    /** @return array{total: float, items: array<int, array{id: int, employee_id: int|null, owner: string|null, type: string, description: string, amount: float}>} */
    public static function snapshot(Collection $items): array
    {
        $rows = $items->sortBy('id')->values()->map(fn ($item) => [
            'id' => (int) $item->id,
            'employee_id' => $item->employee_id ? (int) $item->employee_id : null,
            'owner' => $item->employee?->full_name,
            'type' => (string) $item->type,
            'description' => (string) ($item->description ?? ''),
            'amount' => (float) $item->amount,
        ])->all();

        return [
            'total' => (float) array_sum(array_column($rows, 'amount')),
            'items' => $rows,
        ];
    }
}
