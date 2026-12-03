@extends('admin.layouts.app')
@section('title', 'Import Hari Libur ' . $year)

@php
    $categoryLabels = [
        'national' => ['Libur Nasional', 'bg-red-50 text-red-600'],
        'collective' => ['Cuti Bersama', 'bg-amber-50 text-amber-700'],
        'observance' => ['Perayaan (bukan libur)', 'bg-gray-100 text-gray-500'],
    ];
    $hasOld = old('items') !== null;
@endphp

@section('content')
<div class="max-w-5xl space-y-4">
    <div class="flex items-center justify-between">
        <h2 class="text-[18px] font-bold text-gray-900">Import Hari Libur {{ $year }}</h2>
        <a href="{{ route('admin.holidays.index', ['year' => $year]) }}" class="text-[12px] font-semibold text-gray-500 hover:text-gray-700">
            <span class="material-symbols-outlined text-[14px] align-text-bottom">arrow_back</span> Kembali
        </a>
    </div>

    @if($source === 'official')
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-[12px] text-emerald-800">
            <strong>Sumber: SKB resmi.</strong> {{ $reference }}.
            Libur nasional sudah dicentang. Cuti bersama dicentang sendiri sesuai kebijakan perusahaan.
        </div>
    @else
        <div class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-[12px] text-amber-900">
            <strong>Sumber: {{ $source_label }} (tidak resmi).</strong>
            SKB tahun {{ $year }} belum tercatat di sistem, jadi daftar ini diambil dari kalender online.
            Cocokkan dulu dengan SKB libur nasional dan cuti bersama sebelum menyimpan: tanggal bisa kurang,
            salah kategori, atau bertanda <em>belum pasti</em>. Nama boleh diubah langsung di kolom Nama.
        </div>
    @endif

    <form action="{{ route('admin.holidays.import-national') }}" method="POST" class="bg-white rounded-xl border border-gray-200 shadow-sm">
        @csrf
        <input type="hidden" name="year" value="{{ $year }}">

        <div class="overflow-x-auto">
            <table class="w-full text-[12.5px]">
                <thead>
                    <tr class="border-b border-gray-100 text-left text-[11px] uppercase tracking-wide text-gray-500">
                        <th class="px-4 py-3 w-10">
                            <input type="checkbox" class="accent-indigo-500" title="Centang / hapus centang semua" onclick="document.querySelectorAll('.holiday-pick').forEach(c => c.checked = this.checked)">
                        </th>
                        <th class="px-3 py-3 whitespace-nowrap">Tanggal</th>
                        <th class="px-3 py-3">Nama</th>
                        <th class="px-3 py-3 whitespace-nowrap">Kategori</th>
                        <th class="px-3 py-3">Keterangan</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($items as $i => $item)
                        @php
                            $day = \Carbon\Carbon::parse($item['date']);
                            [$label, $badge] = $categoryLabels[$item['category']];
                            $checked = $hasOld ? ! empty(old("items.$i.selected")) : $item['checked'];
                        @endphp
                        <tr class="border-b border-gray-50 {{ $item['category'] === 'observance' ? 'text-gray-400' : '' }}">
                            <td class="px-4 py-2.5">
                                <input type="hidden" name="items[{{ $i }}][date]" value="{{ $item['date'] }}">
                                <input type="checkbox" name="items[{{ $i }}][selected]" value="1" class="holiday-pick accent-indigo-500" @checked($checked)>
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap">
                                <div class="font-semibold text-gray-800">{{ $day->translatedFormat('d M Y') }}</div>
                                <div class="text-[11px] {{ $day->isWeekend() ? 'text-red-400' : 'text-gray-400' }}">{{ $day->translatedFormat('l') }}</div>
                            </td>
                            <td class="px-3 py-2.5 min-w-[260px]">
                                <input type="text" name="items[{{ $i }}][name]" value="{{ old("items.$i.name", $item['name']) }}" maxlength="255"
                                    class="w-full px-2.5 py-1.5 border border-gray-200 rounded-lg text-[12.5px] outline-none focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20">
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap">
                                <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $badge }}">{{ $label }}</span>
                            </td>
                            <td class="px-3 py-2.5 text-[11px]">
                                @if($item['tentative'])
                                    <span class="block font-semibold text-amber-600">Belum pasti</span>
                                @endif
                                @if($item['existing_name'])
                                    <span class="block text-gray-500">Sudah ada: {{ $item['existing_name'] }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="flex items-center justify-between gap-3 px-4 py-3 border-t border-gray-100">
            <p class="text-[11px] text-gray-500">Hanya baris yang dicentang yang disimpan. Tanggal yang sudah ada akan diganti namanya.</p>
            <button type="submit" class="px-4 py-2.5 text-[12px] font-semibold text-white bg-emerald-600 rounded-lg hover:bg-emerald-700 transition-all cursor-pointer whitespace-nowrap">
                <span class="material-symbols-outlined text-[14px] align-text-bottom">save</span> Simpan yang dicentang
            </button>
        </div>
    </form>
</div>
@endsection
