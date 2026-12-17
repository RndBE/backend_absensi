@extends('admin.layouts.app')
@section('title', 'Pengaturan Presensi')

@section('content')
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />

<form action="{{ route('admin.attendance-settings.update') }}" method="POST">
    @csrf @method('PUT')

    <div class="flex items-center justify-between mb-5">
        <h3 class="text-[15px] font-bold text-gray-900 flex items-center gap-2">
            <span class="material-symbols-outlined text-[20px]">settings</span> Pengaturan Presensi
        </h3>
        <button type="submit" class="inline-flex items-center gap-1.5 px-5 py-2.5 text-[13px] font-semibold text-white bg-gradient-to-br from-indigo-600 to-indigo-500 rounded-lg shadow-sm hover:-translate-y-0.5 transition-all cursor-pointer">
            <span class="material-symbols-outlined text-[16px]">save</span> Simpan Pengaturan
        </button>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">

        {{-- ═══════════ LOKASI KANTOR ═══════════ --}}
        <div class="bg-white rounded-xl border border-gray-200 shadow-sm">
            <div class="px-5 py-4 border-b border-gray-100 flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-indigo-500">location_on</span>
                <h4 class="text-[14px] font-bold text-gray-900">Lokasi Kantor</h4>
            </div>
            <div class="p-5 space-y-4">
                <div>
                    <label class="block text-[12px] font-semibold text-gray-600 mb-1.5">Alamat Kantor</label>
                    <input type="text" name="office_address" value="{{ $settings['office_address'] }}" placeholder="Jl. Contoh No. 123, Kota" class="w-full px-3 py-2.5 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 transition-all">
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-[12px] font-semibold text-gray-600 mb-1.5">Latitude</label>
                        <input type="text" name="office_latitude" id="latInput" value="{{ $settings['office_latitude'] }}" required class="w-full px-3 py-2.5 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 font-mono">
                    </div>
                    <div>
                        <label class="block text-[12px] font-semibold text-gray-600 mb-1.5">Longitude</label>
                        <input type="text" name="office_longitude" id="lngInput" value="{{ $settings['office_longitude'] }}" required class="w-full px-3 py-2.5 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 font-mono">
                    </div>
                </div>
                <div>
                    <label class="block text-[12px] font-semibold text-gray-600 mb-1.5">
                        Radius Clock-In (meter)
                        <span class="text-gray-400 font-normal">— min 50, max 1000</span>
                    </label>
                    <div class="flex items-center gap-3">
                        <input type="range" name="office_radius_meters" id="radiusSlider" min="50" max="1000" step="10" value="{{ $settings['office_radius_meters'] }}" class="flex-1 accent-indigo-500" oninput="updateRadius(this.value)">
                        <span id="radiusVal" class="min-w-[50px] text-center px-3 py-1.5 bg-indigo-50 text-indigo-700 text-[14px] font-black rounded-lg">{{ $settings['office_radius_meters'] }}</span>
                        <span class="text-[12px] text-gray-400">m</span>
                    </div>
                </div>
                {{-- Leaflet Map --}}
                <div class="rounded-lg overflow-hidden border border-gray-200" style="position: relative; z-index: 0;">
                    <div id="officeMap" style="height: 280px; width: 100%;"></div>
                </div>
                <p class="text-[10px] text-gray-400 flex items-center gap-1">
                    <span class="material-symbols-outlined text-[14px]">info</span>
                    Drag marker untuk mengubah lokasi kantor. Lingkaran biru menunjukkan radius clock-in.
                </p>
            </div>
        </div>

        {{-- ═══════════ ATURAN CLOCK-IN ═══════════ --}}
        <div class="bg-white rounded-xl border border-gray-200 shadow-sm">
            <div class="px-5 py-4 border-b border-gray-100 flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-emerald-500">fingerprint</span>
                <h4 class="text-[14px] font-bold text-gray-900">Aturan Clock-In</h4>
            </div>
            <div class="p-5 space-y-1">
                {{-- Photo Required --}}
                <label class="flex items-center justify-between p-3.5 rounded-lg border border-gray-100 hover:bg-gray-50 transition-all cursor-pointer group">
                    <div class="flex items-center gap-3">
                        <span class="material-symbols-outlined text-[20px] text-gray-400 group-hover:text-indigo-500 transition-colors">photo_camera</span>
                        <div>
                            <div class="text-[13px] font-semibold text-gray-800">Wajib Selfie</div>
                            <div class="text-[11px] text-gray-400">Karyawan harus foto selfie saat clock in/out</div>
                        </div>
                    </div>
                    <input type="checkbox" name="require_photo" value="1" {{ $settings['require_photo'] == '1' ? 'checked' : '' }}
                        class="w-5 h-5 accent-indigo-500 rounded cursor-pointer">
                </label>

                {{-- GPS Required --}}
                <label class="flex items-center justify-between p-3.5 rounded-lg border border-gray-100 hover:bg-gray-50 transition-all cursor-pointer group">
                    <div class="flex items-center gap-3">
                        <span class="material-symbols-outlined text-[20px] text-gray-400 group-hover:text-indigo-500 transition-colors">gps_fixed</span>
                        <div>
                            <div class="text-[13px] font-semibold text-gray-800">Wajib GPS</div>
                            <div class="text-[11px] text-gray-400">Lokasi karyawan harus terdeteksi saat presensi</div>
                        </div>
                    </div>
                    <input type="checkbox" name="require_gps" value="1" {{ $settings['require_gps'] == '1' ? 'checked' : '' }}
                        class="w-5 h-5 accent-indigo-500 rounded cursor-pointer">
                </label>

                {{-- Face Verification --}}
                <label class="flex items-center justify-between p-3.5 rounded-lg border border-gray-100 hover:bg-gray-50 transition-all cursor-pointer group">
                    <div class="flex items-center gap-3">
                        <span class="material-symbols-outlined text-[20px] text-gray-400 group-hover:text-indigo-500 transition-colors">face</span>
                        <div>
                            <div class="text-[13px] font-semibold text-gray-800">Verifikasi Wajah</div>
                            <div class="text-[11px] text-gray-400">Bandingkan selfie clock-in dengan foto profil karyawan</div>
                        </div>
                    </div>
                    <input type="checkbox" name="face_verification_enabled" value="1" {{ $settings['face_verification_enabled'] == '1' ? 'checked' : '' }}
                        class="w-5 h-5 accent-indigo-500 rounded cursor-pointer">
                </label>

                {{-- Allow Remote --}}
                <label class="flex items-center justify-between p-3.5 rounded-lg border border-gray-100 hover:bg-gray-50 transition-all cursor-pointer group" id="remoteToggle">
                    <div class="flex items-center gap-3">
                        <span class="material-symbols-outlined text-[20px] text-gray-400 group-hover:text-indigo-500 transition-colors">share_location</span>
                        <div>
                            <div class="text-[13px] font-semibold text-gray-800">Izinkan Clock-In Remote</div>
                            <div class="text-[11px] text-gray-400">Karyawan bisa clock in di luar radius kantor</div>
                        </div>
                    </div>
                    <input type="checkbox" name="allow_remote_clockin" value="1" {{ $settings['allow_remote_clockin'] == '1' ? 'checked' : '' }}
                        class="w-5 h-5 accent-indigo-500 rounded cursor-pointer" id="allowRemoteCheck" onchange="toggleRemoteOptions()">
                </label>

                {{-- Remote Sub-options --}}
                <div id="remoteOptions" class="{{ $settings['allow_remote_clockin'] == '1' ? '' : 'hidden' }} ml-8 space-y-1">
                    <label class="flex items-center justify-between p-3 rounded-lg border border-dashed border-gray-200 hover:bg-gray-50 transition-all cursor-pointer group">
                        <div class="flex items-center gap-3">
                            <span class="material-symbols-outlined text-[18px] text-gray-400 group-hover:text-amber-500 transition-colors">approval</span>
                            <div>
                                <div class="text-[12px] font-semibold text-gray-700">Butuh Approval</div>
                                <div class="text-[10px] text-gray-400">Clock-in remote harus disetujui atasan</div>
                            </div>
                        </div>
                        <input type="checkbox" name="remote_requires_approval" value="1" {{ $settings['remote_requires_approval'] == '1' ? 'checked' : '' }}
                            class="w-4.5 h-4.5 accent-amber-500 rounded cursor-pointer">
                    </label>
                    <label class="flex items-center justify-between p-3 rounded-lg border border-dashed border-gray-200 hover:bg-gray-50 transition-all cursor-pointer group">
                        <div class="flex items-center gap-3">
                            <span class="material-symbols-outlined text-[18px] text-gray-400 group-hover:text-amber-500 transition-colors">notes</span>
                            <div>
                                <div class="text-[12px] font-semibold text-gray-700">Wajib Catatan / Alasan</div>
                                <div class="text-[10px] text-gray-400">Karyawan harus isi alasan clock-in remote</div>
                            </div>
                        </div>
                        <input type="checkbox" name="remote_requires_notes" value="1" {{ $settings['remote_requires_notes'] == '1' ? 'checked' : '' }}
                            class="w-4.5 h-4.5 accent-amber-500 rounded cursor-pointer">
                    </label>
                </div>

                {{-- Clock in/out dari portal web --}}
                <label class="flex items-center justify-between p-3.5 rounded-lg border border-gray-100 hover:bg-gray-50 transition-all cursor-pointer group">
                    <div class="flex items-center gap-3">
                        <span class="material-symbols-outlined text-[20px] text-gray-400 group-hover:text-indigo-500 transition-colors">language</span>
                        <div>
                            <div class="text-[13px] font-semibold text-gray-800">Izinkan Clock In/Out dari Portal Web</div>
                            <div class="text-[11px] text-gray-400">Matikan untuk mewajibkan presensi lewat aplikasi. Browser tidak bisa mendeteksi lokasi palsu.</div>
                        </div>
                    </div>
                    <input type="checkbox" name="{{ \App\Support\WebClockin::KEY_ENABLED }}" value="1" {{ $settings[\App\Support\WebClockin::KEY_ENABLED] == '1' ? 'checked' : '' }}
                        class="w-5 h-5 accent-indigo-500 rounded cursor-pointer">
                </label>

                <div class="ml-8 p-3 rounded-lg border border-dashed border-gray-200 space-y-3">
                    @if($webClockinUsage !== null)
                        <div class="text-[11px] text-gray-500">
                            {{ $webClockinUsage['days'] }} hari terakhir:
                            <span class="font-semibold text-gray-700">{{ $webClockinUsage['attendances'] }} presensi</span>
                            lewat portal web oleh
                            <span class="font-semibold text-gray-700">{{ $webClockinUsage['employees'] }} karyawan</span>.
                        </div>
                    @endif
                    <div>
                        <label class="block text-[12px] font-semibold text-gray-700 mb-1">Tautan Unduh Aplikasi Android</label>
                        <input type="url" name="{{ \App\Support\WebClockin::KEY_ANDROID_URL }}" value="{{ old(\App\Support\WebClockin::KEY_ANDROID_URL, $settings[\App\Support\WebClockin::KEY_ANDROID_URL]) }}"
                            placeholder="https://drive.google.com/..."
                            class="w-full px-3 py-2 text-[12px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 transition-all">
                    </div>
                    <div>
                        <label class="block text-[12px] font-semibold text-gray-700 mb-1">Tautan Unduh Aplikasi iPhone</label>
                        <input type="url" name="{{ \App\Support\WebClockin::KEY_IOS_URL }}" value="{{ old(\App\Support\WebClockin::KEY_IOS_URL, $settings[\App\Support\WebClockin::KEY_IOS_URL]) }}"
                            placeholder="https://apps.apple.com/..."
                            class="w-full px-3 py-2 text-[12px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 transition-all">
                    </div>
                    <div class="text-[10px] text-gray-400">Muncul di dashboard portal karyawan saat clock in/out dari portal ditutup.</div>
                </div>

                {{-- Live Location --}}
                <label class="flex items-center justify-between p-3.5 rounded-lg border border-gray-100 hover:bg-gray-50 transition-all cursor-pointer group">
                    <div class="flex items-center gap-3">
                        <span class="material-symbols-outlined text-[20px] text-gray-400 group-hover:text-indigo-500 transition-colors">my_location</span>
                        <div>
                            <div class="text-[13px] font-semibold text-gray-800">Live Location</div>
                            <div class="text-[11px] text-gray-400">Aplikasi Android mengirim lokasi karyawan berkala dari clock in sampai clock out (paling lama {{ \App\Support\LiveLocation::MAX_SESSION_HOURS }} jam; yang belum clock out {{ \App\Support\LiveLocation::GRACE_HOURS }} jam sesudah jam pulang diingatkan sekali). Lihat di Realtime Presensi. Tidak berlaku untuk role superadmin dan job level 1 (Direktur).</div>
                        </div>
                    </div>
                    <input type="checkbox" name="{{ \App\Support\LiveLocation::KEY_ENABLED }}" value="1" {{ $settings[\App\Support\LiveLocation::KEY_ENABLED] == '1' ? 'checked' : '' }}
                        class="w-5 h-5 accent-indigo-500 rounded cursor-pointer">
                </label>

                <div class="ml-8 p-3 rounded-lg border border-dashed border-gray-200">
                    <label class="block text-[12px] font-semibold text-gray-700 mb-1">
                        Kirim lokasi tiap
                        <span class="text-gray-400 font-normal">— {{ \App\Support\LiveLocation::MIN_INTERVAL }} sampai {{ \App\Support\LiveLocation::MAX_INTERVAL }} menit</span>
                    </label>
                    <div class="flex items-center gap-2">
                        <input type="number" name="{{ \App\Support\LiveLocation::KEY_INTERVAL }}"
                            value="{{ old(\App\Support\LiveLocation::KEY_INTERVAL, $settings[\App\Support\LiveLocation::KEY_INTERVAL]) }}"
                            min="{{ \App\Support\LiveLocation::MIN_INTERVAL }}" max="{{ \App\Support\LiveLocation::MAX_INTERVAL }}" step="1"
                            class="w-24 px-3 py-2 text-[12px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 transition-all">
                        <span class="text-[12px] text-gray-500">menit</span>
                    </div>
                    <div class="text-[10px] text-gray-400 mt-1.5">Makin jarang makin hemat baterai. GPS hanya menyala beberapa detik tiap pengambilan.</div>
                </div>
            </div>
        </div>

        {{-- ═══════════ NOTIFIKASI & OTOMATIS ═══════════ --}}
        <div class="bg-white rounded-xl border border-gray-200 shadow-sm lg:col-span-2">
            <div class="px-5 py-4 border-b border-gray-100 flex items-center gap-2">
                <span class="material-symbols-outlined text-[18px] text-amber-500">notifications</span>
                <h4 class="text-[14px] font-bold text-gray-900">Notifikasi & Otomatis</h4>
            </div>
            <div class="p-5">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    {{-- Clock-in Reminder --}}
                    <div class="p-4 rounded-lg border border-gray-100 hover:bg-gray-50 transition-all">
                        <label class="flex items-center justify-between cursor-pointer mb-3">
                            <div class="flex items-center gap-3">
                                <span class="material-symbols-outlined text-[20px] text-gray-400">alarm</span>
                                <div>
                                    <div class="text-[13px] font-semibold text-gray-800">Reminder Clock-In</div>
                                    <div class="text-[11px] text-gray-400">Ingatkan yang belum clock-in — otomatis di jam masuk shift masing-masing</div>
                                </div>
                            </div>
                            <input type="checkbox" name="clockin_reminder_enabled" value="1" {{ $settings['clockin_reminder_enabled'] == '1' ? 'checked' : '' }}
                                class="w-5 h-5 accent-indigo-500 rounded cursor-pointer" id="reminderCheck" onchange="toggleReminderTime()">
                        </label>
                        <div id="reminderTimeWrap" class="{{ $settings['clockin_reminder_enabled'] == '1' ? '' : 'opacity-40 pointer-events-none' }}">
                            <label class="block text-[11px] font-semibold text-gray-500 mb-1">Ingatkan berapa menit sebelum jam masuk</label>
                            <input type="number" name="clockin_reminder_before" min="0" max="120" value="{{ $settings['clockin_reminder_before'] }}" class="px-3 py-2 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 w-full">
                            <p class="text-[11px] text-gray-400 mt-1">Pengingat dikirim <strong>sekian menit sebelum jam masuk</strong> tiap shift (jam 8, jam 9, security malam — masing-masing) agar absen tepat waktu, bukan satu jam tetap.</p>
                        </div>
                    </div>

                    {{-- Auto Clock-out --}}
                    <div class="p-4 rounded-lg border border-gray-100 hover:bg-gray-50 transition-all">
                        <label class="flex items-center justify-between cursor-pointer mb-3">
                            <div class="flex items-center gap-3">
                                <span class="material-symbols-outlined text-[20px] text-gray-400">timer_off</span>
                                <div>
                                    <div class="text-[13px] font-semibold text-gray-800">Auto Clock-Out</div>
                                    <div class="text-[11px] text-gray-400">Otomatis clock-out jika karyawan lupa</div>
                                </div>
                            </div>
                            <input type="checkbox" name="auto_clockout_enabled" value="1" {{ $settings['auto_clockout_enabled'] == '1' ? 'checked' : '' }}
                                class="w-5 h-5 accent-indigo-500 rounded cursor-pointer" id="autoClockoutCheck" onchange="toggleAutoClockoutTime()">
                        </label>
                        <div id="autoClockoutTimeWrap" class="{{ $settings['auto_clockout_enabled'] == '1' ? '' : 'opacity-40 pointer-events-none' }}">
                            <label class="block text-[11px] font-semibold text-gray-500 mb-1">Jam Auto Clock-Out</label>
                            <input type="time" name="auto_clockout_time" value="{{ $settings['auto_clockout_time'] }}" class="px-3 py-2 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 w-full">
                        </div>
                    </div>

                    {{-- Reminder LPJ --}}
                    <div class="p-4 rounded-lg border border-gray-100 hover:bg-gray-50 transition-all">
                        <label class="flex items-center justify-between cursor-pointer mb-3">
                            <div class="flex items-center gap-3">
                                <span class="material-symbols-outlined text-[20px] text-gray-400">receipt_long</span>
                                <div>
                                    <div class="text-[13px] font-semibold text-gray-800">Reminder LPJ</div>
                                    <div class="text-[11px] text-gray-400">Ingatkan karyawan membuat LPJ setelah pulang dinas</div>
                                </div>
                            </div>
                            <input type="checkbox" name="lpj_reminder_enabled" value="1" {{ $settings['lpj_reminder_enabled'] == '1' ? 'checked' : '' }}
                                class="w-5 h-5 accent-indigo-500 rounded cursor-pointer" id="lpjReminderCheck" onchange="toggleLpjReminder()">
                        </label>
                        <div id="lpjReminderWrap" class="grid grid-cols-2 gap-3 {{ $settings['lpj_reminder_enabled'] == '1' ? '' : 'opacity-40 pointer-events-none' }}">
                            <div>
                                <label class="block text-[11px] font-semibold text-gray-500 mb-1">Hari Setelah Pulang</label>
                                <input type="number" name="lpj_reminder_days" min="1" max="30" value="{{ $settings['lpj_reminder_days'] }}" class="px-3 py-2 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 w-full">
                            </div>
                            <div>
                                <label class="block text-[11px] font-semibold text-gray-500 mb-1">Jam Kirim</label>
                                <input type="time" name="lpj_reminder_time" value="{{ $settings['lpj_reminder_time'] }}" class="px-3 py-2 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 w-full">
                            </div>
                        </div>
                    </div>

                    {{-- Reminder LHP --}}
                    <div class="p-4 rounded-lg border border-gray-100 hover:bg-gray-50 transition-all">
                        <label class="flex items-center justify-between cursor-pointer mb-3">
                            <div class="flex items-center gap-3">
                                <span class="material-symbols-outlined text-[20px] text-gray-400">flight_takeoff</span>
                                <div>
                                    <div class="text-[13px] font-semibold text-gray-800">Reminder LHP</div>
                                    <div class="text-[11px] text-gray-400">Ingatkan pengaju & peserta membuat LHP setelah pulang & menjelang batas</div>
                                </div>
                            </div>
                            <input type="checkbox" name="lhp_reminder_enabled" value="1" {{ $settings['lhp_reminder_enabled'] == '1' ? 'checked' : '' }}
                                class="w-5 h-5 accent-indigo-500 rounded cursor-pointer" id="lhpReminderCheck" onchange="toggleLhpReminder()">
                        </label>
                        <div id="lhpReminderWrap" class="grid grid-cols-1 sm:grid-cols-3 gap-3 {{ $settings['lhp_reminder_enabled'] == '1' ? '' : 'opacity-40 pointer-events-none' }}">
                            <div>
                                <label class="block text-[11px] font-semibold text-gray-500 mb-1">Hari Setelah Pulang</label>
                                <input type="number" name="lhp_reminder_after_days" min="1" max="30" value="{{ $settings['lhp_reminder_after_days'] }}" class="px-3 py-2 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 w-full">
                            </div>
                            <div>
                                <label class="block text-[11px] font-semibold text-gray-500 mb-1">H- Sebelum Batas (hari kerja)</label>
                                <input type="number" name="lhp_reminder_before_days" min="1" max="30" value="{{ $settings['lhp_reminder_before_days'] }}" class="px-3 py-2 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 w-full">
                            </div>
                            <div>
                                <label class="block text-[11px] font-semibold text-gray-500 mb-1">Jam Kirim</label>
                                <input type="time" name="lhp_reminder_time" value="{{ $settings['lhp_reminder_time'] }}" class="px-3 py-2 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 w-full">
                            </div>
                        </div>
                    </div>

                    {{-- Apresiasi Hari Jadi Kerja --}}
                    <div class="p-4 rounded-lg border border-gray-100 hover:bg-gray-50 transition-all">
                        <label class="flex items-center justify-between cursor-pointer mb-3">
                            <div class="flex items-center gap-3">
                                <span class="material-symbols-outlined text-[20px] text-gray-400">celebration</span>
                                <div>
                                    <div class="text-[13px] font-semibold text-gray-800">Apresiasi Hari Jadi Kerja</div>
                                    <div class="text-[11px] text-gray-400">Kirim ucapan terima kasih via email saat masa kerja karyawan genap sekian tahun</div>
                                </div>
                            </div>
                            <input type="checkbox" name="anniversary_greeting_enabled" value="1" {{ $settings['anniversary_greeting_enabled'] == '1' ? 'checked' : '' }}
                                class="w-5 h-5 accent-indigo-500 rounded cursor-pointer" id="anniversaryCheck" onchange="toggleAnniversary()">
                        </label>
                        <div id="anniversaryWrap" class="grid grid-cols-1 sm:grid-cols-2 gap-3 {{ $settings['anniversary_greeting_enabled'] == '1' ? '' : 'opacity-40 pointer-events-none' }}">
                            @php
                                $anniversaryRaw = trim((string) old('anniversary_milestones', $settings['anniversary_milestones']));
                                $anniversaryEvery = old('anniversary_mode', ($anniversaryRaw === '' || $anniversaryRaw === '*') ? 'every' : 'milestones') === 'every';
                            @endphp
                            <div>
                                <label class="block text-[11px] font-semibold text-gray-500 mb-1">Tahun yang Dirayakan</label>
                                <div class="flex flex-col gap-1.5">
                                    <label class="flex items-center gap-2 text-[13px] text-gray-700 cursor-pointer">
                                        <input type="radio" name="anniversary_mode" value="every" class="accent-indigo-500" {{ $anniversaryEvery ? 'checked' : '' }} onchange="toggleAnniversaryMode()">
                                        Setiap tahun
                                    </label>
                                    <label class="flex items-center gap-2 text-[13px] text-gray-700 cursor-pointer">
                                        <input type="radio" name="anniversary_mode" value="milestones" class="accent-indigo-500" {{ $anniversaryEvery ? '' : 'checked' }} onchange="toggleAnniversaryMode()">
                                        Tahun tertentu saja
                                    </label>
                                </div>
                                <div id="anniversaryMilestonesWrap" class="mt-2 {{ $anniversaryEvery ? 'hidden' : '' }}">
                                    <input type="text" name="anniversary_milestones" value="{{ $anniversaryRaw === '*' ? '' : $anniversaryRaw }}" placeholder="1,3,5,10,15,20,25" class="px-3 py-2 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 w-full">
                                    <div class="text-[10px] text-gray-400 mt-1">Angka dipisah koma, mis. <b>1,3,5,10</b>.</div>
                                </div>
                            </div>
                            <div>
                                <label class="block text-[11px] font-semibold text-gray-500 mb-1">Jam Kirim</label>
                                <input type="time" name="anniversary_greeting_time" value="{{ $settings['anniversary_greeting_time'] }}" class="px-3 py-2 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 w-full">
                            </div>
                        </div>
                    </div>

                    {{-- Kontak Bantuan Login (HRD) --}}
                    <div class="p-4 rounded-lg border border-gray-100 hover:bg-gray-50 transition-all">
                        <div class="flex items-center gap-3 mb-3">
                            <span class="material-symbols-outlined text-[20px] text-gray-400">support_agent</span>
                            <div>
                                <div class="text-[13px] font-semibold text-gray-800">Kontak Bantuan Login (HRD)</div>
                                <div class="text-[11px] text-gray-400">Tampil di halaman login aplikasi mobile pada tulisan "Lupa password? Hubungi HRD". Karena tampil sebelum login, sebaiknya isi nomor kantor atau nomor bersama, bukan nomor pribadi.</div>
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-[11px] font-semibold text-gray-500 mb-1">Nomor WhatsApp</label>
                                <input type="text" name="hr_contact_whatsapp" value="{{ old('hr_contact_whatsapp', $settings['hr_contact_whatsapp']) }}" placeholder="0812 3456 7890" class="px-3 py-2 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 w-full">
                                <div class="text-[10px] text-gray-400 mt-1">Kosongkan untuk memakai nomor HP karyawan aktif ber-role HR Admin (yang punya nomor).</div>
                                @error('hr_contact_whatsapp')
                                    <div class="text-[11px] text-red-500 mt-1">{{ $message }}</div>
                                @enderror
                            </div>
                            <div>
                                <label class="block text-[11px] font-semibold text-gray-500 mb-1">Email (opsional)</label>
                                <input type="email" name="hr_contact_email" value="{{ old('hr_contact_email', $settings['hr_contact_email']) }}" placeholder="hrd@perusahaan.com" class="px-3 py-2 text-[13px] border border-gray-300 rounded-lg outline-none focus:border-indigo-500 w-full">
                                <div class="text-[10px] text-gray-400 mt-1">Bila WhatsApp dan email sama-sama terisi, pengguna memilih salah satu.</div>
                                @error('hr_contact_email')
                                    <div class="text-[11px] text-red-500 mt-1">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</form>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
