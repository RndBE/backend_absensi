@extends('employee.layouts.app')
@section('title', 'Kalender')

@section('content')
@php
    // Kelas ditulis utuh karena Tailwind memindai berkas ini sebagai teks.
    $styles = [
        'holiday' => ['dot' => 'bg-red-500', 'icon' => 'celebration', 'box' => 'bg-red-50 text-red-600'],
        'event' => ['dot' => 'bg-blue-600', 'icon' => 'event', 'box' => 'bg-blue-50 text-blue-600'],
        'leave' => ['dot' => 'bg-amber-500', 'icon' => 'event_available', 'box' => 'bg-amber-50 text-amber-600'],
        'wfh' => ['dot' => 'bg-teal-500', 'icon' => 'home_work', 'box' => 'bg-teal-50 text-teal-600'],
        'colleague' => ['dot' => 'bg-slate-500', 'icon' => 'person_off', 'box' => 'bg-slate-100 text-slate-600'],
        'birthday' => ['dot' => 'bg-purple-500', 'icon' => 'cake', 'box' => 'bg-purple-50 text-purple-600'],
    ];
    $days = collect($calendar['days']);
    // Yang dibuka pertama: hari ini, atau tanggal pertama yang ada isinya di bulan lain.
    $selected = $isCurrentMonth
        ? $calendar['today']
        : ($days->first(fn ($day) => $day['items'] !== []) ?? $days->first())['date'];
@endphp

