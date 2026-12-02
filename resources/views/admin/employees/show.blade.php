@extends('admin.layouts.app')
@section('title', 'Detail Karyawan — ' . $employee->full_name)

@section('content')
    @php
        $adminPermission = app(\App\Support\AdminPermission::class);
        $canUpdateEmployee = $adminPermission->can($currentAdmin, 'employees.update');
        $canDeleteEmployee = $adminPermission->can($currentAdmin, 'employees.delete');
        // Manager: sembunyikan status kepegawaian.
        $hideStatus = ($currentAdmin?->role ?? '') === 'manager';
    @endphp
    {{-- Header --}}
    <div class="flex items-center justify-between mb-5">
        <a href="{{ route('admin.employees.index') }}"
            class="inline-flex items-center gap-1 text-[13px] font-semibold text-gray-500 hover:text-gray-700 transition-colors">
            <span class="material-symbols-outlined text-[16px]">arrow_back</span> Kembali ke Daftar
        </a>
        <div class="flex gap-2">
            @if($employee->is_active && $employee->email && $canUpdateEmployee)
            <form method="POST" action="{{ route('admin.employees.portal-link.send', $employee->id) }}" class="inline">
                @csrf
                <button data-confirm="Kirim link portal ke {{ $employee->email }}?" data-confirm-text="Kirim" data-confirm-variant="primary"
                    class="inline-flex items-center gap-1.5 px-4 py-2 text-[13px] font-semibold text-white bg-gradient-to-br from-cyan-600 to-cyan-400 rounded-lg shadow-sm hover:-translate-y-0.5 transition-all duration-200 cursor-pointer">
                    <span class="material-symbols-outlined text-[15px]">outgoing_mail</span> Kirim Link Portal
                </button>
            </form>
            @endif
            @if($employee->is_active && $employee->phone && $canUpdateEmployee)
            <form method="POST" action="{{ route('admin.employees.portal-link.whatsapp.send', $employee->id) }}" class="inline">
                @csrf
                <button data-confirm="Kirim link portal via WhatsApp ke {{ $employee->phone }}?" data-confirm-text="Kirim WhatsApp" data-confirm-variant="primary"
                    class="inline-flex items-center gap-1.5 px-4 py-2 text-[13px] font-semibold text-white bg-gradient-to-br from-emerald-600 to-emerald-400 rounded-lg shadow-sm hover:-translate-y-0.5 transition-all duration-200 cursor-pointer">
                    <span class="material-symbols-outlined text-[15px]">chat</span> Kirim WhatsApp
                </button>
            </form>
            @endif
            @if($employee->is_active && $canDeleteEmployee)
            <a href="{{ route('admin.employees.resign', $employee->id) }}"
                class="inline-flex items-center gap-1.5 px-4 py-2 text-[13px] font-semibold text-white bg-gradient-to-br from-red-600 to-red-400 rounded-lg shadow-sm hover:-translate-y-0.5 transition-all duration-200">
                <span class="material-symbols-outlined text-[15px]">person_remove</span> Proses Resign
            </a>
            @endif
            @if($canUpdateEmployee)
            <a href="{{ route('admin.employees.edit', $employee->id) }}"
                class="inline-flex items-center gap-1.5 px-4 py-2 text-[13px] font-semibold text-white bg-gradient-to-br from-indigo-600 to-indigo-400 rounded-lg shadow-sm hover:-translate-y-0.5 transition-all duration-200">
                <span class="material-symbols-outlined text-[15px]">edit</span> Edit Data
            </a>
            @endif
        </div>
    </div>

    {{-- Profile Card --}}
    <div class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden mb-5">
        <div class="h-24 bg-gradient-to-br from-indigo-500 via-indigo-400 to-cyan-400 relative">
            <div
                class="absolute inset-0 bg-[url('data:image/svg+xml,%3csvg%20width=%2260%22%20height=%2260%22%20viewBox=%220%200%2060%2060%22%20xmlns=%22http://www.w3.org/2000/svg%22%3e%3cg%20fill=%22none%22%20fill-rule=%22evenodd%22%3e%3cg%20fill=%22%23fff%22%20fill-opacity=%220.06%22%3e%3cpath%20d=%22M36%2034v-4h-2v4h-4v2h4v4h2v-4h4v-2h-4zm0-30V0h-2v4h-4v2h4v4h2V6h4V4h-4zM6%2034v-4H4v4H0v2h4v4h2v-4h4v-2H6zM6%204V0H4v4H0v2h4v4h2V6h4V4H6z%22/%3e%3c/g%3e%3c/g%3e%3c/svg%3e')] opacity-50">
            </div>
        </div>
        <div class="px-6 pb-6 -mt-10 relative">
            <div class="flex items-end gap-5 py-3 items-center">
                {{-- Avatar --}}
                <div class="w-20 h-20 rounded-full border-4 border-white shadow-md overflow-hidden bg-white shrink-0">
                    @if($employee->photo)
                        <img src="{{ asset('storage/' . $employee->photo) }}" alt="{{ $employee->full_name }}"
                            class="w-full h-full object-cover">
                    @else
                        <div
                            class="w-full h-full bg-gradient-to-br from-indigo-400 to-cyan-400 flex items-center justify-center text-white text-2xl font-bold">
                            {{ substr($employee->full_name, 0, 1) }}</div>
                    @endif
                </div>
                @if($employee->signature)
                <div class="shrink-0 ml-1">
                    <div class="text-[10px] font-bold text-gray-400 uppercase text-center mb-1">Tanda Tangan</div>
                    <div class="w-24 h-12 rounded-lg border border-gray-200 bg-white overflow-hidden flex items-center justify-center">
                        <img src="{{ asset('storage/' . $employee->signature) }}" alt="Signature" class="max-w-full max-h-full object-contain">
                    </div>
                </div>
                @endif
                {{-- Name & Role --}}
                <div class="pb-1 flex-1 min-w-0">
                    <h2 class="text-[18px] font-bold text-gray-900 truncate">{{ $employee->full_name }}</h2>
                    <div class="flex items-center gap-2 mt-0.5 flex-wrap">
                        <span class="text-[13px] text-gray-500">{{ $employee->position ?? '-' }}</span>
                        <span class="text-gray-300">·</span>
                        <span class="text-[13px] text-gray-500">{{ $employee->department?->name ?? '-' }}</span>
                        <span class="text-gray-300">·</span>
                        @php
                            $roleBg = match ($employee->role) {
                                'superadmin' => 'bg-red-100 text-red-700',
                                'admin' => 'bg-purple-100 text-purple-700',
                                'manager' => 'bg-blue-100 text-blue-700',
                                default => 'bg-gray-100 text-gray-600',
                            };
                        @endphp
                        <span
                            class="inline-flex items-center px-2 py-0.5 rounded-full text-[10.5px] font-bold uppercase tracking-wider {{ $roleBg }}">{{ $employee->role }}</span>
                    </div>
                </div>
                {{-- Status Badge --}}
                <div class="pb-1">
                    @if($employee->is_active)
                        <span
                            class="inline-flex items-center gap-1 px-3 py-1 rounded-full text-[11.5px] font-bold bg-emerald-100 text-emerald-700"><span
                                class="w-2 h-2 rounded-full bg-emerald-500"></span> Aktif</span>
                    @else
                        <span
                            class="inline-flex items-center gap-1 px-3 py-1 rounded-full text-[11.5px] font-bold bg-red-100 text-red-700"><span
                                class="w-2 h-2 rounded-full bg-red-500"></span> Nonaktif</span>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
        {{-- Left Column --}}
        <div class="lg:col-span-2 space-y-5">
            {{-- Employment Info --}}
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm">
                <div class="px-5 py-3.5 border-b border-gray-100">
                    <h3 class="text-[14px] font-bold text-gray-800 flex items-center gap-1.5"><span
                            class="material-symbols-outlined text-[16px] text-indigo-500">business_center</span> Informasi
                        Kepegawaian</h3>
                </div>
                <div class="p-5 grid grid-cols-2 md:grid-cols-3 gap-x-6 gap-y-4">
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Kode</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->employee_code }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Email</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->email }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">No. HP</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->phone ?? '-' }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Departemen
                        </div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->department?->name ?? '-' }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Posisi /
                            Jabatan</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->position ?? '-' }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Level</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->job_level ?? '-' }}</div>
                    </div>
                    @unless($hideStatus)
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Status
                            Kepegawaian</div>
                        @php
                            $statusBg = match ($employee->employment_status) {
                                'permanent' => 'bg-emerald-100 text-emerald-800',
                                'contract' => 'bg-blue-100 text-blue-800',
                                'intern' => 'bg-gray-100 text-gray-600',
                                'outsourcing' => 'bg-cyan-100 text-cyan-800',
                                default => 'bg-amber-100 text-amber-800',
                            };
                            $statusLabel = match ($employee->employment_status) {
                                'permanent' => 'Tetap',
                                'contract' => 'Kontrak',
                                'intern' => 'Magang',
                                'outsourcing' => 'Outsourcing',
                                default => 'Probation',
                            };
                        @endphp
                        <span
                            class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11.5px] font-semibold {{ $statusBg }}">{{ $statusLabel }}</span>
                    </div>
                    @endunless
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Jadwal Kerja
                        </div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->workSchedule?->name ?? '-' }}
                        </div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Atasan /
                            Manager</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->manager?->full_name ?? '-' }}
                        </div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Tanggal
                            Bergabung</div>
                        <div class="text-[13.5px] font-medium text-gray-800">
                            {{ $employee->join_date?->format('d M Y') ?? '-' }}</div>
                    </div>
                    @if(in_array($employee->employment_status, ['contract', 'intern', 'probation', 'outsourcing']))
                        <div>
                            <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Kontrak Mulai
                            </div>
                            <div class="text-[13.5px] font-medium text-gray-800">
                                {{ $employee->contract_start_date?->format('d M Y') ?? '-' }}</div>
                        </div>
                        <div>
                            <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Kontrak
                                Berakhir</div>
                            <div class="text-[13.5px] font-medium text-gray-800">
                                {{ $employee->contract_end_date?->format('d M Y') ?? '-' }}</div>
                        </div>
                    @endif
                </div>
            </div>

            @if($employee->employment_status === 'intern')
            {{-- Internship Info Card --}}
            <div class="bg-white rounded-xl border border-orange-200 shadow-sm">
                <div class="px-5 py-3.5 border-b border-orange-100 bg-orange-50 rounded-t-xl">
                    <h3 class="text-[14px] font-bold text-orange-800 flex items-center gap-1.5">
                        <span class="material-symbols-outlined text-[16px] text-orange-600">school</span> Informasi Magang
                    </h3>
                </div>
                <div class="p-5 grid grid-cols-2 md:grid-cols-3 gap-x-6 gap-y-4">
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Institusi / Universitas</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->internship_institution ?? '-' }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Pembimbing Institusi</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->internship_supervisor ?? '-' }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Pembimbing Lapangan / Kantor</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->internship_field_supervisor ?? '-' }}</div>
                    </div>
                    @if($employee->internship_notes)
                    <div class="md:col-span-3">
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Catatan Magang</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->internship_notes }}</div>
                    </div>
                    @endif
                </div>
            </div>
            @endif

            {{-- Personal Info --}}
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm">
                <div class="px-5 py-3.5 border-b border-gray-100">
                    <h3 class="text-[14px] font-bold text-gray-800 flex items-center gap-1.5"><span
                            class="material-symbols-outlined text-[16px] text-indigo-500">person</span> Informasi Personal
                    </h3>
                </div>
                <div class="p-5 grid grid-cols-2 md:grid-cols-3 gap-x-6 gap-y-4">
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">NIK KTP</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->nik ?? '-' }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Jenis Kelamin
                        </div>
                        <div class="text-[13.5px] font-medium text-gray-800">
                            {{ $employee->gender === 'male' ? 'Laki-laki' : ($employee->gender === 'female' ? 'Perempuan' : '-') }}
                        </div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Tempat, Tanggal
                            Lahir</div>
                        <div class="text-[13.5px] font-medium text-gray-800">
                            {{ $employee->birth_place ?? '-' }}{{ $employee->birth_date ? ', ' . $employee->birth_date->format('d M Y') : '' }}
                        </div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Agama</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->religion ?? '-' }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Status
                            Perkawinan</div>
                        @php
                            $maritalLabel = match ($employee->marital_status) {
                                'single' => 'Belum Menikah',
                                'married' => 'Menikah',
                                'divorced' => 'Cerai',
                                'widowed' => 'Cerai Mati',
                                default => '-',
                            };
                        @endphp
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $maritalLabel }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Gol. Darah
                        </div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->blood_type ?? '-' }}</div>
                    </div>
                    <div class="col-span-2 md:col-span-3">
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Alamat KTP
                        </div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->ktp_address ?? '-' }}</div>
                    </div>
                    <div class="col-span-2 md:col-span-3">
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Alamat Domisili
                        </div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->residential_address ?? '-' }}
                        </div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Kode Pos</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->postal_code ?? '-' }}</div>
                    </div>
                </div>
            </div>

            {{-- Approval Chain --}}
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm">
                <div class="px-5 py-3.5 border-b border-gray-100">
                    <h3 class="text-[14px] font-bold text-gray-800 flex items-center gap-1.5"><span
                            class="material-symbols-outlined text-[16px] text-indigo-500">approval</span> Approval Chain
                    </h3>
                </div>
                <div class="p-5 space-y-4">
                    @foreach(['leave_annual' => 'Cuti', 'leave' => 'Izin', 'overtime' => 'Lembur', 'attendance' => 'Presensi', 'budget' => 'Anggaran', 'travel_report' => 'LHP'] as $type => $label)
                        <div>
                            <div class="text-[12px] font-bold text-gray-500 uppercase tracking-wider mb-2">{{ $label }}</div>
                            @php $chain = $approvalChains[$type] ?? collect(); @endphp
                            @if($chain->count())
                                <div class="flex items-center gap-2 flex-wrap">
                                    <span
                                        class="inline-flex items-center px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-gray-100 text-gray-600">
                                        <span class="material-symbols-outlined text-[12px] mr-1">person</span>
                                        {{ $employee->full_name }}
                                    </span>
                                    @foreach($chain->sortBy('step_order') as $step)
                                        <span class="text-gray-300">→</span>
                                        <span
                                            class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-indigo-50 text-indigo-600 border border-indigo-100">
                                            <span
                                                class="w-5 h-5 rounded-full bg-indigo-500 text-white flex items-center justify-center text-[9px] font-bold">{{ $step->step_order }}</span>
                                            {{ $step->approver?->full_name ?? '?' }}
                                        </span>
                                    @endforeach
                                    <span class="text-gray-300">→</span>
                                    <span
                                        class="inline-flex items-center px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-emerald-50 text-emerald-600 border border-emerald-100">✓
                                        Approved</span>
                                </div>
                            @else
                                <span
                                    class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-medium bg-amber-50 text-amber-600 border border-amber-200">
                                    <span class="material-symbols-outlined text-[12px]">warning</span> Belum diatur
                                </span>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>

        </div>

        {{-- Right Column --}}
        <div class="space-y-5">
            {{-- BPJS & NPWP --}}
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm">
                <div class="px-5 py-3.5 border-b border-gray-100">
                    <h3 class="text-[14px] font-bold text-gray-800 flex items-center gap-1.5"><span
                            class="material-symbols-outlined text-[16px] text-indigo-500">shield</span> BPJS & NPWP</h3>
                </div>
                <div class="p-5 space-y-3.5">
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">PTKP</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->ptkp ?? '-' }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">NPWP 15 Digit
                        </div>
                        <div class="text-[13.5px] font-medium text-gray-800 font-mono">{{ $employee->npwp_15 ?? '-' }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">NITKU / NPWP 16
                            Digit</div>
                        <div class="text-[13.5px] font-medium text-gray-800 font-mono">{{ $employee->npwp_16 ?? '-' }}</div>
                    </div>
                    <hr class="border-gray-100">
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">BPJS
                            Ketenagakerjaan</div>
                        <div class="text-[13.5px] font-medium text-gray-800 font-mono">{{ $employee->bpjs_tk ?? '-' }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">BPJS Kesehatan
                        </div>
                        <div class="text-[13.5px] font-medium text-gray-800 font-mono">
                            {{ $employee->bpjs_kesehatan ?? '-' }}</div>
                    </div>
                </div>
            </div>

            {{-- Bank Account --}}
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm">
                <div class="px-5 py-3.5 border-b border-gray-100">
                    <h3 class="text-[14px] font-bold text-gray-800 flex items-center gap-1.5"><span
                            class="material-symbols-outlined text-[16px] text-indigo-500">account_balance</span> Rekening
                        Bank</h3>
                </div>
                <div class="p-5 space-y-3.5">
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">Nama Bank</div>
                        <div class="text-[13.5px] font-medium text-gray-800">{{ $employee->bank_name ?? '-' }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-0.5">No. Rekening
                        </div>
                        <div class="text-[13.5px] font-medium text-gray-800 font-mono">{{ $employee->bank_account ?? '-' }}
                        </div>
                    </div>
                </div>
            </div>

            {{-- Quick Stats --}}
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm">
                <div class="px-5 py-3.5 border-b border-gray-100">
                    <h3 class="text-[14px] font-bold text-gray-800 flex items-center gap-1.5"><span
                            class="material-symbols-outlined text-[16px] text-indigo-500">timeline</span> Ringkasan</h3>
                </div>
                <div class="p-5 space-y-3">
                    <div class="flex items-center justify-between">
                        <span class="text-[12.5px] text-gray-500">Lama Bekerja</span>
                        <span class="text-[13px] font-semibold text-gray-800">
                            @if($employee->join_date)
                                @php
                                    $diff = $employee->join_date->diff(now());
                                    $parts = [];
                                    if ($diff->y > 0)
                                        $parts[] = $diff->y . ' tahun';
                                    if ($diff->m > 0)
                                        $parts[] = $diff->m . ' bulan';
                                    if (empty($parts))
                                        $parts[] = $diff->d . ' hari';
                                @endphp
                                {{ implode(' ', $parts) }}
                            @else
                                -
                            @endif
                        </span>
                    </div>
                    @if(in_array($employee->employment_status, ['contract', 'intern', 'probation', 'outsourcing']) && $employee->contract_end_date)
                        <div class="flex items-center justify-between">
                            <span class="text-[12.5px] text-gray-500">Sisa Kontrak</span>
                            @php
                                $remaining = now()->diff($employee->contract_end_date);
                                $isExpired = now()->gt($employee->contract_end_date);
                            @endphp
                            <span class="text-[13px] font-semibold {{ $isExpired ? 'text-red-600' : 'text-emerald-600' }}">
                                @if($isExpired)
                                    Sudah habis
                                @else
                                    @php
                                        $rParts = [];
                                        if ($remaining->y > 0)
                                            $rParts[] = $remaining->y . ' thn';
                                        if ($remaining->m > 0)
                                            $rParts[] = $remaining->m . ' bln';
                                        if ($remaining->d > 0)
                                            $rParts[] = $remaining->d . ' hr';
                                    @endphp
                                    {{ implode(' ', $rParts) }}
                                @endif
                            </span>
                        </div>
                    @endif
                </div>
            </div>

            {{-- Aset dari Inventory --}}
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm">
                <div class="px-5 py-3.5 border-b border-gray-100 flex items-center justify-between gap-2">
                    <h3 class="text-[14px] font-bold text-gray-800 flex items-center gap-1.5 min-w-0"><span
                            class="material-symbols-outlined text-[16px] text-indigo-500 shrink-0">inventory_2</span>
                        <span class="truncate">Aset Dipegang</span>
                    </h3>
                    @php
                        $assetTotal = count($inventoryAssets['loans']) + count($inventoryAssets['pic']);
                    @endphp
                    @if($inventoryAssets['status'] === 'ok' && $assetTotal)
                        <span
                            class="shrink-0 inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold bg-indigo-50 text-indigo-600 border border-indigo-100">{{ $assetTotal }}
                            aset</span>
                    @endif
                </div>
                <div class="p-5">
                    @if($inventoryAssets['status'] === 'ok')
                        @php
                            // Dipisah karena kewajibannya beda: peminjaman wajib dikembalikan,
                            // PIC itu penugasan tetap. Digabung bikin HR salah baca saat resign.
                            $assetGroups = array_filter([
                                'Dipinjam' => $inventoryAssets['loans'],
                                'Tanggung Jawab (PIC)' => $inventoryAssets['pic'],
                            ]);

                            // Tinggi daftar dibatasi supaya kartu tidak menjulur jauh ke bawah saat
                            // aset banyak. Tidak pakai ambang jumlah: browser sendiri baru memunculkan
                            // scrollbar kalau isinya melebihi batas, jadi daftar pendek tetap tampil
                            // penuh tanpa perlu dihitung — dan tetap benar walau nama barang panjang
                            // membungkus jadi dua baris. Sekitar 3 aset muat sebelum mulai digulir.
                            // Semua item tetap ada di DOM; jumlah total terbaca dari badge di header.
                        @endphp
                        @if($assetTotal)
                            <div class="max-h-[380px] overflow-y-auto card-scroll">
                                @foreach($assetGroups as $groupLabel => $groupAssets)
                                    <div class="{{ !$loop->first ? 'mt-4 pt-4 border-t border-gray-200' : '' }}">
                                        <div
                                            class="text-[11px] font-semibold text-gray-400 uppercase tracking-wider mb-2">
                                            {{ $groupLabel }} ({{ count($groupAssets) }})</div>
                                        @foreach($groupAssets as $aset)
                                            <div
                                                class="py-3 {{ $loop->first ? 'pt-0' : '' }} {{ !$loop->last ? 'border-b border-gray-100' : 'pb-0' }}">
                                                <div
                                                    class="text-[13px] font-semibold text-gray-800 leading-snug break-words">
                                                    {{ data_get($aset, 'nama_barang') ?: '-' }}</div>
                                                <div class="text-[11px] font-mono text-gray-500 mt-1 break-all">
                                                    {{ data_get($aset, 'nomor_aset') ?: '-' }}</div>
                                                <div class="mt-1.5 text-[11.5px] text-gray-500 leading-relaxed">
                                                    <span
                                                        class="font-medium text-gray-700">{{ data_get($aset, 'kondisi') ?: '-' }}</span>
                                                    · {{ data_get($aset, 'ruangan') ?: 'Tanpa ruangan' }}
                                                    · Jumlah {{ data_get($aset, 'jumlah') ?: 1 }}
                                                    @if(data_get($aset, 'serial_number'))
                                                        <br><span
                                                            class="font-mono">SN {{ data_get($aset, 'serial_number') }}</span>
                                                    @endif
                                                </div>
                                                {{-- Baris PIC tidak punya peminjaman; jangan cetak "- · 0 hari sejak -" --}}
                                                @if(data_get($aset, 'peminjaman.kode'))
                                                    <div class="mt-1 text-[11px] text-gray-400 leading-relaxed">
                                                        <span
                                                            class="font-mono">{{ data_get($aset, 'peminjaman.kode') }}</span>
                                                        · {{ data_get($aset, 'peminjaman.lama_dipinjam_hari') ?: 0 }} hari
                                                        <br>sejak {{ data_get($aset, 'peminjaman.tgl_pinjam') ?: '-' }}
                                                        @if(data_get($aset, 'peminjaman.keperluan'))
                                                            · {{ data_get($aset, 'peminjaman.keperluan') }}
                                                        @endif
                                                    </div>
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <div class="text-[13px] text-gray-500">Tidak ada aset yang sedang dipegang.</div>
                        @endif
                    @else
                        @php
                            $inventoryTone = $inventoryAssets['status'] === 'unavailable'
                                ? 'bg-red-50 text-red-700 border-red-200'
                                : 'bg-amber-50 text-amber-700 border-amber-200';
                        @endphp
                        <div
                            class="flex items-start gap-1.5 px-3 py-2 rounded-lg border text-[12px] font-medium leading-snug {{ $inventoryTone }}">
                            <span class="material-symbols-outlined text-[15px] shrink-0">info</span>
                            <span>{{ $inventoryAssets['message'] }}</span>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
