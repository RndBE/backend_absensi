<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Membaca kalender publik "Hari Libur di Indonesia" (format iCalendar) sebagai cadangan untuk tahun
 * yang SKB-nya belum dicatat di OfficialNationalHolidayProvider. Data ini tidak resmi: tanggal Islam
 * sering bertanda "belum pasti" dan kadang ada yang keliru, jadi hasilnya hanya untuk preview HR.
 */
class OnlineHolidayCalendarProvider
{
    public const NATIONAL = 'national';
    public const COLLECTIVE = 'collective';
    public const OBSERVANCE = 'observance';

    private const PRIORITY = [self::NATIONAL => 3, self::COLLECTIVE => 2, self::OBSERVANCE => 1];

    /**
     * Satu entri per tanggal, urut tanggal:
     * ['date' => 'Y-m-d', 'name' => string, 'category' => national|collective|observance, 'tentative' => bool]
     *
     * @throws RuntimeException bila kalender gagal diambil
     */
    public function forYear(int $year): array
    {
        return $this->parse($this->fetch(), $year);
    }

    public function sourceLabel(): string
    {
        return 'Kalender publik Google "Hari Libur di Indonesia"';
    }

    private function fetch(): string
    {
        $url = (string) config('services.holiday_calendar.ics_url');
        if ($url === '') {
            throw new RuntimeException('Alamat kalender online belum diatur.');
        }

        try {
            $response = Http::timeout((int) config('services.holiday_calendar.timeout', 15))
                ->withHeaders(['User-Agent' => 'HRIS holiday import'])
                ->get($url);
        } catch (\Throwable $e) {
            throw new RuntimeException('Kalender online tidak bisa dihubungi.', 0, $e);
        }

        if (! $response->successful() || ! str_contains($response->body(), 'BEGIN:VCALENDAR')) {
            throw new RuntimeException("Kalender online membalas HTTP {$response->status()}.");
        }

        return $response->body();
    }

    public function parse(string $ics, int $year): array
    {
        // RFC 5545: baris lanjutan diawali spasi/tab.
        $ics = preg_replace("/\r?\n[ \t]/", '', $ics);

        $byDate = [];
        foreach ($this->events($ics) as $event) {
            foreach ($this->days($event) as $date) {
                if ((int) substr($date, 0, 4) !== $year) {
                    continue;
                }
                $byDate[$date][] = $event;
            }
        }

        ksort($byDate);

        $items = [];
        foreach ($byDate as $date => $events) {
            $best = max(array_map(fn ($e) => self::PRIORITY[$e['category']], $events));
            $chosen = array_values(array_filter($events, fn ($e) => self::PRIORITY[$e['category']] === $best));

            $items[] = [
                'date' => $date,
                'name' => implode(' / ', array_unique(array_column($chosen, 'name'))),
                'category' => $chosen[0]['category'],
                'tentative' => in_array(true, array_column($chosen, 'tentative'), true),
            ];
        }

        return $items;
    }

    private function events(string $ics): array
    {
        preg_match_all('/BEGIN:VEVENT(.*?)END:VEVENT/s', $ics, $blocks);

        $events = [];
        foreach ($blocks[1] as $block) {
            $start = $this->dateProperty($block, 'DTSTART');
            $summary = $this->textProperty($block, 'SUMMARY');
            if ($start === null || $summary === '') {
                continue;
            }

            $description = $this->textProperty($block, 'DESCRIPTION');
            $tentative = (bool) preg_match('/\(belum pasti\)/i', $summary);
            $name = $this->normalizeName($summary);

            $category = match (true) {
                (bool) preg_match('/^\s*perayaan/i', $description) => self::OBSERVANCE,
                (bool) preg_match('/cuti bersama|joint holiday/i', $summary) => self::COLLECTIVE,
                default => self::NATIONAL,
            };

            $events[] = [
                'start' => $start,
                'end' => $this->dateProperty($block, 'DTEND'),
                'name' => $name,
                'category' => $category,
                'tentative' => $tentative,
            ];
        }

        return $events;
    }

    /** DTEND tanggal bersifat eksklusif; acara satu hari cukup DTSTART. */
    private function days(array $event): array
    {
        $start = CarbonImmutable::parse($event['start']);
        $end = $event['end'] ? CarbonImmutable::parse($event['end']) : $start->addDay();
        if ($end->lte($start)) {
            $end = $start->addDay();
        }

        $days = [];
        for ($d = $start; $d->lt($end) && count($days) < 14; $d = $d->addDay()) {
            $days[] = $d->toDateString();
        }

        return $days;
    }

    private function dateProperty(string $block, string $name): ?string
    {
        if (! preg_match('/^'.$name.'(?:;[^:\r\n]*)?:(\d{8})/m', $block, $m)) {
            return null;
        }

        return substr($m[1], 0, 4).'-'.substr($m[1], 4, 2).'-'.substr($m[1], 6, 2);
    }

    private function textProperty(string $block, string $name): string
    {
        if (! preg_match('/^'.$name.'(?:;[^:\r\n]*)?:(.*)$/m', $block, $m)) {
            return '';
        }

        $value = strtr(rtrim($m[1], "\r"), ['\\n' => "\n", '\\N' => "\n", '\\,' => ',', '\\;' => ';', '\\\\' => '\\']);

        return trim($value);
    }

    private function normalizeName(string $summary): string
    {
        $name = preg_replace('/\s*\(belum pasti\)\s*/i', ' ', $summary);
        $name = preg_replace('/^joint holiday for\s+/i', 'Cuti Bersama ', $name);
        $name = preg_replace('/^joint holiday\b\s*/i', 'Cuti Bersama ', $name);
        $name = preg_replace('/\bgood friday\b/i', 'Wafat Yesus Kristus', $name);

        return trim(preg_replace('/\s+/', ' ', $name));
    }
}
