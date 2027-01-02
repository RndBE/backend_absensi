@php
    // Bukti potong yang digenerate sebelum 2027 belum menyimpan rincian ini.
    $calculation = $certificate->monthly_details['calculation'] ?? null;
    $rows = ['Penghasilan bruto' => $certificate->gross_annual];
    if ($calculation) {
        $rows['Biaya jabatan'] = $calculation['biaya_jabatan'];
    }
    $rows['Iuran JHT/JP karyawan'] = $certificate->bpjs_annual;
    $rows['Penghasilan netto'] = $certificate->nett_annual;
    if ($calculation) {
        $rows['PTKP'] = $calculation['ptkp'];
        $rows['PKP'] = $calculation['pkp'];
        $rows['PPh 21 terutang setahun'] = $calculation['tax'];
    }
    $rows['PPh 21 sudah dipotong'] = $certificate->tax_annual;
@endphp
@if($style === 'pdf')
<table>
    <thead><tr><th colspan="2">Perhitungan PPh 21 Setahun</th></tr></thead>
    <tbody>
        @foreach($rows as $label => $amount)
        <tr>
            <td>{{ $label }}</td>
            <td class="right">Rp {{ number_format($amount, 0, ',', '.') }}</td>
        </tr>
        @endforeach
    </tbody>
</table>
@else
@foreach($rows as $label => $amount)
<div class="flex justify-between"><span>{{ $label }}</span><span class="font-semibold text-gray-800">Rp {{ number_format($amount, 0, ',', '.') }}</span></div>
@endforeach
@endif