// Toggle helpers
function toggleRemoteOptions() {
    document.getElementById('remoteOptions').classList.toggle('hidden', !document.getElementById('allowRemoteCheck').checked);
}
function toggleReminderTime() {
    const w = document.getElementById('reminderTimeWrap');
    const c = document.getElementById('reminderCheck').checked;
    w.classList.toggle('opacity-40', !c);
    w.classList.toggle('pointer-events-none', !c);
}
function toggleAutoClockoutTime() {
    const w = document.getElementById('autoClockoutTimeWrap');
    const c = document.getElementById('autoClockoutCheck').checked;
    w.classList.toggle('opacity-40', !c);
    w.classList.toggle('pointer-events-none', !c);
}
function toggleLpjReminder() {
    const w = document.getElementById('lpjReminderWrap');
    const c = document.getElementById('lpjReminderCheck').checked;
    w.classList.toggle('opacity-40', !c);
    w.classList.toggle('pointer-events-none', !c);
}

function toggleLhpReminder() {
    const w = document.getElementById('lhpReminderWrap');
    const c = document.getElementById('lhpReminderCheck').checked;
    w.classList.toggle('opacity-40', !c);
    w.classList.toggle('pointer-events-none', !c);
}

function toggleAnniversary() {
    const w = document.getElementById('anniversaryWrap');
    const c = document.getElementById('anniversaryCheck').checked;
    w.classList.toggle('opacity-40', !c);
    w.classList.toggle('pointer-events-none', !c);
}

