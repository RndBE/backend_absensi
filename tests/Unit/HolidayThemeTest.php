<?php

namespace Tests\Unit;

use App\Services\OfficialNationalHolidayProvider;
use App\Support\CalendarPictures;
use App\Support\HolidayTheme;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HolidayThemeTest extends TestCase
{
    #[DataProvider('names')]
    public function test_a_holiday_is_recognised_from_its_name(string $name, ?string $theme): void
    {
        $this->assertSame($theme, HolidayTheme::of($name));
    }

    public static function names(): array
    {
        return array_map(null, ...[
            array_keys($names = [
                'Tahun Baru 2027 Masehi' => 'new_year',
                'Malam Tahun Baru' => 'new_year',
                'Tahun Baru Imlek 2578 Kongzili' => 'chinese_new_year',
                'Hari Suci Nyepi Tahun Baru Saka 1949' => 'nyepi',
                'Tahun Baru Islam 1449 Hijriah' => 'islamic_new_year',
                'Satu Muharam / Tahun Baru Hijriah' => 'islamic_new_year',
                'Isra Mikraj Nabi Muhammad SAW 1448 Hijriah' => 'isra_miraj',
                "Isra' Mi'raj Nabi Muhammad" => 'isra_miraj',
                'Maulid Nabi Muhammad SAW' => 'prophet_birthday',
                'Hari Raya Idul Fitri 1448 Hijriah' => 'eid_al_fitr',
                'Hari Idulfitri' => 'eid_al_fitr',
                'Libur Lebaran' => 'eid_al_fitr',
                'Hari Raya Idul Adha 1448 Hijriah' => 'eid_al_adha',
                'Idul Adha (Lebaran Haji)' => 'eid_al_adha',
                'Wafat Yesus Kristus' => 'good_friday',
                'Wafat Isa Almasih' => 'good_friday',
                'Kebangkitan Yesus Kristus (Paskah)' => 'easter',
                'Kenaikan Isa Al Masih' => 'ascension',
                'Kelahiran Yesus Kristus' => 'christmas',
                'HARI RAYA NATAL' => 'christmas',
                'Hari Raya Waisak 2571 BE' => 'vesak',
                'Hari Buruh Internasional' => 'labour_day',
                'Hari Lahir Pancasila' => 'pancasila',
                'Hari Proklamasi Kemerdekaan Republik Indonesia' => 'independence',
                'HUT RI ke-82' => 'independence',
                'Cuti Bersama Kelahiran Yesus Kristus' => 'christmas',
                'Cuti Bersama' => 'collective_leave',
                'Libur Perusahaan' => null,
                'HUT Perusahaan' => null,
                'Dies Natalis' => null,
                'Hari Kebangkitan Nasional' => null,
            ]),
            array_values($names),
        ]);
    }

    public function test_every_official_holiday_has_its_own_picture(): void
    {
        $official = new OfficialNationalHolidayProvider;

        foreach ([2025, 2026, 2027] as $year) {
            foreach ([...array_values($official->forYear($year)), ...array_values($official->collectiveLeaveForYear($year))] as $name) {
                $this->assertArrayHasKey(HolidayTheme::of($name) ?? '', CalendarPictures::LAYERS, $name);
                $this->assertNotSame('collective_leave', HolidayTheme::of($name), "$name mengikuti hari rayanya");
            }
        }
    }

    public function test_only_collective_leave_is_marked_as_such(): void
    {
        $this->assertTrue(HolidayTheme::isCollectiveLeave('Cuti Bersama Idul Fitri 1448 Hijriah'));
        $this->assertFalse(HolidayTheme::isCollectiveLeave('Hari Raya Idul Fitri 1448 Hijriah'));
    }
}
