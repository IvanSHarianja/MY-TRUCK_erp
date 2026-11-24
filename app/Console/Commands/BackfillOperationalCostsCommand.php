<?php

namespace App\Console\Commands;

use App\Filament\Support\OperationalCostFields;
use App\Models\Company;
use App\Models\OperationalCostRequest;
use App\Models\RentalLog;
use App\Models\RitLog;
use App\Services\Accounting\OperationalCostRequestService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Membuat pengajuan Biaya Operasional (status "menunggu") untuk log ritase /
 * jam kerja yang dibuat SEBELUM menu Biaya Operasional ada — termasuk log yang
 * sudah ditagih ke klien. Nominal = standar kontrak × pemakaian log (atau angka
 * "biaya hari ini berbeda" yang dulu diisi di log); admin bisa mengoreksinya lewat
 * aksi "Biaya Operasional" di baris log sebelum keuangan membayar.
 *
 * TIDAK diproses:
 *   - log yang biayanya sudah dijurnal otomatis dulu (BBK-RT / BBK-RL) → tidak dobel,
 *     KECUALI --ganti-jurnal-lama: jurnal biaya standar itu di-void (periode harus
 *     masih terbuka) lalu diganti pengajuan yang dibayar keuangan dengan nominal aktual;
 *   - log yang sudah punya pengajuan;
 *   - log yang total biayanya 0 (mis. kontrak Alat Saja / tanpa standar biaya).
 *
 * Default hanya MENAMPILKAN (dry run). Tambah --simpan untuk benar-benar membuat.
 */
class BackfillOperationalCostsCommand extends Command
{
    protected $signature = 'biaya-operasional:isi-log-lama
        {--dari= : Tanggal log paling awal (YYYY-MM-DD), wajib}
        {--sampai= : Tanggal log paling akhir (default hari ini)}
        {--company= : ID / slug PT (default semua PT)}
        {--simpan : Benar-benar membuat pengajuan (tanpa ini hanya pratinjau)}
        {--ganti-jurnal-lama : Sertakan log yang dulu dijurnal otomatis (BBK-RT/BBK-RL): jurnal itu di-void lalu diganti pengajuan}';

    protected $description = 'Buat pengajuan Biaya Operasional untuk log ritase / jam kerja lama yang belum punya pengajuan & belum dijurnal biayanya.';

    public function handle(OperationalCostRequestService $service): int
    {
        if (! $this->option('dari')) {
            $this->error('Isi --dari=YYYY-MM-DD (tanggal log paling awal yang biayanya belum dibayar / dicatat).');

            return self::INVALID;
        }
        $dari = Carbon::parse($this->option('dari'))->toDateString();
        $sampai = Carbon::parse($this->option('sampai') ?: today())->toDateString();
        $simpan = (bool) $this->option('simpan');
        $ganti = (bool) $this->option('ganti-jurnal-lama');

        $companies = Company::withoutGlobalScopes()
            ->when($this->option('company'), fn ($q, $c) => $q->where('id', $c)->orWhere('slug', $c))
            ->get();

        $rows = [];
        $total = 0.0;
        foreach ($companies as $company) {
            foreach ([RitLog::class => 'Ritase', RentalLog::class => 'Jam kerja'] as $class => $jenis) {
                $logs = $class::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->when(! $ganti, fn ($q) => $q->whereNull('journal_entry_id'))
                    ->whereDate('log_date', '>=', $dari)
                    ->whereDate('log_date', '<=', $sampai)
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('operational_cost_requests as r')
                        ->where('r.source_type', (new $class)->getMorphClass())
                        ->whereColumn('r.source_id', (new $class)->getTable() . '.id'))
                    ->orderBy('log_date')
                    ->get();

                foreach ($logs as $log) {
                    $amounts = OperationalCostFields::logDefaults($log);
                    $sum = array_sum($amounts);
                    if ($sum <= 0) {
                        continue;
                    }
                    $legacy = $log->journal_entry_id
                        ? \App\Models\JournalEntry::withoutGlobalScopes()->find($log->journal_entry_id)
                        : null;
                    $catatan = $legacy ? "ganti {$legacy->document_number}" : '';
                    if ($simpan) {
                        try {
                            if ($legacy && $legacy->isPosted()) {
                                // Void butuh pelaku: pakai Owner PT (perintah berjalan tanpa login).
                                $owner = $company->users()->wherePivot('role', 'owner')->first();
                                if ($owner) {
                                    auth()->login($owner);
                                }
                                app(\App\Services\Accounting\JournalService::class)
                                    ->void($legacy, 'Diganti pengajuan Biaya Operasional (biaya aktual)');
                                $log->refresh();
                            }
                            $service->syncFromLog($log, $amounts);
                        } catch (\Illuminate\Validation\ValidationException $e) {
                            $catatan = 'GAGAL: ' . collect($e->errors())->flatten()->first();
                            $sum = 0;
                        }
                    }
                    $rows[] = [$company->name, $jenis, $log->log_date->format('d/m/Y'), $log->asset?->asset_code ?? '-',
                        number_format(array_sum($amounts), 0, ',', '.'), $catatan];
                    $total += $sum;
                }
            }
        }

        if ($rows === []) {
            $this->info('Tidak ada log yang perlu diajukan.');

            return self::SUCCESS;
        }

        $this->table(['PT', 'Jenis', 'Tanggal', 'Unit', 'Biaya', 'Catatan'], $rows);
        $this->line(sprintf('%d log · total Rp %s', count($rows), number_format($total, 0, ',', '.')));
        $this->line($simpan
            ? '<info>Pengajuan dibuat — cek menu Biaya Operasional.</info>'
            : '<comment>Pratinjau saja. Jalankan lagi dengan --simpan untuk membuat pengajuan.</comment>');

        return self::SUCCESS;
    }
}
