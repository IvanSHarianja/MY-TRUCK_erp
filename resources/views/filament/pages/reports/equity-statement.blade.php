<x-filament-panels::page>
    <div class="report-filters">
        <form wire:submit.prevent>
            {{ $this->form }}
        </form>
    </div>

    @php
        $fmt = fn ($n) => round((float) $n, 2) == 0 ? '–' : ($n < 0 ? '(Rp ' . number_format(abs($n), 0, ',', '.') . ')' : 'Rp ' . number_format($n, 0, ',', '.'));
    @endphp

    <div class="report-card">
        <div class="report-header">
            <div class="report-header-title">{{ $companyName }}</div>
            <div class="report-header-subtitle">Laporan Perubahan Ekuitas &mdash; {{ $periodLabel }}</div>
        </div>

        <table class="report-table">
            <tbody>
                <tr>
                    <td>Ekuitas awal tahun (31 Desember {{ $year - 1 }})</td>
                    <td class="text-right mono" style="width:240px;">{{ $fmt($saldoAwal) }}</td>
                </tr>
                @if ($saldoAwalJurnal != 0)
                    <tr>
                        <td>(+) Saldo awal yang dicatat tahun ini (jurnal Saldo Awal)</td>
                        <td class="text-right mono">{{ $fmt($saldoAwalJurnal) }}</td>
                    </tr>
                @endif
                <tr>
                    <td>(+) Setoran modal</td>
                    <td class="text-right mono">{{ $fmt($setoranModal) }}</td>
                </tr>
                <tr>
                    <td style="color:#047857;">(+) Laba (rugi) bersih periode</td>
                    <td class="text-right mono" style="color:#047857;">{{ $fmt($labaPeriode) }}</td>
                </tr>
                <tr>
                    <td class="negative">(&minus;) Prive / pengambilan pemilik</td>
                    <td class="text-right mono negative">{{ $fmt(-$prive) }}</td>
                </tr>
                @if ($mutasiLain != 0)
                    <tr>
                        <td>(&plusmn;) Mutasi ekuitas lain (mis. pembagian laba)</td>
                        <td class="text-right mono">{{ $fmt($mutasiLain) }}</td>
                    </tr>
                @endif
                <tr class="report-row-grand">
                    <td>EKUITAS AKHIR</td>
                    <td class="text-right mono">{{ $fmt($totalEkuitas) }}</td>
                </tr>
                @if (abs($selisih) >= 1)
                    <tr>
                        <td class="negative">Selisih rekonsiliasi (periksa jurnal ekuitas)</td>
                        <td class="text-right mono negative">{{ $fmt($selisih) }}</td>
                    </tr>
                @endif
            </tbody>
        </table>
    </div>

    <div class="report-card">
        <div class="report-header">
            <div class="report-header-title">Komposisi Ekuitas Akhir</div>
        </div>
        <table class="report-table">
            <tbody>
                @forelse ($komposisi as $k)
                    <tr>
                        <td>{{ $k['label'] }}</td>
                        <td class="text-right mono" style="width:240px;">{{ $fmt($k['nilai']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="2" class="muted">Belum ada saldo ekuitas.</td></tr>
                @endforelse
                <tr class="report-row-grand">
                    <td>TOTAL</td>
                    <td class="text-right mono">{{ $fmt($totalEkuitas) }}</td>
                </tr>
            </tbody>
        </table>

        <div style="padding:1rem 1.5rem;">
            <div class="report-note">
                💡 Ekuitas Akhir sama dengan Total Ekuitas di Neraca, dan Laba bersih periode sama dengan Laba Rugi periode yang sama.
            </div>
        </div>
    </div>
</x-filament-panels::page>
