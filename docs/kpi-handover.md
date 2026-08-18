# Modul KPI — Serah Terima

Titik masuk untuk sesi agent baru yang melanjutkan modul KPI. Isinya **keadaan** dan
**jebakan**, bukan penjelasan rancangan — itu ada di `docs/kpi-modul.md`.

Diverifikasi 18 Agustus 2026 terhadap basis data lokal *dan* produksi. Setiap angka di
bawah hasil query, bukan ingatan.

---

## 1. Urutan baca

| # | Berkas | Isinya | Kapan dibaca |
|---|---|---|---|
| 1 | `kpi-framework.md` (akar repo) | Bab 1–12, **normatif** — bobot, rubrik, aturan pembekuan | Sebelum mengubah aturan penilaian apa pun |
| 2 | `docs/kpi-modul.md` | Dokumentasi implementasi: peta berkas, aturan, keputusan | Sebelum menyentuh kode |
| 3 | `docs/kpi-konfirmasi-rantai-kerja.md` | Lembar konfirmasi rantai kerja + pertanyaan terbuka ke manajer | Saat kerja di peta rantai kerja |
| 4 | Dokumen ini | Keadaan hari ini, perintah, jebakan | Pertama, untuk orientasi |

Kalau `kpi-framework.md` dan kode berbeda, **framework yang benar** — kecuali dokumen
ini mencatat penyimpangan yang disengaja.

---

## 2. Keadaan hari ini

Lokal dan produksi **tidak sinkron datanya**. Ini disengaja: produksi dipakai manajer,
lokal cuma hasil seeder.

| | Lokal | Produksi (`hris.awass.site`) |
|---|---|---|
| Commit | `50b5dd0` | `50b5dd0` |
| Periode | `Uji Coba Semester I 2026` — **`open`** sejak 10 Agu 15:58 | periode yang sama — **`draft`**, `opened_at` masih null |
| Snapshot periode | ada | **0 level, 0 indikator** (belum dibekukan) |
| `kpi_work_relations` | 79 | **108** (77 `seeder` + 31 `manual`) |
| Rantai unik | 13 | **14** |
| Indikator | — | 67, **0 di antaranya per orang** |
| Penilaian terisi | 0 | **0** |
| Migrasi | 23 KPI, semua `Ran` | 23 KPI, semua `Ran`, **0 pending** |

Test: `OK (62 tests, 182 assertions)`.

### Yang sedang berjalan

Keempat manajer sudah membuka tautan tinjauannya dan **sedang menyunting**:

| Reviewer | Dibuka | Terakhir |
|---|---|---|
| Wahyu Nurul Haryanto | 11× | 18 Agu 09:09 |
| Muhammad Subarkah | 11× | 18 Agu 10:07 |
| Nofiyanto | 9× | 18 Agu 11:22 |
| Dewi Setiawati | 5× | 18 Agu 11:21 |

`kpi_work_chain_edit_logs` mencatat 5 tindakan hari ini, semuanya `add_pairs` —
Subarkah 3×, Nofiyanto 2×, menghasilkan 10 pasangan baru pada label *Riset*,
*Website inventory*, *SPK*, *Target penyelesaian proyek*, *Kustomisasi item*.
**Belum ada penghapusan.**

Dari 31 baris `manual`, **21 tidak diketahui pembuatnya** — dibuat 14 Agu 16:48–16:55,
sebelum tabel log terpasang. Tiga label: Sourcing (4), Riset (16), HRIS (1).

---

## 3. Perintah

### Lokal

```bash
php artisan migrate --seed
php -d memory_limit=1G vendor/bin/phpunit --filter Kpi
```

`php artisan test` kehabisan memori; `-d memory_limit` tidak diteruskan ke subprosesnya,
jadi panggil `phpunit` langsung seperti di atas.

### Tautan tinjauan manajer

```bash
php artisan kpi:review-links --list
```

Tautannya **hanya tampil sekali** saat diterbitkan — yang tersimpan cuma sha256-nya.
Kalau hilang, terbitkan ulang (`kpi:review-links`); yang lama otomatis dicabut.
`--name` untuk satu orang, `--revoke-all` untuk mencabut semua.

### Produksi

PHP di server **wajib 8.3** — `php` telanjang di PATH menunjuk 8.2 dan gagal di
`platform_check.php`:

```bash
ssh server3 "cd /var/www/vhosts/awass.site/hris.awass.site && /opt/plesk/php/8.3/bin/php artisan migrate:status"
```

Deploy:

```bash
ssh server3 "plesk ext git --async-deploy -domain hris.awass.site -name backend_absensi.git"
```

Docroot **bukan** repo git — Plesk mendorong berkas dari bare repo di
`/var/www/vhosts/awass.site/git/backend_absensi.git`. `git log` di docroot akan gagal;
verifikasi versi dengan `grep` ke berkas yang berubah.

Build aset di server:

```bash
/opt/plesk/php/8.3/bin/php artisan view:cache && npm run build
```

---

## 4. Aturan yang tidak boleh dilanggar

1. **`manager_id` ≠ `approver_id`.** `manager_id` garis komando, dibaca `KpiAssessorMap`
   dan `KpiWorkChainOverseers`. `approver_id` persetujuan dokumen (cuti, reimburse).
   Keduanya di tabel yang sama. Mengubah `approver_id` merusak alur di luar KPI.

2. **Kolom `source` menentukan kepemilikan baris.** `KpiOrgWiringSeeder` hanya menghapus
   baris `source = 'seeder'` yang tidak ada di daftarnya. Baris `manual` — termasuk semua
   suntingan manajer — tidak disentuh. Jangan pernah menghapus tanpa menyaring `source`.

