@extends('pdf._layout', ['reportTitle' => 'LAPORAN PERUBAHAN EKUITAS'])

@php
    $fmt = fn ($n) => round((float) $n, 2) == 0 ? '–' : ($n < 0 ? '(' . number_format(abs($n), 0, ',', '.') . ')' : number_format($n, 0, ',', '.'));
@endphp

@section('content')
<table class="rpt">
    <tbody>
        <tr>
            <td>Ekuitas awal tahun (31 Desember {{ $year - 1 }})</td>
            <td class="text-right">Rp {{ $fmt($saldoAwal) }}</td>
        </tr>
        @if ($saldoAwalJurnal != 0)
            <tr>
                <td>(+) Saldo awal yang dicatat tahun ini</td>
                <td class="text-right">Rp {{ $fmt($saldoAwalJurnal) }}</td>
            </tr>
        @endif
        <tr>
            <td>(+) Setoran modal</td>
            <td class="text-right">Rp {{ $fmt($setoranModal) }}</td>
        </tr>
        <tr>
            <td>(+) Laba (rugi) bersih periode</td>
            <td class="text-right">Rp {{ $fmt($labaPeriode) }}</td>
        </tr>
        <tr>
            <td>(-) Prive / pengambilan pemilik</td>
            <td class="text-right">Rp {{ $fmt(-$prive) }}</td>
        </tr>
        @if ($mutasiLain != 0)
            <tr>
                <td>(&plusmn;) Mutasi ekuitas lain</td>
                <td class="text-right">Rp {{ $fmt($mutasiLain) }}</td>
            </tr>
        @endif
        <tr class="grand">
            <td>EKUITAS AKHIR</td>
            <td class="text-right">Rp {{ $fmt($totalEkuitas) }}</td>
        </tr>
    </tbody>
</table>

<p style="margin-top: 10px; font-weight: bold;">Komposisi ekuitas akhir</p>
<table class="rpt">
    <tbody>
        @foreach ($komposisi as $k)
            <tr>
                <td>{{ $k['label'] }}</td>
                <td class="text-right">Rp {{ $fmt($k['nilai']) }}</td>
            </tr>
        @endforeach
        <tr class="grand">
            <td>TOTAL</td>
            <td class="text-right">Rp {{ $fmt($totalEkuitas) }}</td>
        </tr>
    </tbody>
</table>
@endsection
