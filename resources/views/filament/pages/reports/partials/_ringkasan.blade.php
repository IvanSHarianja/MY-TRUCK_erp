@php
    // `nilai` dari IncomeStatementService bertanda: pendapatan (+) menambah, beban (+)
    // mengurangi laba. Beban ditampilkan sebagai -nilai → dalam kurung; beban
    // bersaldo kredit (koreksi) otomatis tampil tanpa kurung.
    $fmt = fn ($n) => round((float) $n, 2) == 0
        ? '–'
        : ($n < 0 ? '(Rp ' . number_format(abs($n), 0, ',', '.') . ')' : 'Rp ' . number_format($n, 0, ',', '.'));
    $neg = fn ($n) => round((float) $n, 2) < 0 ? 'negative' : '';
    $pct = fn ($n) => $totalPendapatan > 0 ? round($n / $totalPendapatan * 100, 1) . '%' : '–';
@endphp

<div class="report-card">
    <div class="report-header">
        <div class="report-header-title">{{ $companyName }}</div>
        <div class="report-header-subtitle">Laporan Laba Rugi &mdash; {{ $periodLabel }} &middot; {{ $unitLabel }}</div>
    </div>

    <table class="report-table">
        <thead>
            <tr>
                <th>Kode</th>
                <th>Akun</th>
                <th class="text-right">Nilai</th>
                <th class="text-right">% Pendapatan</th>
            </tr>
        </thead>
        <tbody>
            {{-- I. PENDAPATAN --}}
            <tr class="report-row-category">
                <td colspan="4">I. Pendapatan Usaha</td>
            </tr>
            @foreach ($pendapatan as $row)
                <tr>
                    <td class="code">{{ $row->code }}</td>
                    <td>{{ $row->name }}</td>
                    <td class="text-right mono {{ $neg($row->nilai) }}">{{ $fmt($row->nilai) }}</td>
                    <td class="text-right muted">{{ $pct($row->nilai) }}</td>
                </tr>
            @endforeach
            <tr class="report-row-subtotal">
                <td colspan="2" class="text-right">Total Pendapatan</td>
                <td class="text-right mono {{ $neg($totalPendapatan) }}">{{ $fmt($totalPendapatan) }}</td>
                <td class="text-right">100%</td>
            </tr>

            {{-- II. HPP --}}
            <tr class="report-row-category">
                <td colspan="4">II. Beban Pokok Pendapatan (HPP)</td>
            </tr>
            @forelse ($hpp as $row)
                <tr>
                    <td class="code">{{ $row->code }}</td>
                    <td>{{ $row->name }}</td>
                    <td class="text-right mono {{ $neg(-$row->nilai) }}">{{ $fmt(-$row->nilai) }}</td>
                    <td class="text-right muted">{{ $pct($row->nilai) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="muted">Belum ada beban HPP</td></tr>
            @endforelse
            <tr class="report-row-subtotal">
                <td colspan="2" class="text-right">Total HPP</td>
                <td class="text-right mono {{ $neg(-$totalHpp) }}">{{ $fmt(-$totalHpp) }}</td>
                <td class="text-right">{{ $pct($totalHpp) }}</td>
            </tr>

            {{-- III. LABA KOTOR --}}
            <tr class="report-row-total">
                <td colspan="2" class="text-right">III. Laba Kotor</td>
                <td class="text-right mono {{ $neg($labaKotor) }}">{{ $fmt($labaKotor) }}</td>
                <td class="text-right">{{ $pct($labaKotor) }}</td>
            </tr>

            {{-- IV. BEBAN OPERASIONAL --}}
            <tr class="report-row-category">
                <td colspan="4">IV. Beban Operasional</td>
            </tr>
            @forelse ($bebanOp as $row)
                <tr>
                    <td class="code">{{ $row->code }}</td>
                    <td>{{ $row->name }}</td>
                    <td class="text-right mono {{ $neg(-$row->nilai) }}">{{ $fmt(-$row->nilai) }}</td>
                    <td class="text-right muted">{{ $pct($row->nilai) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="muted">Belum ada beban operasional</td></tr>
            @endforelse
            <tr class="report-row-subtotal">
                <td colspan="2" class="text-right">Total Beban Operasional</td>
                <td class="text-right mono {{ $neg(-$totalBebanOp) }}">{{ $fmt(-$totalBebanOp) }}</td>
                <td class="text-right">{{ $pct($totalBebanOp) }}</td>
            </tr>

            {{-- V. LABA USAHA --}}
            <tr class="report-row-total">
                <td colspan="2" class="text-right">V. Laba (Rugi) Usaha</td>
                <td class="text-right mono {{ $neg($labaUsaha) }}">{{ $fmt($labaUsaha) }}</td>
                <td class="text-right">{{ $pct($labaUsaha) }}</td>
            </tr>

            {{-- VI. PENDAPATAN & BEBAN LAIN-LAIN --}}
            <tr class="report-row-category">
                <td colspan="4">VI. Pendapatan &amp; Beban Lain-lain</td>
            </tr>
            @foreach ($pendapatanLain as $row)
                <tr>
                    <td class="code">{{ $row->code }}</td>
                    <td>{{ $row->name }}</td>
                    <td class="text-right mono {{ $neg($row->nilai) }}">{{ $fmt($row->nilai) }}</td>
                    <td class="text-right muted">{{ $pct($row->nilai) }}</td>
                </tr>
            @endforeach
            @foreach ($bebanLain as $row)
                <tr>
                    <td class="code">{{ $row->code }}</td>
                    <td>{{ $row->name }}</td>
                    <td class="text-right mono {{ $neg(-$row->nilai) }}">{{ $fmt(-$row->nilai) }}</td>
                    <td class="text-right muted">{{ $pct($row->nilai) }}</td>
                </tr>
            @endforeach
            @if ($pendapatanLain->isEmpty() && $bebanLain->isEmpty())
                <tr><td colspan="4" class="muted">Tidak ada pendapatan / beban lain-lain (mis. bunga bank, pendapatan di luar usaha)</td></tr>
            @endif
            <tr class="report-row-subtotal">
                <td colspan="2" class="text-right">Total Pendapatan (Beban) Lain-lain</td>
                <td class="text-right mono {{ $neg($totalPendapatanLain - $totalBebanLain) }}">{{ $fmt($totalPendapatanLain - $totalBebanLain) }}</td>
                <td class="text-right">{{ $pct($totalPendapatanLain - $totalBebanLain) }}</td>
            </tr>

            {{-- VII. LABA SEBELUM PAJAK --}}
            <tr class="report-row-total">
                <td colspan="2" class="text-right">VII. Laba (Rugi) Sebelum Pajak</td>
                <td class="text-right mono {{ $neg($labaSebelumPajak) }}">{{ $fmt($labaSebelumPajak) }}</td>
                <td class="text-right">{{ $pct($labaSebelumPajak) }}</td>
            </tr>

            {{-- VIII. PAJAK --}}
            <tr>
                <td class="code">{{ $bebanPajak->pluck('code')->implode(', ') }}</td>
                <td>VIII. Beban Pajak Penghasilan</td>
                <td class="text-right mono {{ $neg(-$totalBebanPajak) }}">{{ $fmt(-$totalBebanPajak) }}</td>
                <td class="text-right muted">{{ $pct($totalBebanPajak) }}</td>
            </tr>

            {{-- IX. LABA BERSIH --}}
            <tr class="report-row-grand">
                <td colspan="2" class="text-right">IX. Laba (Rugi) Bersih</td>
                <td class="text-right mono {{ $neg($labaBersih) }}">{{ $fmt($labaBersih) }}</td>
                <td class="text-right">{{ $marginLaba }}%</td>
            </tr>
        </tbody>
    </table>
</div>
