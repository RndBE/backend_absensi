{{--
    Gambar bergerak di lembar tanggal, sama dengan CalendarScene di app mobile. Animasinya CSS
    (.cal-scene di app.css) dan diputar tiap kali lembarnya ditampilkan. Hiasan saja: semua
    keterangannya juga tertulis sebagai teks.
--}}
@php
    $kind = $scene['kind'] ?? null;
    $length = fn (array $span) => $span['end'] === null ? 0.5 : min((($span['end'] - $span['start']) + 1440) % 1440, 720);
@endphp
<div class="cal-scene relative shrink-0" aria-hidden="true">
<svg class="{{ in_array($kind, ['sea', 'hills', 'home', 'picture'], true) ? 'cal-round' : 'overflow-visible' }} block h-[116px] w-[116px]" viewBox="0 0 120 120" fill="none">
    @if($kind === null)
        <circle cx="60" cy="60" r="52" fill="#1B2838" fill-opacity=".05"/>
    @elseif($kind === 'hours')
        @php
            // Jarum mengikuti acara bila ada, kalau tidak mengikuti jam kerja, dan berhenti di jam selesai.
            $hand = $scene['event'] ?? $scene['shift'];
            $from = $hand['start'] ?? 0;
            $to = $hand ? $from + ($hand['end'] === null ? 0 : $length($hand)) : 600;
        @endphp
        <circle cx="60" cy="60" r="52" fill="#1B2838" fill-opacity=".05"/>
        @for($hour = 0; $hour < 12; $hour++)
            <path d="M60 32v{{ $hour % 3 ? 2.5 : 5 }}" transform="rotate({{ $hour * 30 }} 60 60)" stroke="#1B2838" stroke-opacity=".35" stroke-width="{{ $hour % 3 ? 1.4 : 2 }}" stroke-linecap="round"/>
        @endfor
        {{-- Satu putaran = 720 menit, jadi panjang garisnya langsung dalam menit. --}}
        @foreach([[47, '#1B2838', $scene['shift'], false, true], [37.5, '#2563EB', $scene['event'], $scene['all_day'], $scene['event'] !== null || $scene['all_day']]] as [$radius, $color, $span, $full, $shown])
            @continue(! $shown)
            <circle cx="60" cy="60" r="{{ $radius }}" stroke="{{ $color }}" stroke-opacity=".1" stroke-width="7"/>
            @if($span || $full)
                <circle class="cal-arc" cx="60" cy="60" r="{{ $radius }}" pathLength="720" stroke="{{ $color }}" stroke-width="7" stroke-linecap="round"
                        stroke-dasharray="{{ $full ? 720 : $length($span) }} 1440" transform="rotate({{ ($span['start'] ?? 0) / 2 - 90 }} 60 60)"/>
            @endif
        @endforeach
        <path class="cal-hand" style="--from: {{ $from / 2 }}deg; --to: {{ $to / 2 }}deg" d="M60 60V46" stroke="#1B2838" stroke-width="4" stroke-linecap="round"/>
        <path class="cal-hand" style="--from: {{ $from * 6 }}deg; --to: {{ $to * 6 }}deg" d="M60 60V39" stroke="#1B2838" stroke-width="2.6" stroke-linecap="round"/>
        <circle cx="60" cy="60" r="3.4" fill="#D92027"/>
    @elseif($kind === 'sea' || $kind === 'hills')
        @php $sun = $kind === 'sea' ? '#F59E0B' : '#DC2626'; @endphp
        <circle cx="60" cy="60" r="52" fill="{{ $sun }}" fill-opacity=".13"/>
        <g class="cal-sun">
            <g class="cal-rays" stroke="{{ $sun }}" stroke-width="3" stroke-linecap="round">
                @for($ray = 0; $ray < 12; $ray++)
                    <path d="M60 30v-6" transform="rotate({{ $ray * 30 }} 60 54)"/>
                @endfor
            </g>
            <circle cx="60" cy="54" r="18" fill="{{ $sun }}"/>
        </g>
        @if($kind === 'sea')
            <path class="cal-wave" style="--shift: 68px" fill="#8CC8E8" d="M-102 76q8.5 -6 17 0t17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0V122H-102z"/>
            <path class="cal-wave" style="--shift: -68px" fill="#2D9CDB" d="M-110 88q8.5 -7 17 0t17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0 17 0V122H-110z"/>
        @else
            <ellipse class="cal-rise" cx="88" cy="112" rx="50" ry="33" fill="#4A6382"/>
            <ellipse class="cal-rise" style="--delay: .14s" cx="34" cy="112" rx="56" ry="29" fill="#1B2838"/>
        @endif
    @elseif($kind === 'home')
        <circle cx="60" cy="60" r="52" fill="#0D9488" fill-opacity=".12"/>
        <path d="M0 91h120v29H0z" fill="#0D9488" fill-opacity=".3"/>
        <g class="cal-rise">
            <path d="M39 62h42v30H39z" fill="#0D9488"/>
            <path d="M31 65l29-23 29 23z" fill="#1B2838"/>
            <rect class="cal-lamp" x="51" y="70" width="18" height="14" rx="2" fill="#F59E0B"/>
        </g>
        @foreach([6, 12.5, 19] as $index => $radius)
            <path class="cal-signal" style="--delay: {{ 0.84 + $index * 0.14 }}s" stroke="#0D9488" stroke-width="3" stroke-linecap="round"
                  d="M{{ 60 - $radius * 0.7071 }} {{ 37 - $radius * 0.7071 }}A{{ $radius }} {{ $radius }} 0 0 1 {{ 60 + $radius * 0.7071 }} {{ 37 - $radius * 0.7071 }}"/>
        @endforeach
    @elseif($kind === 'cake')
        <circle cx="60" cy="60" r="52" fill="#9333EA" fill-opacity=".12"/>
        <rect class="cal-tier" x="30" y="90" width="60" height="4" rx="2" fill="#1B2838"/>
        <rect class="cal-tier" style="--delay: .11s" x="37" y="72" width="46" height="18" rx="3.5" fill="#9333EA"/>
        <rect class="cal-tier" style="--delay: .25s" x="45" y="58" width="30" height="14" rx="3.5" fill="#C792F2"/>
        @for($i = 0; $i < 5; $i++)
            <circle class="cal-pop" style="--delay: {{ 0.5 + $i * 0.04 }}s" cx="{{ 42 + $i * 9 }}" cy="73" r="3.4" fill="#fff"/>
        @endfor
        <rect class="cal-candle" x="58" y="45" width="4" height="13" rx="1" fill="#D92027"/>
        <ellipse class="cal-flame" cx="60" cy="39" rx="3" ry="5" fill="#F59E0B"/>
        @foreach([[-2.75, 47, '#DC2626'], [-2.35, 41, '#F59E0B'], [-2, 49, '#2563EB'], [-1.15, 48, '#0D9488'], [-0.8, 42, '#DC2626'], [-0.4, 47, '#F59E0B'], [-3.15, 42, '#0D9488'], [0, 43, '#2563EB']] as $index => [$angle, $distance, $color])
            <rect class="cal-confetti" style="--x: {{ round(60 + cos($angle) * $distance, 1) }}px; --y: {{ round(52 + sin($angle) * $distance * 0.8, 1) }}px; --turn: {{ round($index * 51.6 + 137.5) }}deg"
                  x="-2.8" y="-1.6" width="5.6" height="3.2" rx="1" fill="{{ $color }}"/>
        @endforeach
    @elseif($kind === 'picture')
        @foreach(\App\Support\CalendarPictures::LAYERS[$scene['theme']] as [$motion, $delay, $color, $path, [$x, $y], $stroke])
            <path class="cal-m-{{ $motion }}" style="--delay: {{ $delay }}s; transform-origin: {{ $x }}px {{ $y }}px" d="{{ $path }}"
                  @if($stroke) stroke="{{ $color }}" stroke-width="{{ $stroke }}" stroke-linecap="round" stroke-linejoin="round" @else fill="{{ $color }}" @endif/>
        @endforeach
    @endif
</svg>
@if($scene['is_collective_leave'] ?? false)
    {{-- Koper kecil di pojok gambar, penanda cuti bersama. --}}
    <svg class="cal-m-pop absolute bottom-[4px] right-[4px] h-[33px] w-[33px]" style="--delay: .84s" viewBox="-17 -17 34 34" fill="none">
        <circle r="17" fill="#fff"/>
        <circle r="14.5" fill="#1B2838"/>
        <rect x="-8" y="-3.5" width="16" height="10.5" rx="2" fill="#fff"/>
        <rect x="-3.5" y="-7" width="7" height="7" rx="1.5" stroke="#fff" stroke-width="2"/>
    </svg>
@endif
</div>
