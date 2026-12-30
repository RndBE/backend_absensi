@extends('employee.layouts.app')
@section('title', 'Kalender')

@section('content')
@php
    // Kelas ditulis utuh karena Tailwind memindai berkas ini sebagai teks.
    $styles = [
        'holiday' => ['color' => 'bg-red-600', 'icon' => 'flag'],
        'event' => ['color' => 'bg-blue-600', 'icon' => 'event', 'band' => 'bg-blue-600/15'],
        'cuti' => ['color' => 'bg-amber-600', 'icon' => 'beach_access', 'band' => 'bg-amber-600/15'],
        'izin' => ['color' => 'bg-lime-700', 'icon' => 'task', 'band' => 'bg-lime-700/15'],
        'sakit' => ['color' => 'bg-sky-500', 'icon' => 'sick', 'band' => 'bg-sky-500/15'],
        'wfh' => ['color' => 'bg-teal-600', 'icon' => 'home_work', 'band' => 'bg-teal-600/15'],
        'colleague' => ['color' => 'bg-slate-500', 'icon' => 'person_off'],
        'birthday' => ['color' => 'bg-purple-600', 'icon' => 'cake'],
    ];
    // Ikon rekan sama dengan ikon milik sendiri, tetapi berlatar pucat supaya tidak tertukar.
    $colleagueStyles = [
        'cuti' => 'bg-amber-600/15 text-amber-700',
        'izin' => 'bg-lime-700/15 text-lime-700',
        'sakit' => 'bg-sky-500/15 text-sky-600',
    ];
    // Cuti, izin, dan sakit dibedakan; yang lain menurut jenisnya.
    $kind = \App\Support\CalendarSheet::kind(...);
    $legend = collect(\App\Support\CompanyCalendar::TYPES)
        ->flatMap(fn ($label, $type) => $type === 'leave' ? \App\Support\CompanyCalendar::LEAVE_LABELS : [$type => $label]);
    $days = collect($calendar['days']);
    // Bulan ini membuka hari ini; bulan lain membuka tanggal 1.
    $selected = $isCurrentMonth ? $calendar['today'] : $days->first()['date'];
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

    {{-- Kalender sobek: lembar tanggal terpilih, kisi bulan, lalu rinciannya. Di layar lebar kisinya di kanan. --}}
    <div class="grid gap-4 lg:grid-cols-5 lg:grid-rows-[auto_1fr] lg:gap-x-6">
        <section class="isolate lg:col-span-2" aria-live="polite">
            <div class="cal-head relative z-20 flex h-14 items-center justify-between rounded-t-2xl px-2 text-white">
                <a href="{{ route('employee.calendar.index', ['month' => $previousMonth]) }}" title="Bulan sebelumnya" aria-label="Bulan sebelumnya" data-calendar-turn="-1"
                   class="inline-flex h-10 w-10 items-center justify-center rounded-lg hover:bg-white/10 transition">
                    <span class="material-symbols-outlined">chevron_left</span>
                </a>
                <div class="text-center leading-tight">
                    <h2 class="text-[16px] font-black">{{ $calendar['month_label'] }}</h2>
                    @unless($isCurrentMonth)
                        <a href="{{ route('employee.calendar.index') }}" class="text-[12px] font-bold text-red-200 hover:underline">Ke bulan ini</a>
                    @endunless
                </div>
                <a href="{{ route('employee.calendar.index', ['month' => $nextMonth]) }}" title="Bulan berikutnya" aria-label="Bulan berikutnya" data-calendar-turn="1"
                   class="inline-flex h-10 w-10 items-center justify-center rounded-lg hover:bg-white/10 transition">
                    <span class="material-symbols-outlined">chevron_right</span>
                </a>
            </div>
            <div class="cal-pad">
                @foreach($days as $day)
                    @php $date = \Illuminate\Support\Carbon::parse($day['date'])->locale('id'); @endphp
                    <div data-calendar-sheet="{{ $day['date'] }}" class="cal-sheet" @if($day['date'] !== $selected) hidden @endif>
                        <div class="min-w-0 flex-1">
                            <div class="{{ $date->isSunday() || collect($day['items'])->contains('type', 'holiday') ? 'text-red-600' : 'text-gray-900' }}">
                                <div class="text-[15px] font-bold leading-tight">{{ $date->translatedFormat('l') }}</div>
                                <div class="text-[84px] font-black leading-[0.98] tracking-[-4px]">{{ $date->day }}</div>
                            </div>
                            {{-- Nama hari libur bisa panjang, dan saat itu baris jamnya kosong. --}}
                            <div class="{{ isset($day['schedule']['time']) ? 'truncate' : 'line-clamp-2' }} text-[12.5px] leading-snug text-gray-500">{{ \App\Support\CalendarSheet::status($day) }}</div>
                            <div class="truncate text-[12.5px] leading-snug text-gray-500">{{ $day['schedule']['time'] ?? '' }}</div>
                        </div>
                        @include('employee.calendar._scene', ['scene' => \App\Support\CalendarSheet::scene($day)])
                    </div>
                @endforeach
            </div>
        </section>

        <section class="relative z-10 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm sm:p-5 lg:col-span-3 lg:col-start-3 lg:row-span-2 lg:row-start-1 lg:self-start">
            <div class="grid grid-cols-7 text-center text-[11.5px] font-bold text-gray-500" aria-hidden="true">
                @foreach(['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'] as $name)
                    <div class="py-1.5 {{ $loop->last ? 'text-red-600' : '' }}">{{ $name }}</div>
                @endforeach
            </div>

            {{-- Kisinya masuk dari arah bulannya; di layar sentuh bulan juga diganti dengan menggeser. --}}
            <div class="cal-month">
                <div data-calendar-month class="grid grid-cols-7 {{ [1 => 'cal-from-next', -1 => 'cal-from-previous'][$direction] ?? '' }}">
                    @for($i = 0; $i < $leadingBlanks; $i++)
                        <div></div>
                    @endfor
                    @foreach($days as $day)
                        @php
                            $kinds = collect($day['items'])->map($kind)->unique();
                            $weekday = ($leadingBlanks + $loop->index) % 7;
                            $isRed = $kinds->contains('holiday') || $weekday === 6;
                            // Sabtu selalu abu-abu, juga untuk yang jadwalnya masuk atau belum diatur.
                            $isGrey = $weekday === 5 || ($day['schedule']['is_off'] ?? false);
                            $band = $bands[$day['date']] ?? null;
                            $summary = collect($day['items'])->map(fn ($item) => $item['label'].': '.$item['title'])->join(', ');
                        @endphp
                        <button type="button" data-calendar-day="{{ $day['date'] }}" aria-pressed="{{ $day['date'] === $selected ? 'true' : 'false' }}"
                                aria-label="{{ $day['date_label'] }}{{ $summary ? '. '.$summary : '' }}" style="--day: {{ $loop->index }}"
                                class="cal-day group">
                            @if($band)
                                <span class="cal-band {{ $styles[$band['kind']]['band'] }} {{ $band['joins_previous'] ? 'left-0' : 'left-1 rounded-l-[10px]' }} {{ $band['joins_next'] ? 'right-0' : 'right-1 rounded-r-[10px]' }}"></span>
                            @endif
                            <span class="relative inline-flex h-6 min-w-6 items-center justify-center rounded-full px-1 text-[14px] font-bold tabular-nums transition-colors
                                {{ $day['date'] === $calendar['today'] ? 'bg-indigo-600 text-white' : ($isRed ? 'text-red-600' : ($isGrey ? 'text-gray-400' : 'text-gray-800')) }}">{{ (int) substr($day['date'], 8) }}</span>
                            <span class="cal-dots">
                                @foreach($kinds as $name)
                                    <span class="h-1.5 w-1.5 rounded-full {{ $styles[$name]['color'] }}"></span>
                                @endforeach
                            </span>
                        </button>
                    @endforeach
                </div>
            </div>

            <div class="mt-3 flex flex-wrap justify-center gap-x-4 gap-y-1.5 text-[11px] text-gray-500">
                @foreach($legend as $name => $label)
                    <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-full {{ $styles[$name]['color'] }}"></span>{{ $label }}</span>
                @endforeach
            </div>
        </section>

        <section class="relative z-10 lg:col-span-2 lg:row-start-2" aria-live="polite">
            {{-- Rincian semua tanggal dirender server supaya isinya tetap di-escape Blade; JS hanya memilih. --}}
            @foreach($days as $day)
                <div data-calendar-detail="{{ $day['date'] }}" @if($day['date'] !== $selected) hidden @endif>
                    <h3 class="px-1 text-[15px] font-black text-gray-900">{{ $day['date_label'] }}</h3>
                    @if($day['items'] === [])
                        <p class="mt-1.5 px-1 text-[13px] text-gray-500">Tidak ada libur atau acara di tanggal ini.</p>
                    @endif
                    {{-- Dikelompokkan per jenis: beberapa rekan yang cuti cukup satu judul. --}}
                    <div class="stagger mt-2.5 space-y-2.5">
                        @foreach(collect($day['items'])->groupBy(\App\Support\CalendarSheet::group(...)) as $items)
                            @php
                                $first = $items[0];
                                $category = $first['type'] === 'colleague' ? $first['category'] : null;
                                $style = $styles[$category ?? $kind($first)];
                            @endphp
                            <div class="flex items-start gap-3 rounded-2xl border border-gray-200 bg-white p-3.5 shadow-sm">
                                <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl {{ $category ? $colleagueStyles[$category] : 'text-white '.$style['color'] }}">
                                    <span class="material-symbols-outlined text-[20px]">{{ $style['icon'] }}</span>
                                </span>
                                <div class="min-w-0 flex-1 space-y-2.5">
                                    @foreach($items as $item)
                                        <div>
                                            @if($loop->first)
                                                <div class="text-[11.5px] text-gray-500">{{ $category ? \App\Support\CompanyCalendar::COLLEAGUE_LABELS[$category] : $item['label'] }}</div>
                                            @endif
                                            <div class="text-[14px] font-bold text-gray-900 break-words">{{ $item['title'] }}</div>
                                            @if($item['detail'])
                                                <div class="mt-0.5 text-[12.5px] text-gray-500">{{ $item['detail'] }}</div>
                                            @endif
                                            @if($item['range'])
                                                <div class="mt-0.5 text-[12.5px] text-gray-500">{{ $item['range'] }}</div>
                                            @endif
                                            @if($item['location'])
                                                <div class="mt-0.5 flex items-start gap-1 text-[12.5px] text-gray-500">
                                                    <span class="material-symbols-outlined text-[15px] shrink-0">location_on</span>
                                                    <span class="min-w-0 break-words">{{ $item['location'] }}</span>
                                                </div>
                                            @endif
                                            @if($item['description'])
                                                <p class="mt-1.5 text-[13px] leading-relaxed text-gray-700 whitespace-pre-line break-words">{{ $item['description'] }}</p>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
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
        const days = [...document.querySelectorAll('[data-calendar-day]')];
        const details = document.querySelectorAll('[data-calendar-detail]');
        const sheets = [...document.querySelectorAll('[data-calendar-sheet]')];
        const still = window.matchMedia('(prefers-reduced-motion: reduce)');
        let current = sheets.find((sheet) => ! sheet.hidden);
        let layer = 1;

        const settled = { transform: 'none', opacity: 1 };
        const fallen = { transform: 'perspective(700px) translate(-10px, 210px) rotateZ(-9deg) rotateX(-40deg)', opacity: 0 };
        // Memudar di separuh akhir jatuhnya, supaya tidak menutupi rincian di bawahnya.
        const falling = [settled, { opacity: 1, offset: 0.5 }, fallen];
        const placing = [fallen, { opacity: 1, offset: 0.5 }, settled];

        // Lembar selain yang terpilih disembunyikan begitu selesai bergerak.
        function tidy() {
            sheets.forEach((sheet) => {
                sheet.hidden = sheet !== current && ! sheet.moving;
                if (sheet.hidden) sheet.classList.remove('is-torn');
            });
        }

        function move(sheet, frames, easing) {
            sheet.moving?.cancel();
            sheet.style.zIndex = ++layer;
            sheet.classList.add('is-torn');
            const moving = sheet.moving = sheet.animate(frames, { duration: 560, easing });
            moving.onfinish = () => {
                sheet.moving = null;
                if (sheet === current) {
                    sheet.classList.remove('is-torn');
                    // Terpasang lagi: semua lembar di bawahnya sudah tertutup.
                    sheets.forEach((other) => { if (other !== sheet && ! other.moving) other.hidden = true; });
                }
                tidy();
            };
        }

        function turnTo(next) {
            const previous = current;
            if (next === previous) return;
            const forward = next.dataset.calendarSheet > previous.dataset.calendarSheet;
            current = next;
            next.moving?.cancel();
            next.moving = null;
            next.classList.remove('is-torn');
            next.hidden = false;

            if (still.matches || ! next.animate) return tidy();
            if (forward) {
                // Lembar baru sudah ada di bawah; yang lama tersobek dan jatuh.
                next.style.zIndex = 1;
                move(previous, falling, 'cubic-bezier(.55, 0, .9, .5)');
            } else {
                move(next, placing, 'cubic-bezier(.1, .5, .45, 1)');
            }
        }

        function select(day) {
            const previous = days.find((other) => other.getAttribute('aria-pressed') === 'true');
            if (previous === day) return;
            days.forEach((other) => other.setAttribute('aria-pressed', String(other === day)));
            details.forEach((detail) => { detail.hidden = detail.dataset.calendarDetail !== day.dataset.calendarDay; });
            turnTo(sheets.find((sheet) => sheet.dataset.calendarSheet === day.dataset.calendarDay));

            // Penanda pilihan meluncur dari tanggal sebelumnya.
            if (previous && ! still.matches && day.animate) {
                day.animate([
                    { transform: `translate(${previous.offsetLeft - day.offsetLeft}px, ${previous.offsetTop - day.offsetTop}px)` },
                    { transform: 'none' },
                ], { duration: 320, easing: 'cubic-bezier(.2, .7, .2, 1)', pseudoElement: '::before' });
            }
        }

        days.forEach((day) => day.addEventListener('click', () => select(day)));

        // Ganti bulan memuat halaman baru: kisi ini keluar dulu, dan kisi bulan baru masuk dari sisi lainnya.
        const month = document.querySelector('[data-calendar-month]');
        const turns = [...document.querySelectorAll('[data-calendar-turn]')];
        let leaving = null;

        turns.forEach((link) => link.addEventListener('click', (event) => {
            const opensElsewhere = event.ctrlKey || event.metaKey || event.shiftKey || event.altKey;
            if (opensElsewhere || still.matches || ! month.animate) return;
            leaving?.cancel();
            leaving = month.animate(
                [{ transform: 'none' }, { transform: `translateX(${link.dataset.calendarTurn * -100}%)` }],
                { duration: 260, easing: 'cubic-bezier(.4, 0, 1, 1)', fill: 'forwards' },
            );
        }));

        // Kembali lewat tombol Back menampilkan halaman yang tersimpan, dengan kisi yang sudah keluar.
        window.addEventListener('pageshow', () => leaving?.cancel());

        let start = null;
        month.addEventListener('touchstart', (event) => {
            const [finger, second] = event.touches;
            start = second ? null : { x: finger.clientX, y: finger.clientY };
        }, { passive: true });
        month.addEventListener('touchcancel', () => { start = null; });
        month.addEventListener('touchend', (event) => {
            if (! start) return;
            const x = event.changedTouches[0].clientX - start.x;
            const y = event.changedTouches[0].clientY - start.y;
            start = null;
            // Hanya geseran yang jelas mendatar; yang tegak untuk menggulir halaman.
            if (Math.abs(x) < 50 || Math.abs(x) < Math.abs(y) * 1.5) return;
            turns.find((link) => link.dataset.calendarTurn === (x < 0 ? '1' : '-1')).click();
        });
    })();
</script>
@endpush
