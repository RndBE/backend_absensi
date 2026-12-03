<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'fcm' => [
        'server_key' => env('FCM_SERVER_KEY'),
        'http_verify' => env('FCM_HTTP_VERIFY', true),
        'ca_file' => env('FCM_CA_FILE'),
    ],

    'face_verification' => [
        'url' => env('FACE_SERVICE_URL', 'http://127.0.0.1:5001'),
        'timeout' => env('FACE_SERVICE_TIMEOUT', 15),
        // Bila layanan wajah tidak bisa dihubungi: block (bawaan, presensi ditolak, jadi tidak ada
        // yang bisa clock in atas nama orang lain), review (presensi dicatat dan ditandai untuk HR),
        // atau allow (diloloskan tanpa tanda, tidak aman).
        'when_unavailable' => env('FACE_SERVICE_WHEN_UNAVAILABLE', 'block'),
    ],

    'tomtom' => [
        'key' => env('TOMTOM_API_KEY', ''),
    ],

    'daily' => [
        'url' => env('DAILY_APP_URL', 'http://127.0.0.1:8001'),
        'internal_secret' => env('DAILY_INTERNAL_SECRET'),
        'verify_ssl' => env('DAILY_VERIFY_SSL', true),
        // Periode payroll (Y-m, dipisah koma) yang sengaja dibuat tanpa potongan laporan harian.
        'skip_penalty_periods' => array_values(array_filter(array_map('trim', explode(',', (string) env('DAILY_REPORT_PENALTY_SKIP_PERIODS', ''))))),
    ],

    'payroll' => [
        // Pasangan periode:employee_id (dipisah koma) yang lemburnya sengaja tidak dibayar di periode itu.
        'skip_overtime' => array_values(array_filter(array_map('trim', explode(',', (string) env('PAYROLL_SKIP_OVERTIME', ''))))),

        // Tanggal (Y-m-d) denda keterlambatan LHP mulai berlaku, sejak diumumkan. LHP yang batas
        // pengumpulannya sebelum tanggal ini tidak didenda walau dikumpulkan sesudahnya. Kosong = semua.
        'lhp_late_penalty_from' => env('LHP_LATE_PENALTY_FROM') ?: null,

        // Potongan terlambat clock in per hari menurut Level KPI, berlaku mulai periode (Y-m) di bawah.
        // Format env: "L2:25000,L3:20000,L4:15000". Level lain / tanpa level memakai tarif di data payroll.
        'late_penalty_by_level_from' => env('PAYROLL_LATE_PENALTY_BY_LEVEL_FROM', '2026-10'),
        'late_penalty_by_level' => collect(explode(',', (string) env('PAYROLL_LATE_PENALTY_BY_LEVEL', 'L2:25000,L3:20000,L4:15000')))
            ->mapWithKeys(function ($pair) {
                [$code, $rate] = array_pad(explode(':', trim($pair), 2), 2, null);

                return $code !== null && is_numeric($rate) ? [strtoupper(trim($code)) => (float) $rate] : [];
            })
            ->all(),
    ],

    'team_attendance' => [
        // ID karyawan (dipisah koma) yang tidak ditampilkan di Presensi Tim, mis. akun demo App Store.
        'hidden_employee_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('TEAM_ATTENDANCE_HIDDEN_EMPLOYEE_IDS', ''))))),
        // Pengecualian per pelihat: "pelihat:id|id;pelihat:id". Pelihat yang tercantum HANYA
        // melihat karyawan yang disebut, menggantikan aturan level/departemen. Contoh "6:43;43:6".
        // Tanpa id ("6:") menutup Presensi Tim untuk pelihat itu.
        'custom_views' => collect(explode(';', (string) env('TEAM_ATTENDANCE_CUSTOM_VIEWS', '')))
            ->mapWithKeys(function (string $pair) {
                [$viewer, $ids] = array_pad(explode(':', $pair, 2), 2, '');
                $ids = array_values(array_filter(array_map('intval', explode('|', $ids))));

                return (int) $viewer > 0 ? [(int) $viewer => $ids] : [];
            })
            ->all(),
    ],

    // Cadangan import hari libur untuk tahun yang SKB-nya belum dicatat di kode. Hasilnya selalu
    // ditinjau HR di halaman preview sebelum disimpan.
    'holiday_calendar' => [
        'ics_url' => env('HOLIDAY_CALENDAR_ICS_URL', 'https://calendar.google.com/calendar/ical/id.indonesian%23holiday%40group.v.calendar.google.com/public/basic.ics'),
        'timeout' => (int) env('HOLIDAY_CALENDAR_TIMEOUT', 15),
    ],

    'violation_report' => [
        'form_url' => env('VIOLATION_REPORT_FORM_URL', 'https://tinyurl.com/PELAPORAN-PELANGGARAN-ATC'),
    ],

    'whatsapp' => [
        'endpoint' => env('WHATSAPP_ENDPOINT', 'http://127.0.0.1:3000/client/sendMessage/beacon'),
        'api_key' => env('WHATSAPP_API_KEY'),
        'timeout' => env('WHATSAPP_TIMEOUT', 15),
    ],

    // Kunci MASUK: dipakai memvalidasi sistem lain yang memanggil API HRIS
    // (mis. inventory membaca data pegawai). Bukan untuk memanggil orang lain.
    // Nilainya harus sama dengan HRIS_API_KEY di .env sistem pemanggil.
    'hris_api' => [
        'key' => env('HRIS_API_KEY'),
    ],

    // Integrasi inventory (BE-INVENTORY). Inventory tetap pemilik data aset —
    // HRIS memanggilnya saat halaman dibuka, tidak menyalin datanya.
    // Dokumentasi endpoint: be-inventory/docs/api-hris-aset-karyawan.md
    'inventory' => [
        'url' => env('INVENTORY_URL'),
        // Harus sama persis dengan INVENTORY_API_KEY di .env inventory.
        // Kalau diganti, kedua sisi harus diganti bersamaan atau HRIS langsung 401.
        'api_key' => env('INVENTORY_API_KEY'),
        'timeout' => env('INVENTORY_TIMEOUT', 5),
    ],

    // Integrasi AI kantor "Tessa" — MENGIKUTI role HRIS.
    // Payroll/slip gaji TIDAK pernah diekspos ke Tessa (lihat middleware tessa.actor).
    'tessa' => [
        // Service key: HANYA untuk /tessa/ping & /tessa/session (menukar kredensial karyawan
        // jadi token per-user). Aksi & baca berikutnya memakai token karyawan itu, sehingga
        // kapabilitasnya mengikuti role HRIS orang tsb — tidak bisa naik pangkat.
        'api_key' => env('TESSA_API_KEY'),
        // Batasi Tessa ke satu perusahaan tertentu (opsional). Kosong = semua perusahaan.
        'company_id' => env('TESSA_COMPANY_ID'),
    ],

];
