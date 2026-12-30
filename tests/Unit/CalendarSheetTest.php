<?php

namespace Tests\Unit;

use App\Support\CalendarSheet;
use App\Support\HolidayTheme;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Gambar, status, dan pita di Kalender portal. Aturannya sama dengan KalenderPage di app. */
class CalendarSheetTest extends TestCase
{
    private const WORKDAY = ['name' => 'Pagi', 'time' => '08:00 - 17:00', 'is_off' => false];

    private const DAY_OFF = ['name' => 'Libur', 'time' => null, 'is_off' => true];

    private static function item(string $type, string $title = 'X', ?string $detail = null, ?string $range = null): array
    {
        return ['type' => $type, 'title' => $title, 'detail' => $detail, 'range' => $range];
    }

    private static function holiday(string $name): array
    {
        return self::item('holiday', $name) + [
            'theme' => HolidayTheme::of($name),
            'is_collective_leave' => HolidayTheme::isCollectiveLeave($name),
        ];
    }

    private static function leave(string $name, string $category, ?string $theme): array
    {
        return self::item('leave', $name) + ['category' => $category, 'theme' => $theme];
    }

    #[DataProvider('days')]
    public function test_the_picture_and_status_follow_the_day(?array $schedule, array $items, ?string $kind, ?string $status): void
    {
        $day = ['date' => '2027-01-12', 'schedule' => $schedule, 'items' => $items];

        $this->assertSame($kind, CalendarSheet::scene($day)['kind'] ?? null);
        $this->assertSame($status, CalendarSheet::status($day));
    }

    public static function days(): array
    {
        return [
            'hari kerja biasa' => [self::WORKDAY, [], 'hours', 'Pagi'],
            'libur mingguan' => [self::DAY_OFF, [], 'sea', 'Anda libur'],
            'tanggal merah' => [self::DAY_OFF, [self::holiday('Idul Fitri'), self::item('birthday')], 'picture', 'Idul Fitri'],
            'libur perusahaan' => [self::DAY_OFF, [self::holiday('Libur Perusahaan')], 'hills', 'Libur Perusahaan'],
            'masuk di tanggal merah' => [self::WORKDAY, [self::holiday('Idul Fitri')], 'picture', 'Pagi'],
            'cuti sendiri' => [null, [self::leave('Cuti Tahunan', 'cuti', 'leave')], 'picture', 'Cuti Tahunan'],
            'cuti duka' => [null, [self::leave('Cuti Duka', 'cuti', null)], 'sea', 'Cuti Duka'],
            'izin datang terlambat' => [self::WORKDAY, [self::leave('Izin Datang Terlambat', 'izin', 'permission')], 'picture', 'Izin Datang Terlambat'],
            'sakit saat ada acara' => [null, [self::item('event'), self::leave('Sakit', 'sakit', 'sick')], 'picture', 'Sakit'],
            'cuti rekan bukan cuti sendiri' => [self::WORKDAY, [self::item('colleague') + ['category' => 'sakit']], 'hours', 'Pagi'],
            'wfh' => [self::WORKDAY, [self::item('wfh')], 'home', 'Pagi'],
            'ulang tahun' => [self::WORKDAY, [self::item('birthday')], 'cake', 'Pagi'],
            'acara mengalahkan ulang tahun' => [self::WORKDAY, [self::item('event'), self::item('birthday')], 'hours', 'Pagi'],
            'di luar masa kerja' => [null, [], null, null],
        ];
    }

    public function test_collective_leave_shows_its_holiday_with_a_suitcase(): void
    {
        $scene = fn (string $name) => CalendarSheet::scene(['schedule' => self::DAY_OFF, 'items' => [self::holiday($name)]]);

        $this->assertSame(['kind' => 'picture', 'theme' => 'eid_al_fitr', 'is_collective_leave' => false], $scene('Hari Raya Idul Fitri 1448 Hijriah'));
        $this->assertSame(['kind' => 'picture', 'theme' => 'eid_al_fitr', 'is_collective_leave' => true], $scene('Cuti Bersama Idul Fitri 1448 Hijriah'));
        $this->assertSame(['kind' => 'picture', 'theme' => 'collective_leave', 'is_collective_leave' => false], $scene('Cuti Bersama'));
    }

    public function test_the_clock_shows_the_shift_and_the_event(): void
    {
        $scene = fn (string $detail) => CalendarSheet::scene([
            'schedule' => self::WORKDAY,
            'items' => [self::item('event', 'Rapat', $detail)],
        ]);

        $this->assertSame(['start' => 480, 'end' => 1020], $scene('09:00 - 12:30')['shift']);
        $this->assertSame(['start' => 540, 'end' => 750], $scene('09:00 - 12:30')['event']);
        $this->assertSame(['start' => 540, 'end' => null], $scene('Mulai 09:00')['event']);
        $this->assertTrue($scene('Sepanjang hari')['all_day']);
    }

    public function test_a_repeating_event_of_one_day_has_no_band(): void
    {
        $days = [
            ['date' => '2027-01-12', 'items' => [self::item('event', 'Rapat', range: 'Setiap Selasa')]],
            ['date' => '2027-01-13', 'items' => [self::item('event', 'Gathering', range: '13 - 14 Januari 2027 · Setiap tahun')]],
        ];

        $this->assertSame(['2027-01-13'], array_keys(CalendarSheet::bands($days)));
    }

    public function test_bands_join_the_dates_of_one_range_within_a_week(): void
    {
        // 15 Januari 2027 hari Jumat; pitanya putus di pergantian minggu, 17 ke 18.
        $days = array_map(fn (int $date) => [
            'date' => "2027-01-$date",
            'items' => $date <= 18 ? [self::item('leave', 'Cuti', range: '15 - 18 Januari 2027') + ['category' => 'cuti']] : [],
        ], range(15, 19));
        $days[4]['items'] = [self::item('event', 'Rapat'), self::item('colleague', 'Siti', range: '19 - 20 Januari 2027')];

        $bands = CalendarSheet::bands($days);

        $this->assertSame(['2027-01-15', '2027-01-16', '2027-01-17', '2027-01-18'], array_keys($bands), 'tanpa cuti rekan');
        $this->assertSame([false, true], [$bands['2027-01-15']['joins_previous'], $bands['2027-01-15']['joins_next']]);
        $this->assertSame([true, true], [$bands['2027-01-16']['joins_previous'], $bands['2027-01-16']['joins_next']]);
        $this->assertSame([true, false], [$bands['2027-01-17']['joins_previous'], $bands['2027-01-17']['joins_next']]);
        $this->assertSame([false, false], [$bands['2027-01-18']['joins_previous'], $bands['2027-01-18']['joins_next']]);
    }
}
