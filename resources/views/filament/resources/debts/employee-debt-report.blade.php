<x-filament-panels::page>
    @php
        $rp = fn ($n) => 'Rp ' . number_format((float) $n, 0, ',', '.');
        $color = fn ($u) => match ($u) { 'overdue' => 'ed-overdue', 'soon' => 'ed-soon', default => '' };
    @endphp

    <div class="ed-kpis">
        <div class="ed-kpi"><span class="muted text-xs">Karyawan yang belum dibayar</span><span class="mono">{{ $report['rows']->count() }} orang</span></div>
        <div class="ed-kpi"><span class="muted text-xs">Total hutang ke karyawan</span><span class="mono"><strong>{{ $rp($report['total_sisa']) }}</strong></span></div>
        <div class="ed-kpi"><span class="muted text-xs">Sudah lewat jatuh tempo</span><span class="mono ed-overdue">{{ $rp($report['total_telat']) }}</span></div>
    </div>

    <div class="report-card">
        <div class="report-header">
            <div class="report-header-title">{{ $companyName }}</div>
            <div class="report-header-subtitle">Hutang Perusahaan ke Karyawan &mdash; belum dibayar per {{ now()->translatedFormat('d F Y') }}</div>
        </div>
        <div class="overflow-x-auto">
            <table class="report-table">
                <thead>
                    <tr>
                        <th>Karyawan</th>
                        <th>No. Hutang</th>
                        <th>Keterangan</th>
                        <th>Tanggal</th>
                        <th>Rencana Bayar</th>
                        <th class="text-right">Belum Dibayar</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($report['rows'] as $row)
                        @foreach ($row['items'] as $i => $item)
                            <tr>
                                @if ($i === 0)
                                    <td rowspan="{{ count($row['items']) + 1 }}" class="ed-name">
                                        <strong>{{ $row['name'] }}</strong>
                                        @if ($row['position'])<div class="muted text-xs">{{ $row['position'] }}</div>@endif
                                    </td>
                                @endif
                                <td class="code"><a href="{{ $debtUrl($item['debt_id']) }}" class="gl-link" wire:navigate>{{ $item['debt_number'] }}</a></td>
                                <td>{{ $item['keterangan'] }}</td>
                                <td class="gl-nowrap">{{ $item['tanggal']?->format('d/m/Y') }}</td>
                                <td class="gl-nowrap {{ $color($item['urgency']) }}">{{ $item['due_date']->format('d/m/Y') }} <span class="text-xs">({{ $item['due_label'] }})</span></td>
                                <td class="text-right mono">{{ $rp($item['amount']) }}</td>
                            </tr>
                        @endforeach
                        <tr class="report-row-subtotal">
                            <td colspan="4" class="text-right muted text-xs">Total {{ $row['name'] }}</td>
                            <td class="text-right mono"><strong>{{ $rp($row['sisa']) }}</strong></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="muted">Tidak ada hutang ke karyawan yang belum dibayar.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="report-card ed-howto">
        <strong>Cara membayar</strong>
        <ol>
            <li>Klik <em>No. Hutang</em> di tabel → halaman <em>Jadwal &amp; Bayar</em>.</li>
            <li>Klik <strong>Bayar</strong> pada cicilannya, pilih tanggal bayar dan rekening kas/bank yang dipakai → jurnal Dr Utang ke Karyawan / Cr Kas dibuat otomatis.</li>
            <li>Dibayar bertahap? Klik <strong>Ubah</strong> dulu untuk memecah nominalnya, atau catat hutang dengan beberapa cicilan.</li>
        </ol>
        <p class="muted text-xs">Hutang ke karyawan muncul dari <em>Transaksi &amp; Beban</em> dengan metode <em>Belum dibayar ke karyawan / ditalangi karyawan</em> (bebannya tercatat di tanggal transaksi), atau dicatat langsung lewat <em>Catat Hutang</em> jenis <em>Hutang ke Karyawan</em>.</p>
    </div>

    <style>
        .ed-kpis { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .75rem; }
        .ed-kpi { display: flex; flex-direction: column; gap: .15rem; padding: .6rem .8rem; border-radius: .5rem; background: rgb(0 0 0 / .03); }
        .dark .ed-kpi { background: rgb(255 255 255 / .04); }
        .ed-overdue { color: rgb(220 38 38); }
        .ed-soon { color: rgb(217 119 6); }
        .ed-name { vertical-align: top; }
        .ed-howto ol { margin: .4rem 0 .4rem 1.2rem; list-style: decimal; font-size: .9rem; }
        @media (max-width: 640px) { .ed-kpis { grid-template-columns: 1fr; } }
    </style>
</x-filament-panels::page>
