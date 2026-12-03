<?php

namespace Tests\Unit;

use App\Services\OnlineHolidayCalendarProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class OnlineHolidayCalendarProviderTest extends TestCase
{
    /** Potongan format asli kalender Google "Hari Libur di Indonesia" (baris dilipat, \, dan \n). */
    public const ICS = "BEGIN:VCALENDAR\r\n"
        ."PRODID:-//Google Inc//Google Calendar 70.9054//EN\r\n"
        ."VERSION:2.0\r\n"
        .self::EVENT_NEWYEAR
        .self::EVENT_IMLEK_LEAVE
        .self::EVENT_GOOD_FRIDAY_LEAVE
        .self::EVENT_EASTER
        .self::EVENT_EID_ADHA
        .self::EVENT_TWO_DAY
        .self::EVENT_OTHER_YEAR
        .self::EVENT_SAME_DAY_A
        .self::EVENT_SAME_DAY_B
        ."END:VCALENDAR\r\n";

    private const EVENT_NEWYEAR = "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20280101\r\nDTEND;VALUE=DATE:20280102\r\nDESCRIPTION:Hari libur nasional\r\nSUMMARY:Hari Tahun Baru\r\nEND:VEVENT\r\n";

    private const EVENT_IMLEK_LEAVE = "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20280125\r\nDTEND;VALUE=DATE:20280126\r\nDESCRIPTION:Hari libur nasional\r\nSUMMARY:Cuti Bersama Tahun Baru Imlek\r\nEND:VEVENT\r\n";

    private const EVENT_GOOD_FRIDAY_LEAVE = "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20280413\r\nDTEND;VALUE=DATE:20280414\r\nDESCRIPTION:Hari libur nasional\r\nSUMMARY:Joint Holiday for Good Friday\r\nEND:VEVENT\r\n";

    private const EVENT_EASTER = "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20280416\r\nDTEND;VALUE=DATE:20280417\r\n"
        ."DESCRIPTION:Perayaan\\nUntuk menyembunyikan kalender perayaan\\, buka Setelan\r\n  Google Kalender > Hari libur di Indonesia\r\n"
        ."SUMMARY:Hari Paskah\r\nEND:VEVENT\r\n";

    private const EVENT_EID_ADHA = "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20280505\r\nDTEND;VALUE=DATE:20280506\r\n"
        ."DESCRIPTION:Hari libur nasional\\nTanggal bersifat tentatif dan dapat beruba\r\n h.\r\n"
        ."SUMMARY:Idul Adha (Lebaran Haji) (belum pasti)\r\nEND:VEVENT\r\n";

    private const EVENT_TWO_DAY = "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20280222\r\nDTEND;VALUE=DATE:20280224\r\nDESCRIPTION:Hari libur nasional\r\nSUMMARY:Hari Idul Fitri (belum pasti)\r\nEND:VEVENT\r\n";

    private const EVENT_OTHER_YEAR = "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20271225\r\nDTEND;VALUE=DATE:20271226\r\nDESCRIPTION:Hari libur nasional\r\nSUMMARY:Hari Raya Natal\r\nEND:VEVENT\r\n";

    private const EVENT_SAME_DAY_A = "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20280601\r\nDTEND;VALUE=DATE:20280602\r\nDESCRIPTION:Hari libur nasional\r\nSUMMARY:Hari Lahir Pancasila\r\nEND:VEVENT\r\n";

    private const EVENT_SAME_DAY_B = "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20280601\r\nDTEND;VALUE=DATE:20280602\r\nDESCRIPTION:Perayaan\r\nSUMMARY:Hari Susu Sedunia\r\nEND:VEVENT\r\n";

    public function test_parses_categories_names_and_tentative_flags_for_one_year(): void
    {
        $items = collect(app(OnlineHolidayCalendarProvider::class)->parse(self::ICS, 2028))->keyBy('date');

        $this->assertSame(
            ['2028-01-01', '2028-01-25', '2028-02-22', '2028-02-23', '2028-04-13', '2028-04-16', '2028-05-05', '2028-06-01'],
            $items->keys()->all(),
        );

        $this->assertSame(['date' => '2028-01-01', 'name' => 'Hari Tahun Baru', 'category' => 'national', 'tentative' => false], $items['2028-01-01']);
        $this->assertSame('collective', $items['2028-01-25']['category']);
        $this->assertSame('Cuti Bersama Wafat Yesus Kristus', $items['2028-04-13']['name']);
        $this->assertSame('collective', $items['2028-04-13']['category']);
        $this->assertSame('observance', $items['2028-04-16']['category']);

        $this->assertSame('Idul Adha (Lebaran Haji)', $items['2028-05-05']['name']);
        $this->assertTrue($items['2028-05-05']['tentative']);
        $this->assertSame('national', $items['2028-05-05']['category']);

        // DTEND eksklusif: acara dua hari jadi dua tanggal.
        $this->assertSame('Hari Idul Fitri', $items['2028-02-23']['name']);
        $this->assertTrue($items['2028-02-23']['tentative']);

        // Satu tanggal, dua acara: libur nasional menang atas perayaan.
        $this->assertSame('Hari Lahir Pancasila', $items['2028-06-01']['name']);
        $this->assertSame('national', $items['2028-06-01']['category']);
    }

    public function test_fetches_the_configured_calendar(): void
    {
        config(['services.holiday_calendar.ics_url' => 'https://calendar.example.test/holidays.ics']);
        Http::fake(['calendar.example.test/*' => Http::response(self::ICS)]);

        $items = app(OnlineHolidayCalendarProvider::class)->forYear(2027);

        $this->assertSame([['date' => '2027-12-25', 'name' => 'Hari Raya Natal', 'category' => 'national', 'tentative' => false]], $items);
    }

    public function test_failed_or_non_calendar_response_throws(): void
    {
        config(['services.holiday_calendar.ics_url' => 'https://calendar.example.test/holidays.ics']);
        Http::fake(['calendar.example.test/*' => Http::response('<html>blocked</html>', 200)]);

        $this->expectException(RuntimeException::class);
        app(OnlineHolidayCalendarProvider::class)->forYear(2028);
    }
}
