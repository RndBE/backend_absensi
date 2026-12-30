<?php

namespace App\Support;

/**
 * Mengenali hari besar dari nama hari liburnya, supaya Kalender bisa menampilkan gambar yang sesuai.
 *
 * Namanya datang dari SKB, kalender online, atau ketikan HR, jadi ejaannya bisa berbeda-beda. Nama
 * yang tidak dikenal (misalnya libur perusahaan) menghasilkan null dan memakai gambar umum.
 */
class HolidayTheme
{
    /** Diperiksa berurutan: "Lebaran Haji" sebelum "Lebaran", "Tahun Baru Imlek" sebelum "Tahun Baru". */
    private const PATTERNS = [
        'eid_al_adha' => 'id[uh]l\s*adha|lebaran haji|hari raya (haji|kurban|qurban)|eid al-adha',
        'eid_al_fitr' => 'id[uh]l\s*fitri|lebaran|eid al-fitr',
        'isra_miraj' => "isra'?\s*(dan |wal |& )?mi.?k?raj",
        'prophet_birthday' => 'maulid|maulud',
        'chinese_new_year' => 'imlek|kongzili|chinese new year|lunar new year',
        'nyepi' => 'nyepi|tahun baru saka',
        'islamic_new_year' => 'muharr?am|tahun baru (islam|hijri)|islamic new year',
        'good_friday' => 'wafat\w* (tuhan |nabi )?(yesus|isa\b)|jumat agung|good friday',
        'easter' => 'paskah|kebangkitan (tuhan |nabi )?(yesus|isa\b)|easter',
        'ascension' => 'kenaikan (tuhan |nabi )?(yesus|isa\b)|ascension',
        'christmas' => '\bnatal\b|kelahiran (tuhan |nabi )?(yesus|isa\b)|christmas',
        'vesak' => 'waisak|vesak',
        'labour_day' => 'hari buruh|may day|labou?r day',
        'pancasila' => 'pancasila',
        'independence' => 'kemerdekaan|\bhut (ri\b|republik)|independence day',
        'new_year' => 'tahun baru|new year',
    ];

    public static function of(string $name): ?string
    {
        foreach (self::PATTERNS as $theme => $pattern) {
            if (preg_match("/$pattern/iu", $name)) {
                return $theme;
            }
        }

        // Cuti bersama yang tidak menyebut hari rayanya punya gambar sendiri.
        return self::isCollectiveLeave($name) ? 'collective_leave' : null;
    }

    public static function isCollectiveLeave(string $name): bool
    {
        return (bool) preg_match('/cuti bersama|joint holiday/i', $name);
    }
}
