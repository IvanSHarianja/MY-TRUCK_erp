<x-filament-panels::page>
    @if ($preview === null)
        {{-- Langkah 1: unggah --}}
        <div class="report-card asset-import-step">
            <form wire:submit="readFile">
                {{ $this->form }}

                <div class="asset-import-actions">
                    <x-filament::button type="submit" icon="heroicon-o-eye">
                        Baca &amp; Pratinjau
                    </x-filament::button>
                </div>
            </form>

            <ul class="asset-import-rules">
                <li>Jabatan dibaca otomatis: <strong>Opt</strong> → Operator, <strong>Driver / Supir</strong> → Driver, <strong>Admin / Keuangan</strong> → Admin, <strong>Mekanik</strong>, <strong>Mandor</strong>; kosong / lainnya → Lainnya.</li>
                <li>NIK kosong → dibuat otomatis per posisi (<strong>DRV-001</strong>, <strong>OPR-001</strong>, <strong>ADM-001</strong>, …).</li>
                <li>Kolom <strong>TUGAS</strong> dicocokkan ke Armada &amp; Alat Berat (kode, nopol, atau nama unit) → Aset yang Ditugaskan.</li>
                <li>Nama atau NIK yang sudah ada <strong>dilewati</strong>, tidak ditimpa. Semua karyawan hasil import berstatus Aktif.</li>
            </ul>
        </div>
    @else
        {{-- Langkah 2: pratinjau --}}
        @php($s = $preview['summary'])

        <div class="asset-import-summary">
            <div><span class="asset-import-num">{{ $s['import'] }}</span> akan diimpor</div>
            <div><span class="asset-import-num">{{ $s['unmatched'] }}</span> unit belum cocok</div>
            <div><span class="asset-import-num">{{ $s['skip'] }}</span> dilewati (sudah ada)</div>
        </div>

        <div class="report-card">
            <div class="overflow-x-auto">
                <table class="report-table asset-import-table">
                    <thead>
                        <tr>
                            <th>NIK</th>
                            <th>Nama</th>
                            <th>Posisi</th>
                            <th>Tugas / Unit</th>
                            <th>Keterangan</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($preview['rows'] as $r)
                            <tr @class(['asset-import-skip' => $r['skip']])>
                                <td class="mono">
                                    {{ $r['nik'] ?? '–' }}
                                    @if ($r['nik_generated'])
                                        <div class="muted text-xs">otomatis</div>
                                    @endif
                                </td>
                                <td>
                                    {{ $r['name'] }}
                                    <div class="muted text-xs">{{ $r['source'] }}</div>
                                </td>
                                <td>
                                    {{ $positions[$r['position']] ?? $r['position'] }}
                                    @if ($r['position_raw'] && mb_strtolower($r['position_raw']) !== $r['position'])
                                        <div class="muted text-xs">dari "{{ $r['position_raw'] }}"</div>
                                    @endif
                                </td>
                                <td>
                                    @if ($r['asset_label'])
                                        {{ $r['asset_label'] }}
                                        <div class="muted text-xs">dari "{{ $r['task'] }}"</div>
                                    @elseif ($r['task'])
                                        {{ $r['task'] }}
                                        <div class="muted text-xs">{{ $r['asset_note'] }}</div>
                                    @else
                                        <span class="muted">–</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($r['skip'])
                                        <span class="report-badge">Dilewati: {{ $r['skip'] }}</span>
                                    @elseif ($r['asset_note'])
                                        <span class="report-badge report-badge-warning">Unit belum terhubung</span>
                                    @else
                                        <span class="report-badge report-badge-success">Siap</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <div class="asset-import-actions">
            <x-filament::button color="gray" wire:click="cancel">
                Ganti file
            </x-filament::button>
            <x-filament::button
                wire:click="import"
                wire:loading.attr="disabled"
                icon="heroicon-o-arrow-down-tray"
                :disabled="$s['import'] === 0"
            >
                Import {{ $s['import'] }} karyawan
            </x-filament::button>
        </div>
    @endif
</x-filament-panels::page>
