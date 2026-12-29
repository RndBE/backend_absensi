@extends('admin.layouts.app')
@section('title', 'Presensi Hari Ini')

@section('content')
{{-- Leaflet CSS/JS --}}
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

@if($liveLocation['enabled'])
{{-- CSS biasa, bukan kelas Tailwind baru, supaya tampil benar tanpa build ulang CSS. --}}
<style>
    .live-wrap { display: flex; align-items: stretch; }
    .live-map-box { position: relative; z-index: 0; flex: 1 1 0; min-width: 0; }
    #liveMap { width: 100%; height: 440px; border-bottom-left-radius: 12px; }
    .live-side { width: 280px; height: 440px; flex: none; display: flex; flex-direction: column; border-left: 1px solid #f3f4f6; }
    .live-side-head { padding: 12px; border-bottom: 1px solid #f3f4f6; }
    .live-side-title { font-size: 12px; font-weight: 700; color: #374151; margin-bottom: 8px; }
    .live-search { width: 100%; padding: 7px 10px; font-size: 13px; border: 1px solid #e5e7eb; border-radius: 8px; outline: none; }
    .live-search:focus { border-color: #6366f1; box-shadow: 0 0 0 3px rgba(99, 102, 241, .15); }
    .live-list { flex: 1 1 0; min-height: 0; overflow-y: auto; padding: 6px; }
    .live-list-empty { padding: 24px 12px; text-align: center; font-size: 12px; color: #6b7280; }

    .live-item { display: flex; align-items: center; gap: 10px; width: 100%; padding: 6px 8px; border-radius: 8px; text-align: left; cursor: pointer; background: transparent; }
    .live-item:hover, .live-item:focus-visible { background: #f9fafb; }
    .live-item.is-active { background: #eef2ff; }
    .live-item-text { min-width: 0; flex: 1 1 0; }
    .live-item-name, .live-item-status { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .live-item-name { font-size: 13px; font-weight: 600; line-height: 1.35; color: #1f2937; }
    .live-item-status { font-size: 11px; line-height: 1.35; color: #6b7280; }

    .live-avatar { position: relative; display: flex; align-items: center; justify-content: center; flex: none; box-sizing: border-box; width: 38px; height: 38px; border: 3px solid #9ca3af; border-radius: 9999px; overflow: hidden; background: #4f46e5; color: #fff; font-size: 12px; font-weight: 700; }
    .live-avatar img { position: absolute; inset: 0; width: 100%; height: 100%; max-width: none; object-fit: cover; }

    .live-marker { display: flex; flex-direction: column; align-items: center; }
    .live-marker.leaflet-interactive { pointer-events: none; }
    .live-marker > * { pointer-events: auto; cursor: pointer; }
    .live-marker .live-avatar, .live-group { box-shadow: 0 0 0 2px #fff, 0 2px 6px rgba(0, 0, 0, .35); }
    .live-marker.is-active .live-avatar { box-shadow: 0 0 0 2px #fff, 0 0 0 5px rgba(79, 70, 229, .55); }
    .live-group { display: flex; align-items: center; justify-content: center; flex: none; width: 38px; height: 38px; border-radius: 9999px; }
    .live-group > span { display: flex; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: 9999px; background: #fff; color: #1f2937; font-size: 13px; font-weight: 800; }
    .live-label { flex: none; max-width: 116px; margin-top: 4px; padding: 1px 6px; border-radius: 6px; background: #fff; box-shadow: 0 1px 3px rgba(0, 0, 0, .3); color: #1f2937; font-size: 11px; font-weight: 600; line-height: 1.35; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

    .live-popup-list { width: 220px; max-height: 210px; margin-top: 6px; overflow-y: auto; }
    .live-popup-list .live-item { padding: 5px 4px; }

    @media (max-width: 1023px) {
        .live-wrap { flex-direction: column; }
        .live-map-box { flex: none; }
        #liveMap { height: 360px; border-bottom-left-radius: 0; }
        .live-side { width: 100%; height: 300px; border-left: 0; border-top: 1px solid #f3f4f6; }
    }
</style>
{{-- Live Location: posisi terakhir karyawan yang sedang bekerja --}}
<div class="bg-white rounded-xl border border-gray-200 shadow-sm mb-5">
    <div class="px-5 py-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-[15px] font-bold text-gray-900"><span class="material-symbols-outlined text-[18px] align-text-bottom">my_location</span> Live Location</h3>
        <div class="flex flex-wrap items-center gap-3 text-[11px] text-gray-500">
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-emerald-500"></span> Live</span>
            <span class="inline-flex items-center gap-1 cursor-help" title="Lebih dari {{ $liveLocation['interval_minutes'] * 2 }} menit tidak ada lokasi baru padahal belum clock out (HP offline, GPS mati, atau aplikasi ditutup)."><span class="w-2.5 h-2.5 rounded-full bg-amber-500"></span> Tidak ada update</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-gray-400"></span> Sudah clock out</span>
            <span class="inline-flex items-center gap-1 cursor-help" title="Belum clock out padahal sudah lewat {{ \App\Support\LiveLocation::GRACE_HOURS }} jam dari jam pulang jadwal: lembur atau lupa clock out. Lokasi tetap dikirim sampai clock out, paling lama {{ \App\Support\LiveLocation::MAX_SESSION_HOURS }} jam sejak clock in."><span class="w-2.5 h-2.5 rounded-full" style="background: #475569;"></span> Lewat jam pulang</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-red-500"></span> Fake GPS</span>
            <span id="liveUpdatedAt" class="text-gray-400">Update tiap {{ $liveLocation['interval_minutes'] }} menit</span>
        </div>
    </div>
    <div class="live-wrap">
        <div class="live-map-box">
            <div id="liveMap"></div>
            <div id="liveMapEmpty" class="absolute inset-0 items-center justify-center bg-white/80 text-[13px] text-gray-500" style="display: none; z-index: 500;">
                Belum ada lokasi dari aplikasi hari ini
            </div>
        </div>
        <div class="live-side">
            <div class="live-side-head">
                <p class="live-side-title">Karyawan di peta <span id="liveCount"></span></p>
                <input type="search" id="liveSearch" class="live-search" placeholder="Cari nama atau departemen" aria-label="Cari karyawan di peta" autocomplete="off" oninput="drawLiveList()">
            </div>
            <div id="liveList" class="live-list"></div>
        </div>
    </div>
</div>
@endif

<div class="bg-white rounded-xl border border-gray-200 shadow-sm">
    <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between">
        <h3 class="text-[15px] font-bold text-gray-900"><span class="material-symbols-outlined text-[18px] align-text-bottom">location_on</span> Realtime Presensi — {{ now()->format('d F Y') }}</h3>
        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11.5px] font-semibold bg-blue-100 text-blue-800">{{ $attendances->count() }} Orang</span>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full">
            <thead>
                <tr>
                    <th class="px-4 py-3 text-left text-[11px] font-bold uppercase tracking-wider text-gray-500 border-b border-gray-200 bg-gray-50 whitespace-nowrap">#</th>
                    <th class="px-4 py-3 text-left text-[11px] font-bold uppercase tracking-wider text-gray-500 border-b border-gray-200 bg-gray-50 whitespace-nowrap">Karyawan</th>
                    <th class="px-4 py-3 text-left text-[11px] font-bold uppercase tracking-wider text-gray-500 border-b border-gray-200 bg-gray-50 whitespace-nowrap">Departemen</th>
                    <th class="px-4 py-3 text-left text-[11px] font-bold uppercase tracking-wider text-gray-500 border-b border-gray-200 bg-gray-50 whitespace-nowrap">Clock In</th>
                    <th class="px-4 py-3 text-left text-[11px] font-bold uppercase tracking-wider text-gray-500 border-b border-gray-200 bg-gray-50 whitespace-nowrap">Clock Out</th>
                    <th class="px-4 py-3 text-left text-[11px] font-bold uppercase tracking-wider text-gray-500 border-b border-gray-200 bg-gray-50 whitespace-nowrap">Foto</th>
                    <th class="px-4 py-3 text-left text-[11px] font-bold uppercase tracking-wider text-gray-500 border-b border-gray-200 bg-gray-50 whitespace-nowrap">Live Location</th>
                    <th class="px-4 py-3 text-left text-[11px] font-bold uppercase tracking-wider text-gray-500 border-b border-gray-200 bg-gray-50 whitespace-nowrap">Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($attendances as $i => $att)
                @php $live = $att->live_location ?? ['status' => 'none', 'last' => null, 'count' => 0]; @endphp
                <tr class="hover:bg-gray-50 transition-colors cursor-pointer" onclick="openDetail({{ $att->id }})">
                    <td class="px-4 py-3.5 text-[13.5px] text-gray-500 border-b border-gray-100">{{ $attendances->firstItem() + $i }}</td>
                    <td class="px-4 py-3.5 border-b border-gray-100">
                        <div class="flex items-center gap-2.5">
                            @if($att->employee->photo)
                                <img src="{{ asset('storage/' . $att->employee->photo) }}" class="w-9 h-9 rounded-full object-cover shrink-0" alt="">
                            @else
                                <div class="w-9 h-9 rounded-full bg-gradient-to-br from-indigo-400 to-cyan-400 flex items-center justify-center text-white text-[13px] font-bold shrink-0">{{ substr($att->employee->full_name ?? '?', 0, 1) }}</div>
                            @endif
                            <div>
                                <div class="flex items-center gap-1.5">
                                    <span class="text-[13.5px] font-semibold text-gray-800">{{ $att->employee->full_name ?? '-' }}</span>
                                    @if(($att->employee->employment_status ?? '') === 'intern')
                                        <span class="inline-flex items-center px-1.5 py-0 rounded-full text-[9.5px] font-bold bg-orange-100 text-orange-700 uppercase tracking-wide">Magang</span>
                                    @endif
                                </div>
                                <div class="text-[11px] text-gray-400">{{ $att->employee->position ?? '' }}</div>
                            </div>
                        </div>
                    </td>
                    <td class="px-4 py-3.5 text-[13.5px] text-gray-700 border-b border-gray-100">{{ $att->employee->department->name ?? '-' }}</td>
                    <td class="px-4 py-3.5 border-b border-gray-100">
                        @if($att->clock_in)
                            <span class="font-semibold text-emerald-600">{{ $att->clock_in }}</span>
                        @else
                            <span class="text-gray-400">-</span>
                        @endif
                    </td>
                    <td class="px-4 py-3.5 border-b border-gray-100">
                        @if($att->clock_out)
                            <span class="font-semibold text-blue-600">{{ $att->clock_out }}</span>
                        @else
                            <span class="text-gray-400">-</span>
                        @endif
                    </td>
                    <td class="px-4 py-3.5 border-b border-gray-100">
                        @if($att->clock_in_photo)
                            <img src="{{ asset('storage/' . $att->clock_in_photo) }}" class="w-10 h-10 rounded-lg object-cover border border-gray-200 hover:scale-110 transition-transform cursor-pointer" alt="Selfie">
                        @else
                            <span class="text-[10px] text-gray-300">-</span>
                        @endif
                    </td>
                    <td class="px-4 py-3.5 border-b border-gray-100 whitespace-nowrap">
                        @if($live['last'])
                            @if($live['status'] === 'live')
                                <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11.5px] font-semibold bg-emerald-100 text-emerald-800"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span> Live · {{ $live['last']['time'] }}</span>
                            @elseif($live['status'] === 'stale')
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11.5px] font-semibold bg-amber-100 text-amber-800 cursor-help"
                                    title="Lebih dari {{ $liveLocation['interval_minutes'] * 2 }} menit tidak ada lokasi baru padahal belum clock out. Biasanya HP offline, GPS dimatikan, atau aplikasi ditutup/dimatikan sistem. Lokasi terkirim lagi begitu aplikasi dibuka.">Tidak ada update sejak {{ $live['last']['time'] }}</span>
                            @elseif($live['status'] === 'off_hours')
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11.5px] font-semibold bg-slate-100 text-slate-700 cursor-help"
                                    title="Sudah lewat {{ \App\Support\LiveLocation::GRACE_HOURS }} jam dari jam pulang jadwal tapi belum clock out: sedang lembur atau lupa clock out. Karyawan sudah diingatkan. Lokasi tetap dikirim sampai clock out, paling lama {{ \App\Support\LiveLocation::MAX_SESSION_HOURS }} jam sejak clock in.">Lewat jam pulang · update {{ $live['last']['time'] }}</span>
                            @else
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11.5px] font-semibold bg-gray-100 text-gray-600">Selesai · {{ $live['count'] }} titik</span>
                            @endif
                            @if($live['last']['is_mocked'])
                                <span class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-semibold bg-red-100 text-red-700 mt-1">Fake GPS</span>
                            @endif
                        @else
                            <span class="text-[12px] text-gray-400">-</span>
                        @endif
                    </td>
                    <td class="px-4 py-3.5 border-b border-gray-100">
                        @if($att->is_late && $att->late_excused)
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11.5px] font-semibold bg-emerald-100 text-emerald-800">Hadir - Izin Terlambat</span>
                        @elseif($att->is_late)
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11.5px] font-semibold bg-amber-100 text-amber-800">Terlambat</span>
                        @else
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11.5px] font-semibold bg-emerald-100 text-emerald-800">Tepat Waktu</span>
                        @endif
                        @if($att->is_remote)
                            <span class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-semibold bg-orange-100 text-orange-700 mt-1"><span class="material-symbols-outlined text-[11px]">share_location</span> Remote</span>
                        @endif
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="8" class="text-center py-12 text-gray-400">
                        <div class="text-5xl mb-3"><span class="material-symbols-outlined text-[42px]">schedule</span></div>
                        <p class="text-sm font-medium">Belum ada yang clock in hari ini</p>
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($attendances->hasPages())
        <div class="px-4 py-3 border-t border-gray-100">{{ $attendances->links() }}</div>
    @endif
</div>

{{-- Detail Offcanvas --}}
<div id="detailOffcanvas" class="fixed inset-0 z-50 hidden">
    <div class="absolute inset-0 bg-black/40 transition-opacity" onclick="closeDetail()"></div>
    <div id="detailPanel" class="absolute top-0 right-0 h-full w-[480px] max-w-full bg-white shadow-2xl transform translate-x-full transition-transform duration-300 ease-in-out overflow-y-auto">
        <div class="px-6 py-5 border-b border-gray-100 flex items-center justify-between">
            <div>
                <h3 class="text-[15px] font-bold text-gray-900"><span class="material-symbols-outlined text-[14px] align-text-bottom">info</span> Detail Presensi</h3>
                <p class="text-[12px] text-gray-400 mt-0.5" id="detailName"></p>
            </div>
            <button onclick="closeDetail()" class="w-8 h-8 rounded-lg bg-gray-100 flex items-center justify-center text-gray-500 hover:bg-gray-200 transition-all cursor-pointer text-[16px]">✕</button>
        </div>
        <div class="p-6 space-y-5" id="detailContent"></div>
    </div>
</div>

<script>
const attendanceData = @json($attData);
const LIVE_LOCATION = @json($liveLocation);
const TODAY = @json(now()->toDateString());
const LIVE_LOCATIONS_URL = @json(route('admin.attendance.live-locations'));
const LOCATION_TRAIL_URL = @json(route('admin.attendance.location-trail', ['id' => '__ID__']));
const LIVE_COLORS = { live: '#10b981', stale: '#f59e0b', ended: '#9ca3af', off_hours: '#475569', none: '#9ca3af' };
const MOCK_COLOR = '#ef4444';
const TRAIL_COLOR = '#6366f1';

let detailMap = null;

/** Teks dari data karyawan selalu di-escape sebelum masuk HTML. */
function esc(value) {
    return String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function liveStatusLabel(status, last) {
    if (!last) return 'Belum ada lokasi';
    if (status === 'live') return 'Live · update ' + last.time;
    if (status === 'stale') return 'Tidak ada update sejak ' + last.time;
    if (status === 'ended') return 'Sudah clock out · titik terakhir ' + last.time;
    if (status === 'off_hours') return 'Lewat jam pulang, belum clock out (lembur atau lupa) · update ' + last.time;
    return 'Belum ada lokasi';
}

function fetchJson(url) {
    return fetch(url, {
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
    }).then((res) => (res.ok ? res.json() : null));
}

function addTiles(map) {
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '© OSM'
    }).addTo(map);
}

// ───────── Peta Live Location (atas halaman) ─────────
const LIVE_SHORT_LABELS = { live: 'Live', stale: 'Tidak ada update', ended: 'Sudah clock out', off_hours: 'Lewat jam pulang' };

/** Penanda yang jaraknya di layar (px) kurang dari ini digabung supaya foto dan namanya tidak bertumpuk. */
const LIVE_GROUP_WIDTH = 84;
const LIVE_GROUP_HEIGHT = 60;

let liveMap = null;
let liveLayer = null;
let livePopup = null;
let liveFitted = false;
let liveOffice = null;
let liveEmployees = [];

// Isi popup yang sedang terbuka: satu karyawan, atau semua karyawan di satu gabungan.
let liveSelectedId = null;
let liveGroupIds = [];

function initLiveMap() {
    if (!LIVE_LOCATION.enabled || !document.getElementById('liveMap')) return;
    liveMap = L.map('liveMap').setView([-2.5, 118], 5);
    addTiles(liveMap);
    liveLayer = L.layerGroup().addTo(liveMap);
    livePopup = L.popup({ offset: [0, -16], maxWidth: 240, autoPanPadding: [16, 16] });

    // Jarak antarpenanda di layar berubah saat zoom, jadi gabungannya dihitung ulang.
    liveMap.on('zoomend', () => {
        if (liveGroupIds.length) liveMap.closePopup(livePopup);
        drawLiveMarkers();
    });
    liveMap.on('popupclose', (e) => {
        if (e.popup !== livePopup) return;
        liveSelectedId = null;
        liveGroupIds = [];
        drawLiveMarkers();
        markLiveSelection();
    });

    refreshLiveMap();
    setInterval(refreshLiveMap, 60000);
}

function refreshLiveMap() {
    fetchJson(LIVE_LOCATIONS_URL)
        .then((data) => { if (data) drawLiveMap(data); })
        .catch(() => { /* dicoba lagi di putaran berikutnya */ });
}

function drawLiveMap(data) {
    liveOffice = data.office && data.office.lat && data.office.lng ? data.office : null;
    liveEmployees = data.employees.slice().sort((a, b) => a.name.localeCompare(b.name, 'id'));

    // Presensi kemarin (shift malam, lembur panjang) tidak ada di tabel; datanya ikut dikirim.
    liveEmployees.forEach((emp) => {
        if (emp.detail) attendanceData[emp.attendance_id] = emp.detail;
    });

    document.getElementById('liveMapEmpty').style.display = liveEmployees.length ? 'none' : 'flex';
    document.getElementById('liveUpdatedAt').textContent = 'Update tiap ' + data.interval_minutes + ' menit · dimuat ' + data.generated_at;

    drawLiveMarkers();
    drawLiveList();
    updateLivePopup();

    // Hanya sekali, supaya zoom yang sedang dilihat HR tidak tertimpa tiap menit.
    const bounds = liveEmployees.map((emp) => [emp.last.lat, emp.last.lng]);
    if (liveOffice) bounds.push([liveOffice.lat, liveOffice.lng]);
    if (!liveFitted && bounds.length) {
        liveMap.fitBounds(bounds, { padding: [50, 50], maxZoom: 16 });
        liveFitted = true;
    }
}

function findLive(id) {
    return liveEmployees.find((emp) => emp.attendance_id === id);
}

function liveColor(emp) {
    return emp.last.is_mocked ? MOCK_COLOR : (LIVE_COLORS[emp.status] || LIVE_COLORS.none);
}

function liveShortStatus(emp) {
    const label = emp.last.is_mocked ? 'Fake GPS' : (LIVE_SHORT_LABELS[emp.status] || 'Belum ada lokasi');
    return label + ' · ' + emp.last.time;
}

function nameWords(name) {
    return String(name ?? '').trim().split(/\s+/).filter(Boolean);
}

/** "Budi Santoso Putra" menjadi "BS". */
function initials(name) {
    return nameWords(name).slice(0, 2).map((word) => Array.from(word)[0].toUpperCase()).join('') || '?';
}

/** "Budi Santoso Putra" menjadi "Budi S.": cukup pendek untuk peta, dan nama depan yang sama tetap bisa dibedakan. */
function shortName(name) {
    const words = nameWords(name);
    return words.length > 1 ? words[0] + ' ' + Array.from(words[1])[0].toUpperCase() + '.' : (words[0] || '-');
}

/** Foto karyawan dengan garis tepi warna status; inisial bila fotonya tidak ada atau gagal dimuat. */
function liveAvatar(emp) {
    return '<span class="live-avatar" style="border-color:' + liveColor(emp) + '"><span>' + esc(initials(emp.name)) + '</span>'
        + (emp.photo ? '<img src="' + esc(emp.photo) + '" alt="" onerror="this.remove()">' : '') + '</span>';
}

function liveItem(emp, zoom) {
    const id = Number(emp.attendance_id);
    // stopPropagation: isi popup langsung diganti, dan tanpa ini Leaflet mengira peta yang diklik lalu menutup popupnya.
    return '<button type="button" class="live-item" data-live-id="' + id + '" onclick="event.stopPropagation(); openLivePerson(' + id + ', ' + zoom + ')">'
        + liveAvatar(emp)
        + '<span class="live-item-text"><span class="live-item-name">' + esc(emp.name) + '</span>'
        + '<span class="live-item-status">' + esc(liveShortStatus(emp)) + '</span></span></button>';
}

/** Karyawan yang penandanya berdekatan di layar pada zoom sekarang. */
function liveGroups() {
    const groups = [];
    liveEmployees.forEach((emp) => {
        // Yang sedang dipilih selalu tampil sendiri, supaya terlihat walau di tengah gabungan.
        if (emp.attendance_id === liveSelectedId) return;
        const point = liveMap.project([emp.last.lat, emp.last.lng]);
        const near = groups.find((group) => Math.abs(group.point.x - point.x) < LIVE_GROUP_WIDTH
            && Math.abs(group.point.y - point.y) < LIVE_GROUP_HEIGHT);
        if (near) near.members.push(emp);
        else groups.push({ point: point, members: [emp] });
    });
    return groups.map((group) => group.members);
}

function drawLiveMarkers() {
    liveLayer.clearLayers();

    if (liveOffice) {
        L.circle([liveOffice.lat, liveOffice.lng], { radius: liveOffice.radius, color: TRAIL_COLOR, weight: 1, fillOpacity: 0.06 })
            .addTo(liveLayer)
            .bindTooltip('Kantor');
    }

    liveGroups().forEach((members) => {
        if (members.length === 1) drawLivePerson(members[0]);
        else drawLiveGroup(members);
    });

    const selected = findLive(liveSelectedId);
    if (selected) drawLivePerson(selected);
}

function liveIcon(html, active) {
    // Titik lokasinya tepat di tengah foto.
    return L.divIcon({ className: 'live-marker' + (active ? ' is-active' : ''), html: html, iconSize: [84, 62], iconAnchor: [42, 19] });
}

function drawLivePerson(emp) {
    const last = emp.last;
    const active = emp.attendance_id === liveSelectedId;
    if (last.accuracy) {
        L.circle([last.lat, last.lng], { radius: last.accuracy, color: liveColor(emp), weight: 0, fillOpacity: 0.12, interactive: false }).addTo(liveLayer);
    }

    L.marker([last.lat, last.lng], {
        icon: liveIcon(liveAvatar(emp) + '<span class="live-label">' + esc(shortName(emp.name)) + '</span>', active),
        zIndexOffset: active ? 10000 : 0,
    })
        .addTo(liveLayer)
        .bindTooltip(esc(emp.name), { direction: 'top', offset: [0, -20] })
        .on('click', () => openLivePerson(emp.attendance_id, false));
}

/** Satu lingkaran berisi jumlah orang; warna tepinya terbagi menurut status mereka. */
function drawLiveGroup(members) {
    const counts = {};
    members.forEach((emp) => { counts[liveColor(emp)] = (counts[liveColor(emp)] || 0) + 1; });
    let angle = 0;
    const ring = Object.keys(counts).map((color) => {
        const from = angle;
        angle += counts[color] / members.length * 360;
        return color + ' ' + from + 'deg ' + angle + 'deg';
    }).join(', ');

    const center = [
        members.reduce((sum, emp) => sum + emp.last.lat, 0) / members.length,
        members.reduce((sum, emp) => sum + emp.last.lng, 0) / members.length,
    ];
    const html = '<span class="live-group" style="background:conic-gradient(' + ring + ')"><span>' + members.length + '</span></span>'
        + '<span class="live-label">' + members.length + ' orang</span>';

    L.marker(center, { icon: liveIcon(html, false) })
        .addTo(liveLayer)
        .bindTooltip('Klik untuk melihat namanya', { direction: 'top', offset: [0, -20] })
        .on('click', () => {
            liveSelectedId = null;
            liveGroupIds = members.map((emp) => emp.attendance_id);
            markLiveSelection();
            livePopup.setLatLng(center).setContent(groupPopup(members)).openOn(liveMap);
        });
}

/** Buka info satu karyawan di peta; [zoom] mendekatkan peta ke titiknya (dari daftar di samping). */
function openLivePerson(id, zoom) {
    const emp = findLive(id);
    if (!emp) return;
    const position = [emp.last.lat, emp.last.lng];

    if (zoom) {
        liveMap.setView(position, Math.max(liveMap.getZoom(), 17), { animate: false });
        // Di layar sempit daftarnya di bawah peta.
        document.getElementById('liveMap').scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }

    liveSelectedId = id;
    liveGroupIds = [];
    drawLiveMarkers();
    markLiveSelection();
    livePopup.setLatLng(position).setContent(personPopup(emp)).openOn(liveMap);
}

function personPopup(emp) {
    const last = emp.last;
    let popup = '<b>' + esc(emp.name) + '</b><br><span style="color:#6b7280">' + esc(emp.department) + '</span><br>'
        + esc(liveStatusLabel(emp.status, last));
    if (last.accuracy) popup += '<br>Akurasi ±' + Math.round(last.accuracy) + ' m';
    if (last.is_mocked) popup += '<br><span style="color:#dc2626;font-weight:600">Fake GPS terdeteksi</span>';
    if (emp.detail) {
        popup += '<br><span style="color:#6b7280">Presensi sejak ' + esc(emp.detail.date_label) + ' ' + esc(emp.clock_in || '') + '</span>';
    }
    if (attendanceData[emp.attendance_id]) {
        popup += '<br><a href="#" onclick="openDetail(' + Number(emp.attendance_id) + ');return false;" style="color:#4f46e5;font-weight:600">Lihat jejak</a>';
    }
    return popup;
}

function groupPopup(members) {
    return '<b>' + members.length + ' karyawan di sekitar sini</b><div class="live-popup-list">'
        + members.map((emp) => liveItem(emp, false)).join('') + '</div>';
}

/** Popup yang sedang terbuka ikut data terbaru, tanpa menggeser peta yang sedang dilihat. */
function updateLivePopup() {
    if (liveSelectedId === null && !liveGroupIds.length) return;

    const selected = findLive(liveSelectedId);
    const members = liveEmployees.filter((emp) => liveGroupIds.includes(emp.attendance_id));
    if (!selected && !members.length) {
        liveMap.closePopup(livePopup);
        return;
    }

    livePopup.options.autoPan = false;
    if (selected) livePopup.setLatLng([selected.last.lat, selected.last.lng]);
    const content = selected ? personPopup(selected) : groupPopup(members);
    if (content !== livePopup.getContent()) livePopup.setContent(content);
    livePopup.options.autoPan = true;
}

/** Daftar karyawan di samping peta, disaring kotak pencarian. */
function drawLiveList() {
    const query = document.getElementById('liveSearch').value.trim().toLowerCase();
    const matches = liveEmployees.filter((emp) => (emp.name + ' ' + emp.department).toLowerCase().includes(query));

    document.getElementById('liveCount').textContent = '(' + liveEmployees.length + ')';
    document.getElementById('liveList').innerHTML = matches.length
        ? matches.map((emp) => liveItem(emp, true)).join('')
        : '<p class="live-list-empty">' + (query
            ? 'Tidak ada di peta. Karyawan yang belum mengirim lokasi ada di tabel di bawah.'
            : 'Belum ada lokasi dari aplikasi hari ini') + '</p>';
    markLiveSelection();
}

function markLiveSelection() {
    document.querySelectorAll('#liveList .live-item').forEach((item) => {
        item.classList.toggle('is-active', Number(item.dataset.liveId) === liveSelectedId);
    });
}

// ───────── Detail presensi ─────────
function openDetail(id) {
    const att = attendanceData[id];
    if (!att) return;

    document.getElementById('detailName').textContent = att.name + (att.position ? ' — ' + att.position : '')
        + (att.date && att.date !== TODAY ? ' · presensi sejak ' + att.date_label : '');

    const live = att.live_location || { status: 'none', last: null, count: 0 };
    let html = '';

    // Status badges
    html += '<div class="flex items-center gap-2 flex-wrap">';
    if (att.is_late && att.late_excused) html += '<span class="inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-semibold bg-emerald-100 text-emerald-800">✅ Hadir - Izin Terlambat</span>';
    else if (att.is_late) html += '<span class="inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-semibold bg-amber-100 text-amber-800">⏰ Terlambat</span>';
    else html += '<span class="inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-semibold bg-emerald-100 text-emerald-800">✅ Tepat Waktu</span>';
    if (att.is_remote) html += '<span class="inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-semibold bg-orange-100 text-orange-700">📍 Remote</span>';
    html += '</div>';

    // Clock In / Out cards
    html += '<div class="grid grid-cols-2 gap-3">';
    html += buildTimeCard('Clock In', att.clock_in, att.clock_in_photo, 'emerald');
    html += buildTimeCard('Clock Out', att.clock_out, att.clock_out_photo, 'blue');
    html += '</div>';

    // Live Location
    if (live.last) {
        html += '<div class="p-3 rounded-xl bg-indigo-50 border border-indigo-100">';
        html += '<p class="text-[11px] font-semibold text-indigo-700 mb-1"><span class="material-symbols-outlined text-[12px] align-text-bottom">my_location</span> Live Location</p>';
        html += '<p class="text-[13px] text-gray-700">' + esc(liveStatusLabel(live.status, live.last)) + ' · ' + Number(live.count) + ' titik</p>';
        if (live.status === 'stale') {
            html += '<p class="text-[12px] text-amber-700 mt-1">Lebih dari ' + (Number(LIVE_LOCATION.interval_minutes) * 2) + ' menit tidak ada lokasi baru padahal belum clock out. Biasanya HP offline, GPS dimatikan, atau aplikasi ditutup/dimatikan sistem. Lokasi terkirim lagi begitu aplikasi dibuka.</p>';
        }
        if (live.last.is_mocked) html += '<p class="text-[12px] font-semibold text-red-600 mt-1">Fake GPS terdeteksi di titik terakhir</p>';
        html += '<p class="text-[11px] text-gray-400 mt-1">Garis putus-putus di peta = jejak lokasi selama jam kerja.</p>';
        html += '</div>';
    }

    // Map
    if (att.clock_in_lat || live.last) {
        html += '<div>';
        html += '<p class="text-[12px] font-semibold text-gray-600 mb-2"><span class="material-symbols-outlined text-[14px] align-text-bottom">map</span> Lokasi GPS</p>';
        html += '<div id="detailMapContainer" class="w-full rounded-xl border border-gray-200 overflow-hidden" style="height:260px"></div>';
        html += '<div class="mt-2 flex items-center gap-3 text-[11px] text-gray-400">';
        if (att.clock_in_lat) html += '<span>📥 In: ' + Number(att.clock_in_lat).toFixed(6) + ', ' + Number(att.clock_in_lng).toFixed(6) + '</span>';
        if (att.clock_out_lat) html += '<span>📤 Out: ' + Number(att.clock_out_lat).toFixed(6) + ', ' + Number(att.clock_out_lng).toFixed(6) + '</span>';
        html += '</div></div>';
    }

    // Notes
    if (att.remote_notes) {
        html += '<div class="p-3 rounded-xl bg-amber-50 border border-amber-200">';
        html += '<p class="text-[11px] font-semibold text-amber-700 mb-1"><span class="material-symbols-outlined text-[12px] align-text-bottom">notes</span> Catatan Remote</p>';
        html += '<p class="text-[13px] text-gray-700">' + esc(att.remote_notes) + '</p>';
        html += '</div>';
    }

    document.getElementById('detailContent').innerHTML = html;

    // Show offcanvas
    const offcanvas = document.getElementById('detailOffcanvas');
    const panel = document.getElementById('detailPanel');
    offcanvas.classList.remove('hidden');
    requestAnimationFrame(() => {
        panel.classList.remove('translate-x-full');
        panel.classList.add('translate-x-0');
    });

    // Init map after DOM render
    setTimeout(() => {
        const mapEl = document.getElementById('detailMapContainer');
        if (!mapEl) return;
        if (detailMap) { detailMap.remove(); detailMap = null; }

        const start = att.clock_in_lat ? [att.clock_in_lat, att.clock_in_lng] : [live.last.lat, live.last.lng];
        const map = L.map('detailMapContainer').setView(start, 16);
        detailMap = map;
        addTiles(map);

        const bounds = [];
        if (att.clock_in_lat && att.clock_in_lng) {
            L.marker([att.clock_in_lat, att.clock_in_lng]).addTo(map)
                .bindPopup('<b>Clock In</b><br>' + esc(att.clock_in || '-'));
            bounds.push([att.clock_in_lat, att.clock_in_lng]);
        }
        if (att.clock_out_lat && att.clock_out_lng) {
            L.marker([att.clock_out_lat, att.clock_out_lng]).addTo(map)
                .bindPopup('<b>Clock Out</b><br>' + esc(att.clock_out || '-'));
            bounds.push([att.clock_out_lat, att.clock_out_lng]);
        }
        if (bounds.length > 1) map.fitBounds(bounds, { padding: [40, 40] });

        if (live.count > 0) loadTrail(att.id, map, bounds);
    }, 100);
}

/** Jejak Live Location: garis putus-putus dan titik per waktu; titik terakhir lebih besar. */
function loadTrail(id, map, bounds) {
    fetchJson(LOCATION_TRAIL_URL.replace('__ID__', id))
        .then((data) => {
            // Panel sudah ditutup atau pindah ke karyawan lain.
            if (!data || detailMap !== map || !data.points.length) return;

            const line = data.points.map((p) => [p.lat, p.lng]);
            L.polyline(line, { color: TRAIL_COLOR, weight: 3, opacity: 0.7, dashArray: '6 6' }).addTo(map);

            data.points.forEach((p, i) => {
                const isLast = i === data.points.length - 1;
                const color = p.is_mocked ? MOCK_COLOR : (isLast ? (LIVE_COLORS[data.status] || TRAIL_COLOR) : TRAIL_COLOR);
                if (isLast && p.accuracy) {
                    L.circle([p.lat, p.lng], { radius: p.accuracy, color: color, weight: 0, fillOpacity: 0.15 }).addTo(map);
                }
                let label = esc(p.time);
                if (p.accuracy) label += ' · ±' + Math.round(p.accuracy) + ' m';
                if (p.is_mocked) label += ' · Fake GPS';
                L.circleMarker([p.lat, p.lng], { radius: isLast ? 7 : 4, color: '#ffffff', weight: isLast ? 2 : 1, fillColor: color, fillOpacity: 1 })
                    .addTo(map)
                    .bindTooltip(label);
            });

            map.fitBounds(bounds.concat(line), { padding: [30, 30], maxZoom: 17 });
        })
        .catch(() => { /* peta tetap menampilkan clock in/out */ });
}

function buildTimeCard(label, time, photo, color) {
    let html = '<div class="rounded-xl border border-gray-200 overflow-hidden">';
    if (photo) {
        html += '<img src="' + photo + '" class="w-full h-[140px] object-cover" alt="' + label + '">';
    } else {
        html += '<div class="w-full h-[140px] bg-gray-100 flex items-center justify-center"><span class="material-symbols-outlined text-[36px] text-gray-300">no_photography</span></div>';
    }
    html += '<div class="px-3 py-2.5 bg-' + color + '-50 border-t border-' + color + '-100">';
    html += '<div class="text-[10px] font-bold text-' + color + '-600 uppercase tracking-wider">' + label + '</div>';
    html += '<div class="text-[16px] font-black text-gray-800">' + (time ? time.substring(0,5) : '-') + '</div>';
    html += '</div></div>';
    return html;
}

function closeDetail() {
    const panel = document.getElementById('detailPanel');
    panel.classList.remove('translate-x-0');
    panel.classList.add('translate-x-full');
    setTimeout(() => {
        document.getElementById('detailOffcanvas').classList.add('hidden');
        if (detailMap) { detailMap.remove(); detailMap = null; }
    }, 300);
}

initLiveMap();
</script>
@endsection
