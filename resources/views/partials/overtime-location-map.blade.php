{{-- Modal peta jejak lokasi lembur; dibuka tombol "Lihat peta" dari partials.overtime-location-evidence. --}}
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

<div id="overtimeMapModal" class="fixed inset-0 z-50 hidden items-center justify-center p-4">
    <div class="absolute inset-0 bg-black/40" onclick="closeOvertimeMap()"></div>
    <div class="relative w-full max-w-2xl rounded-xl bg-white shadow-2xl">
        <div class="flex items-center justify-between border-b border-gray-100 px-5 py-3">
            <h3 id="overtimeMapTitle" class="text-[14px] font-bold text-gray-900">Jejak lokasi lembur</h3>
            <button type="button" onclick="closeOvertimeMap()" class="w-8 h-8 rounded-lg bg-gray-100 text-gray-500 hover:bg-gray-200 cursor-pointer">✕</button>
        </div>
        <div id="overtimeMapCanvas" class="h-[380px] w-full rounded-b-xl"></div>
        <div class="flex flex-wrap gap-3 px-5 py-2 text-[11px] text-gray-500">
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full" style="background:#6366f1"></span> Titik lokasi</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full" style="background:#f59e0b"></span> Di luar radius kantor</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full" style="background:#ef4444"></span> Fake GPS</span>
        </div>
    </div>
</div>

<script>
let overtimeMap = null;

function escOvertimeMap(value) {
    return String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function openOvertimeMap(button) {
    const data = JSON.parse(button.dataset.overtimeMap || '{}');
    const points = data.points || [];
    if (!points.length) return;

    const modal = document.getElementById('overtimeMapModal');
    document.getElementById('overtimeMapTitle').textContent = data.title || 'Jejak lokasi lembur';
    modal.classList.remove('hidden');
    modal.classList.add('flex');

    setTimeout(() => {
        if (overtimeMap) { overtimeMap.remove(); overtimeMap = null; }
        overtimeMap = L.map('overtimeMapCanvas');
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '© OSM' }).addTo(overtimeMap);

        const bounds = [];
        if (data.office) {
            L.circle([data.office.lat, data.office.lng], { radius: data.office.radius, color: '#6366f1', weight: 1, fillOpacity: 0.06 })
                .addTo(overtimeMap).bindTooltip('Kantor');
            bounds.push([data.office.lat, data.office.lng]);
        }

        const line = points.map((p) => [p.lat, p.lng]);
        L.polyline(line, { color: '#6366f1', weight: 3, opacity: 0.7, dashArray: '6 6' }).addTo(overtimeMap);
        points.forEach((p, i) => {
            const isLast = i === points.length - 1;
            const color = p.is_mocked ? '#ef4444' : (p.inside_office === false && data.office ? '#f59e0b' : '#6366f1');
            let label = escOvertimeMap(p.time);
            if (p.accuracy) label += ' · ±' + Math.round(p.accuracy) + ' m';
            if (p.is_mocked) label += ' · Fake GPS';
            L.circleMarker([p.lat, p.lng], { radius: isLast || i === 0 ? 7 : 4, color: '#ffffff', weight: 1, fillColor: color, fillOpacity: 1 })
                .addTo(overtimeMap).bindTooltip(label);
        });

        overtimeMap.fitBounds(bounds.concat(line), { padding: [30, 30], maxZoom: 17 });
    }, 50);
}

function closeOvertimeMap() {
    const modal = document.getElementById('overtimeMapModal');
    modal.classList.add('hidden');
    modal.classList.remove('flex');
    if (overtimeMap) { overtimeMap.remove(); overtimeMap = null; }
}
</script>
