<x-filament-panels::page>
    @php
        $labels = array_flip(\App\Services\Import\CoaSyncService::COLUMNS);
        $badge = fn ($s) => match ($s) {
            'baru' => 'report-badge report-badge-success',
            'diubah' => 'report-badge report-badge-warning',
            'error' => 'report-badge report-badge-danger',
            default => 'report-badge',
        };
    @endphp

    @if ($preview === null)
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
                <li>Ambil file dari tombol <strong>Export COA</strong> di Daftar Akun — dari PT ini, atau dari PT lain untuk menyamakan COA.</li>
                <li>Akun dicocokkan berdasarkan <strong>Kode</strong>: kode yang belum ada dibuat baru, kolom yang berbeda diperbarui.</li>
                <li>Sel kosong = nilai lama dipertahankan. Akun yang tidak ada di file <strong>tidak dihapus</strong>.</li>
                <li>Kategori akun yang sudah punya jurnal tidak bisa diubah. Nonaktifkan akun dengan kolom Aktif = Tidak.</li>
            </ul>
        </div>
    @else
        @php($s = $preview['summary'])

        <div class="asset-import-summary">
            <div><span class="asset-import-num">{{ $s['baru'] }}</span> akun baru</div>
            <div><span class="asset-import-num">{{ $s['diubah'] }}</span> akan diubah</div>
            <div><span class="asset-import-num">{{ $s['sama'] }}</span> tidak berubah</div>
            <div><span class="asset-import-num">{{ $s['error'] }}</span> bermasalah</div>
        </div>

        @if ($s['error'] > 0)
            <div class="coa-notice coa-notice-block" role="alert">Perbaiki baris bermasalah di Excel lalu unggah ulang — tidak ada yang disimpan selama masih ada masalah.</div>
        @endif

        <div class="report-card">
            <div class="overflow-x-auto">
                <table class="report-table">
                    <thead>
                        <tr>
                            <th>Baris</th>
                            <th>Kode</th>
                            <th>Nama</th>
                            <th>Status</th>
                            <th>Rincian</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach (collect($preview['rows'])->sortBy(fn ($r) => ['error' => 0, 'baru' => 1, 'diubah' => 2, 'sama' => 3][$r['status']]) as $r)
                            <tr>
                                <td class="muted">{{ $r['line'] }}</td>
                                <td class="mono">{{ $r['code'] }}</td>
                                <td>{{ $r['name'] }}</td>
                                <td><span class="{{ $badge($r['status']) }}">{{ ucfirst($r['status']) }}</span></td>
                                <td class="text-xs">
                                    @if ($r['errors'])
                                        <span class="negative">{{ implode('; ', $r['errors']) }}</span>
                                    @elseif ($r['status'] === 'diubah')
                                        @foreach ($r['changes'] as $field => $c)
                                            <div>{{ $labels[$field] ?? $field }}: <span class="muted">{{ $c['dari'] ?? '–' }}</span> → <strong>{{ $c['ke'] ?? '–' }}</strong></div>
                                        @endforeach
                                    @elseif ($r['status'] === 'baru')
                                        {{ $r['data']['category'] ?? '' }}{{ ! empty($r['data']['parent_code']) ? ' · induk ' . $r['data']['parent_code'] : '' }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <div class="asset-import-actions">
            <x-filament::button color="gray" wire:click="cancel">Ganti file</x-filament::button>
            <x-filament::button
                wire:click="import"
                wire:loading.attr="disabled"
                icon="heroicon-o-arrow-down-tray"
                :disabled="$s['error'] > 0 || ($s['baru'] + $s['diubah']) === 0"
            >
                Simpan {{ $s['baru'] + $s['diubah'] }} perubahan
            </x-filament::button>
        </div>
    @endif
</x-filament-panels::page>
