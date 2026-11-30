{{-- Rincian transaksi di balik nominal Arus Kas (HasCashFlowDrilldown). --}}
@php
    $total = array_sum(array_column($items, 'amount'));
    $rp = fn ($n) => number_format((float) $n, 0, ',', '.');
@endphp

@if ($items === [])
    <p class="muted">Tidak ada transaksi kas untuk angka ini.</p>
@else
    <div style="overflow-x:auto; max-height:60vh;">
        <table class="report-table">
            <thead>
                <tr>
                    <th>Tanggal</th>
                    <th>No. Jurnal</th>
                    <th>No. Bukti</th>
                    <th>Keterangan</th>
                    <th>Akun Lawan</th>
                    <th class="text-right">Nominal</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($items as $i)
                    <tr>
                        <td style="white-space:nowrap">{{ \Illuminate\Support\Carbon::parse($i['date'])->translatedFormat('d M Y') }}</td>
                        <td class="code" style="white-space:nowrap">
                            @if ($journalUrl)
                                <a href="{{ $journalUrl($i['entry_id']) }}" class="gl-link" target="_blank">{{ $i['entry_number'] }}</a>
                            @else
                                {{ $i['entry_number'] }}
                            @endif
                        </td>
                        <td class="code">{{ $i['document_number'] ?: '–' }}</td>
                        <td>{{ $i['description'] }}</td>
                        <td>{{ $i['account'] }}</td>
                        <td class="text-right mono">{{ $rp($i['amount']) }}</td>
                    </tr>
                @endforeach
                <tr class="report-row-grand">
                    <td colspan="5" class="text-right">TOTAL ({{ count($items) }} baris)</td>
                    <td class="text-right mono">{{ $rp($total) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
    <p class="muted text-xs" style="margin-top:.5rem">
        Satu jurnal kas dengan beberapa akun lawan dibagi sebanding nominal tiap akun lawan, sama seperti perhitungan laporan.
    </p>
@endif
