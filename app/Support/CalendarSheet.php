<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Hal yang dibutuhkan tampilan Kalender portal dari data App\Support\CompanyCalendar: gambar di
 * lembar tanggal, dan pita untuk acara atau cuti sendiri yang lebih dari sehari.
 *
 * Aturannya sama dengan KalenderPage di app mobile; ubah keduanya bersamaan.
 */
class CalendarSheet
{
    /** Jenis yang menyangkut pembacanya sendiri, jadi rentangnya digambar sebagai pita. */
    private const BANDED = ['event', 'leave', 'wfh'];

    /**
     * Gambar untuk satu tanggal. Rentang jam ditulis dalam menit sejak 00:00.
     *
     * @param  array<string, mixed>  $day
     * @return array{kind: string, theme?: string, is_collective_leave?: bool, shift?: ?array{start: int, end: ?int}, event?: ?array{start: int, end: ?int}, all_day?: bool}|null
     */
    public static function scene(array $day): ?array
    {
        $items = collect($day['items']);
        $has = fn (string $type) => $items->contains('type', $type);
        $isOff = $day['schedule']['is_off'] ?? false;
        $shift = $isOff ? null : self::hours($day['schedule']['time'] ?? null);

        if ($holiday = $items->firstWhere('type', 'holiday')) {
            $theme = $holiday['theme'] ?? null;

            // Libur yang tidak dikenal, misalnya libur perusahaan, memakai gambar umum.
            return isset(HolidayScenes::LAYERS[$theme ?? '']) ? [
                'kind' => 'holiday',
                'theme' => $theme,
                // Koper besar sudah berarti cuti bersama, jadi tidak perlu lencana koper lagi.
                'is_collective_leave' => $holiday['is_collective_leave'] && $theme !== 'collective_leave',
            ] : ['kind' => 'hills'];
        }

        if (self::isAway($day)) {
            return ['kind' => 'sea'];
        }

        if ($event = $items->firstWhere('type', 'event')) {
            $hours = self::hours($event['detail']);

            return ['kind' => 'hours', 'shift' => $shift, 'event' => $hours, 'all_day' => $hours === null];
        }

        return match (true) {
            $has('birthday') => ['kind' => 'cake'],
            $has('wfh') => ['kind' => 'home'],
            $isOff => ['kind' => 'sea'],
            $shift !== null => ['kind' => 'hours', 'shift' => $shift, 'event' => null, 'all_day' => false],
            default => null,
        };
    }

    /** Status di tanggal itu: jenis cutinya, nama hari liburnya, "Anda libur", atau nama shift-nya. */
    public static function status(array $day): ?string
    {
        $items = collect($day['items']);
        $holiday = $items->firstWhere('type', 'holiday');

        return match (true) {
            self::isAway($day) => $items->firstWhere('type', 'leave')['title'],
            $holiday !== null && ! isset($day['schedule']['time']) => $holiday['title'],
            $day['schedule']['is_off'] ?? false => 'Anda libur',
            default => $day['schedule']['name'] ?? null,
        };
    }

    /**
     * Pita per tanggal: jenisnya, dan apakah tersambung ke tanggal sebelum/sesudahnya. Pitanya
     * terputus di pergantian minggu karena barisnya berganti.
     *
     * @param  list<array<string, mixed>>  $days
     * @return array<string, array{type: string, joins_previous: bool, joins_next: bool}>
     */
    public static function bands(array $days): array
    {
        $ranges = array_map(fn (array $day) => collect($day['items'])
            // Acara berulang satu hari juga mengisi `range` ("Setiap Senin"); yang lebih dari sehari
            // selalu memuat dua tanggal, "12 - 13 Januari 2027".
            ->first(fn (array $item) => str_contains((string) $item['range'], ' - ') && in_array($item['type'], self::BANDED, true)), $days);
        $same = fn (?array $a, ?array $b) => $a !== null && $b !== null
            && [$a['type'], $a['title'], $a['range']] === [$b['type'], $b['title'], $b['range']];

        $bands = [];

        foreach ($days as $index => $day) {
            if ($ranges[$index] === null) {
                continue;
            }

            $weekday = Carbon::parse($day['date'])->dayOfWeekIso;
            $bands[$day['date']] = [
                'type' => $ranges[$index]['type'],
                'joins_previous' => $weekday > 1 && $same($ranges[$index], $ranges[$index - 1] ?? null),
                'joins_next' => $weekday < 7 && $same($ranges[$index], $ranges[$index + 1] ?? null),
            ];
        }

        return $bands;
    }

    /** Cuti seharian penuh mengosongkan jadwalnya; izin datang terlambat tidak. */
    private static function isAway(array $day): bool
    {
        return $day['schedule'] === null && collect($day['items'])->contains('type', 'leave');
    }

    /** "08:00 - 17:00" atau "Mulai 08:00" menjadi menit; tulisan lain menjadi null. */
    private static function hours(?string $text): ?array
    {
        preg_match_all('/(\d{2}):(\d{2})/', (string) $text, $matches, PREG_SET_ORDER);
        $minutes = array_map(fn (array $match) => (int) $match[1] * 60 + (int) $match[2], $matches);

        return $minutes === [] ? null : ['start' => $minutes[0], 'end' => $minutes[1] ?? null];
    }
}
