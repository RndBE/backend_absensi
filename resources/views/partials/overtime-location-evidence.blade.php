{{--
    Bukti lokasi Live Location untuk satu pengajuan lembur (App\Support\OvertimeLocationEvidence).
    Variabel: $evidence (array|null). Peta dibuka lewat partials.overtime-location-map (sekali per halaman).
--}}
@php
    $ev = $evidence ?? null;
    // Live Location belum pernah dipakai: tidak perlu memenuhi kartu dengan "tidak ada titik".
    $showEvidence = $ev && ($ev['show'] ?? ($ev['status'] === \App\Support\OvertimeLocationEvidence::STATUS_OK || \App\Support\LiveLocation::enabled()));
@endphp
@if($showEvidence)
    @php
        $isOk = $ev['status'] === \App\Support\OvertimeLocationEvidence::STATUS_OK;
        $tone = ! $isOk ? 'bg-gray-50 border-gray-200 text-gray-600'
            : ($ev['mocked'] > 0 ? 'bg-red-50 border-red-200 text-red-700'
            : ($ev['outside_office'] > 0 ? 'bg-amber-50 border-amber-200 text-amber-800' : 'bg-emerald-50 border-emerald-200 text-emerald-800'));
    @endphp
    <div class="mt-2 rounded-lg border px-3 py-2 text-[11.5px] {{ $tone }}">
        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
            <span class="material-symbols-outlined text-[14px]">my_location</span>
            <span class="font-semibold">Bukti lokasi lembur</span>
            @if($ev['window_start'])
                <span class="opacity-70">(jam {{ $ev['window_start'] }}–{{ $ev['window_end'] }}{{ $ev['clock_out'] ? ', clock out '.$ev['clock_out'] : ', belum clock out' }})</span>
            @endif
        </div>
        <div class="mt-0.5">{{ $ev['summary'] }}</div>
        @if($isOk)
            <button type="button"
                class="mt-1 inline-flex items-center gap-1 font-semibold text-indigo-600 hover:text-indigo-800 cursor-pointer"
                data-overtime-map="{{ json_encode(['points' => $ev['points'], 'office' => $ev['office'], 'title' => $mapTitle ?? 'Jejak lokasi lembur']) }}"
                onclick="openOvertimeMap(this)">
                <span class="material-symbols-outlined text-[14px]">map</span> Lihat peta
            </button>
        @endif
    </div>
@endif