function toggleAnniversaryMode() {
    const every = document.querySelector('input[name="anniversary_mode"]:checked').value === 'every';
    document.getElementById('anniversaryMilestonesWrap').classList.toggle('hidden', every);
}

// ═══════════ LEAFLET MAP ═══════════
const initLat = parseFloat(document.getElementById('latInput').value) || 0;
const initLng = parseFloat(document.getElementById('lngInput').value) || 0;
const initRadius = parseInt(document.getElementById('radiusSlider').value) || 100;

const map = L.map('officeMap').setView([initLat, initLng], 16);

L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '&copy; OpenStreetMap',
    maxZoom: 19,
}).addTo(map);

// Office marker (draggable) — custom building icon so it reads as "kantor", not a generic pin
const officeIcon = L.divIcon({
    className: 'office-marker-icon',
    html: `
        <div style="width:36px;height:36px;border-radius:50% 50% 50% 0;background:#4f46e5;transform:rotate(-45deg);box-shadow:0 2px 6px rgba(0,0,0,0.35);display:flex;align-items:center;justify-content:center;">
            <span class="material-symbols-outlined" style="transform:rotate(45deg);color:#fff;font-size:20px;">apartment</span>
        </div>
    `,
    iconSize: [36, 36],
    iconAnchor: [18, 36],
    popupAnchor: [0, -34],
});

