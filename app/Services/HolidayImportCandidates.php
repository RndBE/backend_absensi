<?php

namespace App\Services;

use App\Models\Holiday;
use RuntimeException;

/**
 * Menyusun daftar calon hari libur untuk halaman preview import. Sumber resmi (SKB yang dicatat di
 * kode) dipakai bila ada; bila belum, kalender online menjadi cadangan dan HR wajib meninjau.
 *
 * Centang awal: libur nasional yang belum tersimpan. Cuti bersama dan perayaan tidak dicentang,
 * karena perusahaan memilih sendiri cuti bersama yang diikuti.
 */
class HolidayImportCandidates
{
    public function __construct(
        private OfficialNationalHolidayProvider $official,
        private OnlineHolidayCalendarProvider $online,
    ) {}

    /**
     * @return array{source: string, source_label: string, reference: ?string, items: array<int, array>}
     *
     * @throws RuntimeException bila sumber online gagal atau tidak punya data tahun itu
     */
    public function forYear(int $companyId, int $year): array
    {
        if ($this->official->forYear($year) !== []) {
            $source = 'official';
            $label = 'SKB resmi';
            $reference = $this->official->referenceForYear($year);
            $items = $this->officialItems($year);
        } else {
            $source = 'online';
            $label = $this->online->sourceLabel();
            $reference = null;
            $items = $this->online->forYear($year);

            if ($items === []) {
                throw new RuntimeException("Kalender online belum memuat hari libur tahun $year.");
            }
        }

        $existing = Holiday::where('company_id', $companyId)
            ->whereYear('date', $year)
            ->get()
            ->keyBy(fn (Holiday $h) => $h->date->toDateString());

        foreach ($items as &$item) {
            $saved = $existing->get($item['date']);
            $item['existing_name'] = $saved?->name;
            $item['checked'] = $item['category'] === OnlineHolidayCalendarProvider::NATIONAL && $saved === null;
        }
        unset($item);

        return ['source' => $source, 'source_label' => $label, 'reference' => $reference, 'items' => $items];
    }

    private function officialItems(int $year): array
    {
        $items = [];
        foreach ($this->official->forYear($year) as $date => $name) {
            $items[$date] = ['date' => $date, 'name' => $name, 'category' => OnlineHolidayCalendarProvider::NATIONAL, 'tentative' => false];
        }
        foreach ($this->official->collectiveLeaveForYear($year) as $date => $name) {
            $items[$date] ??= ['date' => $date, 'name' => $name, 'category' => OnlineHolidayCalendarProvider::COLLECTIVE, 'tentative' => false];
        }
        ksort($items);

        return array_values($items);
    }
}
