<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Accounting\AssetLedgerService;
use Illuminate\Console\Command;

/**
 * Catat aset lama (belum punya jurnal perolehan) ke Neraca sebagai SALDO AWAL —
 * sama dengan tombol "Catat aset lama ke Neraca" di Rekonsiliasi Buku Besar.
 * Default hanya pratinjau; tambah --simpan untuk benar-benar membuat jurnal.
 */
class RecordOpeningAssetsCommand extends Command
{
    protected $signature = 'aset:catat-saldo-awal
        {--company= : ID / slug PT (default semua PT)}
        {--simpan : Benar-benar membuat jurnal (tanpa ini hanya pratinjau)}';

    protected $description = 'Catat aset Armada & Alat Berat yang belum berjurnal ke Neraca (Dr Aset Tetap / Cr Akumulasi & Ekuitas Saldo Awal).';

    public function handle(AssetLedgerService $service): int
    {
        $companies = Company::query()
            ->when($this->option('company'), fn ($q, $c) => $q->where(fn ($w) => $w->where('id', $c)->orWhere('slug', $c)))
            ->get();

        foreach ($companies as $company) {
            $assets = $service->unrecorded($company->id);
            $this->info("== {$company->name}: {$assets->count()} aset belum tercatat");
            if ($assets->isEmpty()) {
                continue;
            }
            $this->table(['Kode', 'Nama', 'Harga Beli', 'Akumulasi Awal'], $assets->map(fn ($a) => [
                $a->asset_code, $a->name, number_format((float) $a->purchase_price, 0, ',', '.'), number_format((float) $a->akumulasi_awal, 0, ',', '.'),
            ])->all());

            if (! $this->option('simpan')) {
                continue;
            }
            $r = $service->recordOpening($company->id);
            $this->info('   Tercatat: ' . (implode(', ', $r['posted']) ?: '-'));
            foreach ($r['errors'] as $code => $msg) {
                $this->error("   {$code}: {$msg}");
            }
        }

        if (! $this->option('simpan')) {
            $this->comment('Pratinjau saja. Jalankan ulang dengan --simpan untuk membuat jurnal.');
        }

        return self::SUCCESS;
    }
}