const marker = L.marker([initLat, initLng], { draggable: true, icon: officeIcon }).addTo(map);
marker.bindPopup('<b>Lokasi Kantor</b>').openPopup();

// Radius circle
const circle = L.circle([initLat, initLng], {
    radius: initRadius,
    color: '#6366f1',
    fillColor: '#6366f1',
    fillOpacity: 0.12,
    weight: 2,
}).addTo(map);

// Fit map to circle bounds
map.fitBounds(circle.getBounds().pad(0.2));

// Update lat/lng when marker is dragged
marker.on('dragend', function (e) {
    const pos = e.target.getLatLng();
    document.getElementById('latInput').value = pos.lat.toFixed(6);
    document.getElementById('lngInput').value = pos.lng.toFixed(6);
    circle.setLatLng(pos);
});

// Update radius circle when slider changes
function updateRadius(val) {
    document.getElementById('radiusVal').textContent = val;
    circle.setRadius(parseInt(val));
    map.fitBounds(circle.getBounds().pad(0.2));
}

// Update marker + circle when lat/lng inputs change manually
document.getElementById('latInput').addEventListener('change', syncMapFromInputs);
document.getElementById('lngInput').addEventListener('change', syncMapFromInputs);

function syncMapFromInputs() {
    const lat = parseFloat(document.getElementById('latInput').value);
    const lng = parseFloat(document.getElementById('lngInput').value);
    if (!isNaN(lat) && !isNaN(lng)) {
        marker.setLatLng([lat, lng]);
        circle.setLatLng([lat, lng]);
        map.setView([lat, lng]);
    }
}
</script>
@endsection
