@extends('admin.layouts.app')
@section('title', 'Acara Kantor')

@section('content')
<div class="grid grid-cols-1 md:grid-cols-3 gap-5">
    {{-- Kiri: form tambah --}}
    <div class="md:col-span-1">
        <div class="md:sticky md:top-5 bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
            <div class="px-5 py-4 border-b border-gray-100">
                <h3 class="flex items-center gap-2 text-[14px] font-black text-gray-900">
                    <span class="w-7 h-7 rounded-lg bg-blue-100 text-blue-700 flex items-center justify-center">
                        <span class="material-symbols-outlined text-[16px]">event</span>
                    </span>
                    Tambah Acara
                </h3>
                <p class="mt-1.5 text-[11px] text-gray-500">Tampil di Kalender seluruh karyawan, di app dan portal. Karyawan tidak menerima notifikasi.</p>
            </div>
            <form action="{{ route('admin.company.events.store') }}" method="POST" class="p-5 flex flex-col gap-4">
                @csrf
                @include('admin.company-events._fields', ['event' => null])
                <button type="submit" class="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 text-[13px] font-bold text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition cursor-pointer">
                    <span class="material-symbols-outlined text-[17px]">add</span>
                    Tambahkan
                </button>
            </form>
        </div>
    </div>

    {{-- Kanan: daftar --}}
    <div class="md:col-span-2">
        <div class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
            <div class="px-5 py-3.5 border-b border-gray-100 flex flex-wrap items-center justify-between gap-3">
                <div class="inline-flex rounded-lg bg-gray-100 p-1 text-[12px] font-bold">
                    @foreach([[false, 'Akan datang', []], [true, 'Sudah lewat', ['tampil' => 'lewat']]] as [$past, $text, $query])
                        <a href="{{ route('admin.company.events.index', $query) }}" @if($showPast === $past) aria-current="page" @endif
                           class="px-3 py-1.5 rounded-md transition {{ $showPast === $past ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500 hover:text-gray-800' }}">{{ $text }}</a>
                    @endforeach
                </div>
                <span class="text-[11px] font-semibold text-gray-400">{{ $events->total() }} acara</span>
            </div>
            <div class="divide-y divide-gray-100">
                @forelse($events as $event)
                    @php
                        // Acara berulang di tab "Akan datang" ditandai dengan tanggal ulangan berikutnya.
                        $upcoming = ! $showPast && $event->isRepeating() ? ($next[$event->id] ?? null) : null;
                        $badgeDate = $upcoming ?? $event->start_date;
                    @endphp
                    <div class="p-5">
                        <div class="flex items-start gap-3.5">
                            <div class="w-12 shrink-0 rounded-lg border py-1.5 text-center {{ $showPast ? 'border-gray-200 bg-gray-50 text-gray-500' : 'border-blue-200 bg-blue-50 text-blue-700' }}">
                                <div class="text-[17px] font-black leading-none">{{ $badgeDate->format('j') }}</div>
                                <div class="mt-1 text-[10px] font-bold uppercase leading-none">{{ $badgeDate->copy()->locale('id')->translatedFormat('M') }}</div>
                            </div>
                            <div class="min-w-0 flex-1">
                                <h4 class="text-[14px] font-black text-gray-900 break-words">{{ $event->title }}</h4>
                                <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-[12px] text-gray-500">
                                    @if($event->isRepeating())
                                        <span class="inline-flex items-center gap-1 font-semibold text-indigo-600">
                                            <span class="material-symbols-outlined text-[14px]">repeat</span>
                                            {{ $event->repeatLabel() }}
                                        </span>
                                        @if($upcoming)
                                            <span>Berikutnya {{ $upcoming->copy()->locale('id')->translatedFormat('l, j F Y') }}</span>
                                        @endif
                                    @else
                                        <span>
                                            {{ $event->isMultiDay()
                                                ? \App\Support\CompanyCalendar::rangeLabel($event->start_date, $event->end_date)
                                                : $event->start_date->copy()->locale('id')->translatedFormat('l, j F Y') }}
                                        </span>
                                    @endif
                                    <span class="inline-flex items-center gap-1">
                                        <span class="material-symbols-outlined text-[14px]">schedule</span>
                                        @if($event->isMultiDay() && $event->start_time && $event->end_time)
                                            {{ \App\Models\CompanyEvent::shortTime($event->start_time) }} (hari pertama) - {{ \App\Models\CompanyEvent::shortTime($event->end_time) }} (hari terakhir)
                                        @else
                                            {{ $event->timeLabelOn($event->start_date) }}
                                        @endif
                                    </span>
                                    @if($event->location)
                                        <span class="inline-flex items-center gap-1 min-w-0 break-words">
                                            <span class="material-symbols-outlined text-[14px] shrink-0">location_on</span>
                                            {{ $event->location }}
                                        </span>
                                    @endif
                                </div>
                                @if($event->description)
                                    <p class="mt-2 text-[12px] text-gray-600 leading-relaxed whitespace-pre-line break-words">{{ Str::limit($event->description, 200) }}</p>
                                @endif
                                @if($event->creator)
                                    <p class="mt-2 text-[11px] text-gray-400">Ditambahkan oleh {{ $event->creator->full_name }}</p>
                                @endif
                            </div>
                            <div class="flex items-center gap-1 shrink-0">
                                <button type="button" data-edit-toggle="{{ $event->id }}" title="Ubah" aria-label="Ubah {{ $event->title }}"
                                        class="inline-flex items-center justify-center w-8 h-8 rounded-lg text-indigo-600 hover:bg-indigo-50 transition cursor-pointer">
                                    <span class="material-symbols-outlined text-[18px]">edit</span>
                                </button>
                                <form action="{{ route('admin.company.events.destroy', $event) }}" method="POST">
                                    @csrf @method('DELETE')
                                    <button type="submit" title="Hapus" aria-label="Hapus {{ $event->title }}"
                                            data-confirm="Hapus acara &quot;{{ $event->title }}&quot;? Acara ini hilang dari kalender semua karyawan dan tidak bisa dikembalikan."
                                            data-confirm-text="Hapus"
                                            data-confirm-variant="danger"
                                            class="inline-flex items-center justify-center w-8 h-8 rounded-lg text-red-600 hover:bg-red-50 transition cursor-pointer">
                                        <span class="material-symbols-outlined text-[18px]">delete</span>
                                    </button>
                                </form>
                            </div>
                        </div>

                        <div id="edit-{{ $event->id }}" data-edit-modal @if((string) old('event_id') === (string) $event->id) data-open-on-load @endif
                             class="hidden fixed inset-0 z-[90] items-center justify-center p-4"
                             role="dialog" aria-modal="true" aria-labelledby="edit-judul-{{ $event->id }}">
                            <div class="absolute inset-0 bg-gray-900/50" data-modal-close></div>
                            <div class="relative w-full max-w-lg max-h-[90vh] bg-white rounded-xl shadow-2xl flex flex-col overflow-hidden">
                                <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between gap-3 shrink-0">
                                    <h3 id="edit-judul-{{ $event->id }}" class="text-[14px] font-black text-gray-900">Ubah Acara</h3>
                                    <button type="button" data-modal-close title="Tutup" aria-label="Tutup"
                                            class="inline-flex items-center justify-center w-8 h-8 rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 transition cursor-pointer">
                                        <span class="material-symbols-outlined text-[18px]">close</span>
                                    </button>
                                </div>
                                <form action="{{ route('admin.company.events.update', $event) }}" method="POST" class="flex flex-col min-h-0 flex-1">
                                    @csrf @method('PUT')
                                    <div class="min-h-0 flex-1 overflow-y-auto p-5 flex flex-col gap-4">
                                        @if((string) old('event_id') === (string) $event->id && $errors->any())
                                            <div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 text-[12px] text-red-700">
                                                @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
                                            </div>
                                        @endif
                                        @include('admin.company-events._fields', ['event' => $event])
                                    </div>
                                    <div class="shrink-0 px-5 py-3.5 border-t border-gray-100 bg-gray-50 flex items-center gap-2">
                                        <button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 text-[12px] font-bold text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition cursor-pointer">
                                            <span class="material-symbols-outlined text-[16px]">save</span> Simpan
                                        </button>
                                        <button type="button" data-modal-close class="px-4 py-2 text-[12px] font-bold text-gray-600 bg-white border border-gray-300 rounded-lg hover:bg-gray-100 transition cursor-pointer">Batal</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="p-10 text-center text-[13px] text-gray-400">
                        {{ $showPast ? 'Belum ada acara yang sudah lewat.' : 'Belum ada acara yang akan datang.' }}
                    </div>
                @endforelse
            </div>
        </div>
        <div class="mt-4">{{ $events->links() }}</div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        function tampilkan(modal, buka) {
            modal.classList.toggle('hidden', ! buka);
            modal.classList.toggle('flex', buka);
            document.body.classList.toggle('overflow-hidden', buka);
        }

        document.querySelectorAll('[data-edit-toggle]').forEach(function (tombol) {
            tombol.addEventListener('click', function () {
                tampilkan(document.getElementById('edit-' + tombol.dataset.editToggle), true);
            });
        });
        document.querySelectorAll('[data-modal-close]').forEach(function (pemicu) {
            pemicu.addEventListener('click', function () {
                tampilkan(pemicu.closest('[data-edit-modal]'), false);
            });
        });
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            document.querySelectorAll('[data-edit-modal].flex').forEach(function (modal) { tampilkan(modal, false); });
        });

        // Perubahan yang ditolak validasi: form ubahnya dibuka lagi dengan isian terakhir.
        var ditolak = document.querySelector('[data-open-on-load]');
        if (ditolak) tampilkan(ditolak, true);
    })();
</script>
@endpush