3. **Satu label boleh muncul di banyak baris.** Pasangan dibuat kartesian `from × to`;
   satu baris tidak bisa menyatakan sisi yang asimetris. Merapikan duplikat label akan
   menghancurkan relasinya.

4. **"Mengetahui" tidak disimpan.** Diturunkan saat tampil oleh `KpiWorkChainOverseers`
   dari `manager_id` peserta, berhenti di L2, tanpa L1 dan tanpa peserta langsung.
   Nol baris di basis data. Tiga rancangan sebelumnya (`nature`, `oversight_side`, kolom
   khusus) sudah dicoba dan dibuang — jangan diulang.

5. **Indikator per orang lewat `KpiIndicatorSet` saja.** Satu kelas, lima pembaca.
   Aturannya: indikator ber-`employee_id` menggantikan indikator umum **pada kategori
   yang sama**. Menyalin logikanya ke pemanggil akan membuat lima jawaban berbeda.

6. **Pembekuan periode (Bab 7.2).** Begitu periode `open`, bobot dan indikator dibekukan
   ke snapshot. `is_cross_functional` **tidak** ikut dibekukan — lihat §6.

---

## 5. Jebakan yang sudah memakan waktu

| Gejala | Sebab | Obat |
|---|---|---|
| CSS produksi 91 kB (harusnya 103 kB), kelas hilang | `tailwind.config.js:5` memindai `storage/framework/views/*.php`; build tanpa `view:cache` melihat lebih sedikit kelas | `view:cache` **lalu** `npm run build`. Kena 2×. |
| `npm run build` gagal senyap | `public/build/assets` berbalik jadi `root:root` → `EACCES`; kalau keluarannya di-`grep`, kegagalannya tak terlihat | `chown -R demo_awass:psacln public/build`. Kena 2× — **penyebab berbaliknya belum diketahui**. |
| `php artisan` fatal di server | PATH menunjuk PHP 8.2, `composer.json` minta ≥ 8.3 | pakai `/opt/plesk/php/8.3/bin/php` |
| `migrate:status \| grep -i pending` kosong padahal ada masalah | perintahnya fatal duluan; `grep` melihat 0 baris dan terlihat seperti "aman" | jangan `grep` keluaran artisan sebelum memastikan perintahnya jalan |
| Migrasi gagal: `Undefined constant KpiWorkRelation::NATURE_*` | migrasi memanggil konstanta kelas aplikasi yang sudah dihapus | migrasi tidak boleh bergantung pada kode aplikasi — pakai literal |
| MySQL: `Cannot drop index ... needed in a foreign key constraint` | indeks yang dihapus dipakai FK | buat indeks pengganti dulu, baru hapus |
| Blade tidak mengenali direktif | `pengawasan@endif` — `@` menempel di karakter kata | beri spasi; `KpiViewCompileTest` menangkap ini |

---

## 6. Terbuka

**Keamanan — belum ditindak, aplikasi sudah di domain publik.** 35 dari 39 akun karyawan
berkata sandi `password`. `.env` produksi masih `APP_ENV=local` dan `APP_DEBUG=true`.
Keduanya keputusan pemilik sistem, jadi tidak saya ubah — tapi `APP_DEBUG=true` di domain
publik membocorkan jejak tumpukan dan isi konfigurasi ke siapa pun yang memicu error.

Sisanya:

- **21 baris `manual` tanpa jejak pembuat** (§2) — perlu dikonfirmasi ke manajer atau dihapus.
- **Pertanyaan Q3, Q4, Q5, Q7, Q8, Q9, Q10** di `docs/kpi-konfirmasi-rantai-kerja.md` belum dijawab.
- **Periode produksi masih `draft`** dan belum punya snapshot. Membukanya membekukan bobot
  dan indikator — jangan dibuka sebelum peta rantai kerja selesai dikonfirmasi.
- **`is_cross_functional` tidak ikut dibekukan** ke snapshot periode. Mengubahnya setelah
  pengisian jalan menggeser siapa yang dinilai — dilarang Bab 7.2, tapi tidak dipaksakan kode.
- **`fillAutoScores()` masih no-op** — indikator bersumber absensi belum ditandai.
- **Porsi skor silang 5% untuk L4** mungkin terlalu kecil; belum ditinjau.
- **Direksi (L1) di baris "Diketahui"** — belum diputuskan apakah ikut ditampilkan.
- **Berkas sampah di akar produksi**: `sToken');` — 11 KB keluaran `less --help`, milik
  `root`, tertanggal 8 Juni. Bukan dari kerja KPI. Aman dihapus, belum saya hapus.

---

## 7. Kalau seeder mau dijalankan ulang

`KpiOrgWiringSeeder` **melarang dirinya** dijalankan di tengah periode yang sudah dibuka —
larangannya di docblock, **tidak dipaksakan kode**, jadi seeder tetap jalan kalau dipanggil.

Batas aman: selama `kpi_cross_layer_a` dan `kpi_cross_layer_b` masih 0 baris. Buktikan
dulu, jangan diasumsikan.

Satu risiko yang belum pernah terjadi tapi nyata: manajer bisa **menghapus** pasangan lewat
tautan tinjauan. Kalau yang dihapus itu baris `source = 'seeder'`, menjalankan ulang seeder
akan **menghidupkannya kembali** — penghapusan manajer hilang tanpa jejak. Per hari ini
belum ada penghapusan (log cuma berisi `add_pairs`), tapi cek `kpi_work_chain_edit_logs`
untuk `delete_pair` sebelum seeding ulang.