<div class="space-y-4">
    <div>
        <a href="{{ route('employee.dashboard') }}" class="mb-2 inline-flex items-center gap-1 text-[12px] font-semibold text-gray-500 hover:text-indigo-600">
            <span class="material-symbols-outlined text-[16px]">arrow_back</span>
            Dashboard
        </a>
        <h1 class="text-[22px] font-black text-gray-900">Kalender</h1>
        <p class="mt-1 text-[13px] text-gray-500">Hari libur, acara kantor, ulang tahun, cuti rekan, serta jadwal dan cuti Anda.</p>
    </div>

    <div class="grid gap-4 lg:grid-cols-5 lg:items-start">
        <section class="rounded-xl border border-gray-200 bg-white shadow-sm p-3 sm:p-5 lg:col-span-3">
            <div class="flex items-center justify-between gap-2">
                <a href="{{ route('employee.calendar.index', ['month' => $previousMonth]) }}" title="Bulan sebelumnya" aria-label="Bulan sebelumnya"
                   class="inline-flex h-10 w-10 items-center justify-center rounded-lg text-gray-600 hover:bg-gray-100 transition">
                    <span class="material-symbols-outlined">chevron_left</span>
                </a>
                <div class="text-center">
                    <h2 class="text-[16px] font-black text-gray-900">{{ $calendar['month_label'] }}</h2>
                    @unless($isCurrentMonth)
                        <a href="{{ route('employee.calendar.index') }}" class="text-[12px] font-bold text-indigo-600 hover:underline">Ke bulan ini</a>
                    @endunless
                </div>
                <a href="{{ route('employee.calendar.index', ['month' => $nextMonth]) }}" title="Bulan berikutnya" aria-label="Bulan berikutnya"
                   class="inline-flex h-10 w-10 items-center justify-center rounded-lg text-gray-600 hover:bg-gray-100 transition">
                    <span class="material-symbols-outlined">chevron_right</span>
                </a>
            </div>

            <div class="mt-3 grid grid-cols-7 text-center text-[11px] font-bold text-gray-400" aria-hidden="true">
                @foreach(['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'] as $name)
                    <div class="py-1.5">{{ $name }}</div>
                @endforeach
            </div>

            <div class="grid grid-cols-7 gap-1">
                @for($i = 0; $i < $leadingBlanks; $i++)
                    <div></div>
                @endfor
                @foreach($days as $day)
                    @php
                        $types = collect($day['items'])->pluck('type')->unique();
                        $isHoliday = $types->contains('holiday');
                        $isOff = $isHoliday || ($day['schedule']['is_off'] ?? false);
                        $summary = collect($day['items'])->map(fn ($item) => $item['label'].': '.$item['title'])->join(', ');
                    @endphp
                    <button type="button" data-calendar-day="{{ $day['date'] }}" aria-pressed="{{ $day['date'] === $selected ? 'true' : 'false' }}"
                            aria-label="{{ $day['date_label'] }}{{ $summary ? '. '.$summary : '' }}"
                            class="group flex h-12 sm:h-14 flex-col items-center justify-center gap-1 rounded-lg border border-transparent cursor-pointer transition hover:bg-gray-100 aria-pressed:border-indigo-600 aria-pressed:bg-indigo-50">
                        <span class="inline-flex h-6 min-w-6 items-center justify-center rounded-full px-1 text-[13px] font-bold tabular-nums
                            {{ $day['date'] === $calendar['today'] ? 'bg-indigo-600 text-white' : ($isHoliday ? 'text-red-600' : ($isOff ? 'text-gray-400' : 'text-gray-800')) }}">{{ (int) substr($day['date'], 8) }}</span>
                        <span class="flex h-1.5 items-center gap-px sm:gap-0.5">
                            @foreach($types as $type)
                                <span class="h-1.5 w-1.5 rounded-full {{ $styles[$type]['dot'] }}"></span>
                            @endforeach
                        </span>
                    </button>
                @endforeach
            </div>

            <div class="mt-4 flex flex-wrap gap-x-4 gap-y-1.5 border-t border-gray-100 pt-3 text-[11px] text-gray-500">
                @foreach(\App\Support\CompanyCalendar::TYPES as $type => $label)
                    <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-full {{ $styles[$type]['dot'] }}"></span>{{ $label }}</span>
                @endforeach
            </div>
        </section>

        <section class="rounded-xl border border-gray-200 bg-white shadow-sm lg:col-span-2" aria-live="polite">
            {{-- Rincian semua tanggal dirender server supaya isinya tetap di-escape Blade; JS hanya memilih. --}}
            @foreach($days as $day)
                <div data-calendar-detail="{{ $day['date'] }}" @if($day['date'] !== $selected) hidden @endif>
                    <div class="border-b border-gray-100 px-5 py-4">
                        <h3 class="text-[14px] font-black text-gray-900">{{ $day['date_label'] }}</h3>
                        @if($day['schedule'])
                            <p class="mt-1 text-[12px] text-gray-500">
                                {{ $day['schedule']['is_off'] ? 'Anda libur' : 'Jadwal Anda: '.$day['schedule']['name'].($day['schedule']['time'] ? ', '.$day['schedule']['time'] : '') }}
                            </p>
                        @endif
                    </div>
                    <div class="divide-y divide-gray-100">
                        @forelse($day['items'] as $item)
                            <div class="flex items-start gap-3 px-5 py-3.5">
                                <span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg {{ $styles[$item['type']]['box'] }}">
                                    <span class="material-symbols-outlined text-[18px]">{{ $styles[$item['type']]['icon'] }}</span>
                                </span>
                                <div class="min-w-0 flex-1">
                                    <div class="text-[11px] font-bold text-gray-400">{{ $item['label'] }}</div>
                                    <div class="text-[13.5px] font-bold text-gray-900 break-words">{{ $item['title'] }}</div>
                                    @if($item['detail'])
                                        <div class="mt-0.5 text-[12px] text-gray-500">{{ $item['detail'] }}</div>
                                    @endif
                                    @if($item['range'])
                                        <div class="mt-0.5 text-[12px] text-gray-500">{{ $item['range'] }}</div>
                                    @endif
                                    @if($item['location'])
                                        <div class="mt-0.5 flex items-start gap-1 text-[12px] text-gray-500">
                                            <span class="material-symbols-outlined text-[15px] shrink-0">location_on</span>
                                            <span class="min-w-0 break-words">{{ $item['location'] }}</span>
                                        </div>
                                    @endif
                                    @if($item['description'])
                                        <p class="mt-1.5 text-[12.5px] leading-relaxed text-gray-600 whitespace-pre-line break-words">{{ $item['description'] }}</p>
                                    @endif
                                </div>
                            </div>
                        @empty
                            <p class="px-5 py-6 text-center text-[13px] text-gray-400">Tidak ada libur atau acara di tanggal ini.</p>
                        @endforelse
                    </div>
                </div>
            @endforeach
        </section>
    </div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        const days = document.querySelectorAll('[data-calendar-day]');
        const details = document.querySelectorAll('[data-calendar-detail]');

        days.forEach((day) => day.addEventListener('click', () => {
            days.forEach((other) => other.setAttribute('aria-pressed', String(other === day)));
            details.forEach((detail) => { detail.hidden = detail.dataset.calendarDetail !== day.dataset.calendarDay; });
        }));
    })();
</script>
@endpush
