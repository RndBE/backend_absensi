{{--
    Isian acara, dipakai form tambah dan form ubah. `$event` null = tambah.
    Isian lama (old) hanya dipakai form yang baru saja ditolak validasi: keduanya ada di satu
    halaman, jadi tanpa pembeda itu isian form tambah akan ikut muncul di semua form ubah.
    Form tambah berada di kolom sempit, jadi tanggal dan jamnya ditumpuk sampai layar cukup lebar.
--}}
@php
    $retry = $errors->any() && (string) old('event_id') === (string) $event?->id;
    $value = fn (string $field, ?string $saved) => $retry ? old($field) : $saved;
    $input = 'w-full px-3 py-2.5 border border-gray-300 rounded-lg text-[13px] outline-none focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20';
    $label = 'block text-[11px] font-bold text-gray-600 mb-1.5';
    $multiDay = $event?->isMultiDay();
@endphp
<input type="hidden" name="event_id" value="{{ $event?->id }}">
<div>
    <label class="{{ $label }}">Judul</label>
    <input type="text" name="title" value="{{ $value('title', $event?->title) }}" maxlength="150" required class="{{ $input }}" placeholder="Rapat Kerja Tahunan">
</div>
<div class="grid gap-3 items-end {{ $event ? 'grid-cols-2' : 'grid-cols-2 md:grid-cols-1 2xl:grid-cols-2' }}">
    <div>
        <label class="{{ $label }}">Tanggal mulai</label>
        <input type="date" name="start_date" value="{{ $value('start_date', $event?->start_date->toDateString()) }}" required class="{{ $input }} [color-scheme:light]">
    </div>
    <div>
        <label class="{{ $label }}">Tanggal selesai <span class="font-semibold text-gray-400">opsional</span></label>
        <input type="date" name="end_date" value="{{ $value('end_date', $multiDay ? $event->end_date->toDateString() : null) }}" class="{{ $input }} [color-scheme:light]">
    </div>
    <div>
        <label class="{{ $label }}">Jam mulai <span class="font-semibold text-gray-400">opsional</span></label>
        <input type="time" name="start_time" value="{{ $value('start_time', \App\Models\CompanyEvent::shortTime($event?->start_time)) }}" class="{{ $input }} [color-scheme:light]">
    </div>
    <div>
        <label class="{{ $label }}">Jam selesai <span class="font-semibold text-gray-400">opsional</span></label>
        <input type="time" name="end_time" value="{{ $value('end_time', \App\Models\CompanyEvent::shortTime($event?->end_time)) }}" class="{{ $input }} [color-scheme:light]">
    </div>
</div>
<p class="text-[11px] text-gray-400">Tanpa tanggal selesai = acara satu hari. Tanpa jam = sepanjang hari. Untuk acara beberapa hari, jam mulai berlaku di hari pertama dan jam selesai di hari terakhir.</p>
<div class="grid gap-3 items-end {{ $event ? 'grid-cols-2' : 'grid-cols-2 md:grid-cols-1 2xl:grid-cols-2' }}">
    <div>
        <label class="{{ $label }}">Ulangi</label>
        @php($repeat = $value('repeat', $event?->repeat))
        <select name="repeat" class="{{ $input }} bg-white">
            <option value="">Tidak diulang</option>
            @foreach(\App\Models\CompanyEvent::REPEATS as $key => $text)
                <option value="{{ $key }}" @selected($repeat === $key)>{{ $text }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="{{ $label }}">Ulangi sampai <span class="font-semibold text-gray-400">opsional</span></label>
        <input type="date" name="repeat_until" value="{{ $value('repeat_until', $event?->repeat_until?->toDateString()) }}" class="{{ $input }} [color-scheme:light]">
    </div>
</div>
<p class="text-[11px] text-gray-400">Diulang mengikuti tanggal mulai: setiap minggu di hari yang sama, setiap bulan di tanggal yang sama, setiap tahun di tanggal dan bulan yang sama. Kosongkan "Ulangi sampai" bila terus berulang. Ulangan mingguan dan bulanan yang jatuh di hari libur dilewati.</p>
<div>
    <label class="{{ $label }}">Lokasi <span class="font-semibold text-gray-400">opsional</span></label>
    <input type="text" name="location" value="{{ $value('location', $event?->location) }}" maxlength="200" class="{{ $input }}" placeholder="Aula lantai 2">
</div>
<div>
    <label class="{{ $label }}">Keterangan <span class="font-semibold text-gray-400">opsional</span></label>
    <textarea name="description" rows="3" maxlength="2000" class="{{ $input }} resize-none" placeholder="Hal yang perlu dibawa atau disiapkan">{{ $value('description', $event?->description) }}</textarea>
</div>
