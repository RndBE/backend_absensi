@extends('admin.layouts.app')
@section('title', 'Presensi Hari Ini')

@section('content')
{{-- Leaflet CSS/JS --}}
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

@if($liveLocation['enabled'])
{{-- Live Location: posisi terakhir karyawan yang sedang bekerja --}}
<div class="bg-white rounded-xl border border-gray-200 shadow-sm mb-5">
    <div class="px-5 py-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-[15px] font-bold text-gray-900"><span class="material-symbols-outlined text-[18px] align-text-bottom">my_location</span> Live Location</h3>
        <div class="flex flex-wrap items-center gap-3 text-[11px] text-gray-500">
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-emerald-500"></span> Live</span>
            <span class="inline-flex items-center gap-1 cursor-help" title="Lebih dari {{ $liveLocation['interval_minutes'] * 2 }} menit tidak ada lokasi baru padahal belum clock out (HP offline, GPS mati, atau aplikasi ditutup)."><span class="w-2.5 h-2.5 rounded-full bg-amber-500"></span> Tidak ada update</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-gray-400"></span> Sudah clock out</span>
            <span class="inline-flex items-center gap-1 cursor-help" title="Belum clock out padahal sudah lewat {{ \App\Support\LiveLocation::GRACE_HOURS }} jam dari jam pulang jadwal: lembur atau lupa clock out. Lokasi tetap dikirim sampai clock out, paling lama {{ \App\Support\LiveLocation::MAX_SESSION_HOURS }} jam sejak clock in."><span class="w-2.5 h-2.5 rounded-full bg-slate-600"></span> Lewat jam pulang</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-red-500"></span> Fake GPS</span>
            <span id="liveUpdatedAt" class="text-gray-400">Update tiap {{ $liveLocation['interval_minutes'] }} menit</span>
        </div>
    </div>
    <div class="relative" style="z-index: 0;">
        <div id="liveMap" class="w-full h-[360px] rounded-b-xl"></div>
        <div id="liveMapEmpty" class="absolute inset-0 items-center justify-center bg-white/80 text-[13px] text-gray-500 rounded-b-xl" style="display: none; z-index: 500;">
            Belum ada lokasi dari aplikasi hari ini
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
let liveMap = null;
let liveLayer = null;
let liveFitted = false;

function initLiveMap() {
    if (!LIVE_LOCATION.enabled || !document.getElementById('liveMap')) return;
    liveMap = L.map('liveMap').setView([-2.5, 118], 5);
    addTiles(liveMap);
    liveLayer = L.layerGroup().addTo(liveMap);
    refreshLiveMap();
    setInterval(refreshLiveMap, 60000);
}

function refreshLiveMap() {
    fetchJson(LIVE_LOCATIONS_URL)
        .then((data) => { if (data) drawLiveMap(data); })
        .catch(() => { /* dicoba lagi di putaran berikutnya */ });
}

function drawLiveMap(data) {
    liveLayer.clearLayers();
    const bounds = [];

    if (data.office && data.office.lat && data.office.lng) {
        L.circle([data.office.lat, data.office.lng], { radius: data.office.radius, color: TRAIL_COLOR, weight: 1, fillOpacity: 0.06 })
            .addTo(liveLayer)
            .bindTooltip('Kantor');
        bounds.push([data.office.lat, data.office.lng]);
    }

    data.employees.forEach((emp) => {
        const last = emp.last;
        const color = last.is_mocked ? MOCK_COLOR : (LIVE_COLORS[emp.status] || LIVE_COLORS.none);
        if (last.accuracy) {
            L.circle([last.lat, last.lng], { radius: last.accuracy, color: color, weight: 0, fillOpacity: 0.12 }).addTo(liveLayer);
        }

        let popup = '<b>' + esc(emp.name) + '</b><br><span style="color:#6b7280">' + esc(emp.department) + '</span><br>'
            + esc(liveStatusLabel(emp.status, last));
        if (last.accuracy) popup += '<br>Akurasi ±' + Math.round(last.accuracy) + ' m';
        if (last.is_mocked) popup += '<br><span style="color:#dc2626;font-weight:600">Fake GPS terdeteksi</span>';
        // Presensi kemarin (shift malam, lembur panjang) tidak ada di tabel; datanya ikut dikirim.
        if (emp.detail) {
            attendanceData[emp.attendance_id] = emp.detail;
            popup += '<br><span style="color:#6b7280">Presensi sejak ' + esc(emp.detail.date_label) + ' ' + esc(emp.clock_in || '') + '</span>';
        }
        if (attendanceData[emp.attendance_id]) {
            popup += '<br><a href="#" onclick="openDetail(' + Number(emp.attendance_id) + ');return false;" style="color:#4f46e5;font-weight:600">Lihat jejak</a>';
        }

        L.circleMarker([last.lat, last.lng], { radius: 8, color: '#ffffff', weight: 2, fillColor: color, fillOpacity: 1 })
            .addTo(liveLayer)
            .bindTooltip(esc(emp.name), { direction: 'top', offset: [0, -8] })
            .bindPopup(popup);
        bounds.push([last.lat, last.lng]);
    });

    document.getElementById('liveMapEmpty').style.display = data.employees.length ? 'none' : 'flex';
    document.getElementById('liveUpdatedAt').textContent = 'Update tiap ' + data.interval_minutes + ' menit · dimuat ' + data.generated_at;

    // Hanya sekali, supaya zoom yang sedang dilihat HR tidak tertimpa tiap menit.
    if (!liveFitted && bounds.length) {
        liveMap.fitBounds(bounds, { padding: [40, 40], maxZoom: 16 });
        liveFitted = true;
    }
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
