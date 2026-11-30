<x-filament-panels::page>
    @php
        $money = fn ($n) => round((float) $n, 2) == 0 ? '–' : number_format((float) $n, 0, ',', '.');
        $diff = fn ($n) => abs((float) $n) < 1 ? '✓ cocok' : (($n > 0 ? '+' : '−') . number_format(abs((float) $n), 0, ',', '.'));
        $groups = collect($report['rows'])->groupBy('group');
    @endphp

    <div class="sva-note {{ $report['ok'] ? '' : 'sva-warn' }}">
        @if ($report['ok'])
            <strong>Semua cocok.</strong> Angka di menu sama dengan saldo akunnya di Buku Besar, jadi Neraca memuat seluruh aset, piutang, persediaan dan hutang.
        @else
            <strong>Ada selisih.</strong> Angka menu belum seluruhnya tercatat di Buku Besar — Neraca belum lengkap. Lihat petunjuk di tiap baris berselisih.
        @endif
    </div>

    <div class="report-card">
        <div class="report-header">
            <div class="report-header-title">{{ $companyName }}</div>
            <div class="report-header-subtitle">Rekonsiliasi Menu vs Buku Besar &mdash; per {{ now()->translatedFormat('d F Y') }}</div>
        </div>
        <div class="overflow-x-auto">
            <table class="report-table">
                <thead>
                    <tr>
                        <th>Pos</th>
                        <th class="text-right">Menurut Menu</th>
                        <th class="text-right">Buku Besar</th>
                        <th class="text-right">Selisih</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($groups as $group => $rows)
                        <tr class="report-row-section"><td colspan="4"><strong>{{ $group }}</strong></td></tr>
                        @foreach ($rows as $r)
                            <tr>
                                <td>
                                    {{ $r['label'] }}
                                    @if ($r['hint'])
                                        <div class="muted text-xs" style="color: rgb(217 119 6)">{{ $r['hint'] }}</div>
                                    @endif
                                </td>
                                <td class="text-right mono">{{ $money($r['menu']) }}</td>
                                <td class="text-right mono">{{ $money($r['ledger']) }}</td>
                                <td class="text-right mono" style="{{ abs($r['selisih']) < 1 ? 'color: rgb(22 163 74)' : 'color: rgb(220 38 38); font-weight: 600' }}">{{ $diff($r['selisih']) }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    @if ($report['unrecordedAssets']->isNotEmpty())
        <div class="report-card">
            <div class="report-header">
                <div class="report-header-title">Aset belum tercatat di Buku Besar ({{ $report['unrecordedAssets']->count() }})</div>
                <div class="report-header-subtitle">Klik "Catat aset lama ke Neraca" di kanan atas, atau buka asetnya dan isi Cara Perolehan.</div>
            </div>
            <div class="overflow-x-auto">
                <table class="report-table">
                    <thead><tr><th>Kode</th><th>Nama</th><th>Tgl Beli</th><th class="text-right">Harga Beli</th><th class="text-right">Akumulasi Awal</th></tr></thead>
                    <tbody>
                        @foreach ($report['unrecordedAssets'] as $a)
                            <tr>
                                <td class="code"><a class="gl-link" href="{{ \App\Filament\Resources\Assets\AssetResource::getUrl('edit', ['record' => $a]) }}">{{ $a->asset_code }}</a></td>
                                <td>{{ $a->name }}</td>
                                <td>{{ $a->purchase_date?->translatedFormat('d M Y') ?? '–' }}</td>
                                <td class="text-right mono">{{ $money($a->purchase_price) }}</td>
                                <td class="text-right mono">{{ $money($a->akumulasi_awal) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($report['unrecordedDebts']->isNotEmpty())
        <div class="report-card">
            <div class="report-header">
                <div class="report-header-title">Hutang belum tercatat di Buku Besar ({{ $report['unrecordedDebts']->count() }})</div>
                <div class="report-header-subtitle">Buka hutangnya → tombol "Catat ke Neraca (saldo awal)". Lewati bila hutang itu sudah dijurnal manual (mis. aset dibeli kredit).</div>
            </div>
            <div class="overflow-x-auto">
                <table class="report-table">
                    <thead><tr><th>No.</th><th>Kreditur</th><th>Akun Hutang</th><th class="text-right">Pokok</th></tr></thead>
                    <tbody>
                        @foreach ($report['unrecordedDebts'] as $d)
                            <tr>
                                <td class="code"><a class="gl-link" href="{{ \App\Filament\Resources\Debts\DebtResource::getUrl('view', ['record' => $d]) }}">{{ $d->debt_number }}</a></td>
                                <td>{{ $d->kreditur }}</td>
                                <td>{{ $d->payableAccount ? "[{$d->payableAccount->code}] {$d->payableAccount->name}" : '–' }}</td>
                                <td class="text-right mono">{{ $money($d->pokok) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <p class="muted text-xs">
        Buku Besar = jurnal berstatus Posted (tanpa jurnal pembalik), sama dengan Neraca. Selisih kecil di persediaan bisa berasal dari pembulatan harga rata-rata.
    </p>
</x-filament-panels::page>
