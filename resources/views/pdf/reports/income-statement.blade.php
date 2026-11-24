@extends('pdf._layout', ['reportTitle' => 'LAPORAN LABA RUGI'])

@php
    // `nilai` bertanda dari IncomeStatementService. Beban dicetak sebagai pengurang
    // (dalam kurung) — baris dan totalnya bertanda sama.
    $fmt = fn ($n) => round((float) $n, 2) == 0 ? '–'
        : ($n < 0 ? '(' . number_format(abs($n), 0, ',', '.') . ')' : number_format($n, 0, ',', '.'));
@endphp

@section('content')
<table class="rpt">
    <tbody>
        <tr class="section"><td colspan="2">I. PENDAPATAN USAHA</td></tr>
        @foreach ($pendapatan as $row)
            <tr>
                <td class="indent">{{ $row->code }} — {{ $row->name }}</td>
                <td class="text-right">{{ $fmt($row->nilai) }}</td>
            </tr>
        @endforeach
        <tr class="subtotal">
            <td>Total Pendapatan Usaha</td>
            <td class="text-right">Rp {{ $fmt($totalPendapatan) }}</td>
        </tr>

        <tr class="section"><td colspan="2">II. BEBAN POKOK PENDAPATAN (HPP)</td></tr>
        @foreach ($hpp as $row)
            <tr>
                <td class="indent">{{ $row->code }} — {{ $row->name }}</td>
                <td class="text-right">{{ $fmt(-$row->nilai) }}</td>
            </tr>
        @endforeach
        <tr class="subtotal">
            <td>Total HPP</td>
            <td class="text-right">Rp {{ $fmt(-$totalHpp) }}</td>
        </tr>

        <tr class="subtotal" style="background: #ECFDF5;">
            <td>III. LABA KOTOR</td>
            <td class="text-right">Rp {{ $fmt($labaKotor) }}</td>
        </tr>

        <tr class="section"><td colspan="2">IV. BEBAN OPERASIONAL</td></tr>
        @foreach ($bebanOp as $row)
            <tr>
                <td class="indent">{{ $row->code }} — {{ $row->name }}</td>
                <td class="text-right">{{ $fmt(-$row->nilai) }}</td>
            </tr>
        @endforeach
        <tr class="subtotal">
            <td>Total Beban Operasional</td>
            <td class="text-right">Rp {{ $fmt(-$totalBebanOp) }}</td>
        </tr>

        <tr class="subtotal" style="background: #ECFDF5;">
            <td>V. LABA (RUGI) USAHA</td>
            <td class="text-right">Rp {{ $fmt($labaUsaha) }}</td>
        </tr>

        <tr class="section"><td colspan="2">VI. PENDAPATAN &amp; BEBAN LAIN-LAIN</td></tr>
        @foreach ($pendapatanLain as $row)
            <tr>
                <td class="indent">{{ $row->code }} — {{ $row->name }}</td>
                <td class="text-right">{{ $fmt($row->nilai) }}</td>
            </tr>
        @endforeach
        @foreach ($bebanLain as $row)
            <tr>
                <td class="indent">{{ $row->code }} — {{ $row->name }}</td>
                <td class="text-right">{{ $fmt(-$row->nilai) }}</td>
            </tr>
        @endforeach
        <tr class="subtotal">
            <td>Total Pendapatan (Beban) Lain-lain</td>
            <td class="text-right">Rp {{ $fmt($totalPendapatanLain - $totalBebanLain) }}</td>
        </tr>

        <tr class="subtotal" style="background: #ECFDF5;">
            <td>VII. LABA (RUGI) SEBELUM PAJAK</td>
            <td class="text-right">Rp {{ $fmt($labaSebelumPajak) }}</td>
        </tr>
        <tr>
            <td>VIII. Beban Pajak Penghasilan</td>
            <td class="text-right">Rp {{ $fmt(-$totalBebanPajak) }}</td>
        </tr>

        <tr class="grand">
            <td>IX. LABA (RUGI) BERSIH</td>
            <td class="text-right">Rp {{ $fmt($labaBersih) }}</td>
        </tr>
        <tr>
            <td style="font-style: italic; color: #555;">Margin Laba Bersih</td>
            <td class="text-right" style="font-style: italic; color: #555;">{{ $marginLaba }}%</td>
        </tr>
    </tbody>
</table>
@endsection
