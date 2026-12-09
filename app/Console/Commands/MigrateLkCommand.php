<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\LedgerImport;
use App\Models\User;
use App\Services\Migration\LkLedgerReader;
use App\Services\Migration\LkMigrationService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Migrasi histori pembukuan Excel format "LK EXPEDISI & ALBER" ke satu PT.
 *
 *   php artisan migrasi:lk "D:\file.xlsx" --company=pt-teravia                 (pratinjau saja)
 *   php artisan migrasi:lk "D:\file.xlsx" --company=pt-teravia --simpan        (COA + master + jurnal)
 *   php artisan migrasi:lk "D:\file.xlsx" --company=... --simpan --lewati-tanpa-akun
 *   php artisan migrasi:lk --company=pt-teravia --batal=3                      (hapus jurnal batch #3)
 *
 * Lihat LkMigrationService untuk aturan pemetaan.
 */
class MigrateLkCommand extends Command
{
    protected $signature = 'migrasi:lk
        {file? : Path file Excel LK}
        {--company= : ID / slug PT tujuan (wajib)}
        {--simpan : Benar-benar menulis (tanpa ini hanya pratinjau)}
        {--lewati-tanpa-akun : Transaksi bermasalah (tanpa kode akun / tidak seimbang) DILEWATI. Default: tetap diimpor — akun ditebak atau ke Akun Penampung, bertanda "Perlu Dicek COA"}
        {--batal= : ID batch impor yang dibatalkan (jurnalnya dihapus)}
        {--user= : Email user pencatat (default owner PT)}';

    protected $description = 'Migrasi histori jurnal Excel format LK (COA, klien, unit, jurnal) ke MY-TRUCK.';

    public function handle(LkLedgerReader $reader, LkMigrationService $service): int
    {
        $key = (string) $this->option('company');
        $company = Company::query()->where('slug', $key)->orWhere('id', ctype_digit($key) ? (int) $key : 0)->first();
        if (! $company) {
            $this->error('PT tidak ditemukan. Pakai --company=<id atau slug>.');

            return self::FAILURE;
        }
        $user = $this->option('user')
            ? User::where('email', $this->option('user'))->first()
            : $company->users()->wherePivot('role', 'owner')->first();
        if (! $user) {
            $this->error('User pencatat tidak ditemukan.');

            return self::FAILURE;
        }
        \Illuminate\Support\Facades\Auth::login($user);

        if ($batchId = $this->option('batal')) {
            $batch = LedgerImport::withoutGlobalScopes()->where('company_id', $company->id)->find($batchId);
            if (! $batch) {
                $this->error("Batch #{$batchId} tidak ada di {$company->name}.");

                return self::FAILURE;
            }
            if (! $this->option('simpan')) {
                $this->warn("Batch #{$batch->id} ({$batch->file_name}): {$batch->entries} jurnal akan DIHAPUS. Tambah --simpan untuk melanjutkan.");

                return self::SUCCESS;
            }
            $n = $service->rollback($batch);
            $this->info("Batch #{$batchId} dibatalkan: {$n} jurnal dihapus. COA, klien & unit tidak diubah.");

            return self::SUCCESS;
        }

        $file = (string) $this->argument('file');
        $this->line("Membaca {$file} …");
        try {
            $data = $reader->read($file);
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->implode(' '));

            return self::FAILURE;
        }
        $used = collect($data['lines'])->pluck('code')->filter()->unique()->flip();
        $plan = $service->plan($company, $data, (bool) $this->option('lewati-tanpa-akun'));
        $this->report($company, $plan);

        if (! $this->option('simpan')) {
            $this->comment(PHP_EOL . 'Pratinjau saja — tidak ada yang ditulis. Tambah --simpan untuk menjalankan.');

            return $plan['errors'] ? self::FAILURE : self::SUCCESS;
        }
        if ($plan['errors']) {
            $this->error('Tidak dijalankan: masih ada error di atas.');

            return self::FAILURE;
        }

        $coa = $service->syncCoa($company, $data['coa'], $used);
        $this->info("COA: {$coa['created']} akun baru, {$coa['updated']} diperbarui.");
        foreach ($coa['roles'] as $note) {
            $this->warn("  peran: {$note}");
        }
        $master = $service->syncMaster($company, $data);
        $this->info("Master data: {$master['clients']} klien, {$master['assets']} unit dibuat.");

        // Pratinjau ulang setelah COA & unit ada (pemetaan unit memakai data terbaru).
        $plan = $service->plan($company, $data, (bool) $this->option('lewati-tanpa-akun'));
        $batch = $service->importJournal($company, $user, $plan, basename($file), $data['hash']);
        $s = $batch->summary;
        $this->info("Jurnal: batch #{$batch->id} — {$batch->entries} jurnal, {$batch->lines} baris, total Rp " . number_format($batch->total, 0, ',', '.'));
        $this->line('  lini: ' . collect($s['bu'] ?? [])->map(fn ($n, $bu) => "{$bu} {$n}")->implode(', ')
            . " · baris bertanda unit: {$s['asset_tagged']} · jurnal multi-lini: {$s['mixed_bu']}");
        if (($s['review_tebakan'] ?? 0) + ($s['review_penampung'] ?? 0) > 0) {
            $this->warn("  Perlu Dicek COA: {$s['review_tebakan']} baris tebakan, {$s['review_penampung']} baris di Akun Penampung → Jurnal Umum › tab Perlu Dicek COA.");
        }
        if (($s['skipped_unclassified'] ?? 0) > 0) {
            $this->warn("  DILEWATI {$s['skipped_unclassified']} transaksi bermasalah (Rp " . number_format($s['skipped_unclassified_total'], 0, ',', '.') . ') — impor ulang setelah Keuangan melengkapi.');
        }
        $this->line("Batalkan batch ini: php artisan migrasi:lk --company={$company->slug} --batal={$batch->id} --simpan");

        return self::SUCCESS;
    }

    private function report(Company $company, array $plan): void
    {
        $s = $plan['summary'];
        $rp = fn ($n) => 'Rp ' . number_format((float) $n, 0, ',', '.');
        $this->newLine();
        $this->info("== Pratinjau migrasi ke {$company->name}");
        $this->line("Baris jurnal: {$s['lines']} · transaksi: {$s['entries']} · siap diimpor: {$s['importable_entries']} ({$rp($s['importable_total'])}) · periode {$s['period_from']} s.d. {$s['period_to']}");
        if ($s['unclassified_entries']) {
            $this->warn("Transaksi bermasalah DILEWATI: {$s['unclassified_entries']} ({$rp($s['unclassified_total'])})");
        }
        if ($s['review_tebakan'] || $s['review_penampung']) {
            $this->warn("Perlu Dicek COA: {$s['review_tebakan']} baris akunnya ditebak, {$s['review_penampung']} baris ke Akun Penampung ({$rp($s['review_penampung_total'])}) — dibetulkan Keuangan di Jurnal Umum › Perlu Dicek COA.");
        }
        $c = $plan['coa'];
        $this->line('COA: ' . count($c['create']) . ' akun baru, ' . count($c['update']) . ' diubah, ' . count($c['skipped']) . ' placeholder dilewati.');
        foreach (array_slice($c['update'], 0, 12) as $u) {
            $this->line("  ~ {$u['code']}: \"{$u['old_name']}\" → \"{$u['name']}\"");
        }
        if (count($c['update']) > 12) {
            $this->line('  … ' . (count($c['update']) - 12) . ' lainnya');
        }
        foreach ($c['unknown_type'] as $u) {
            $this->warn("  tipe tidak dikenal: {$u}");
        }
        $newClients = array_filter($plan['clients'], fn ($x) => ! $x['exists']);
        $this->line('Klien (kode bantu 113): ' . count($plan['clients']) . ' — baru ' . count($newClients));
        $this->line('Unit dari akun aset tetap: ' . count($plan['units']));
        $this->table(['Akun', 'Unit', 'Jenis', 'Tgl', 'Harga', 'Akumulasi', 'Beban', 'Umur'], array_map(fn ($u) => [
            $u['account_code'], mb_substr($u['name'], 0, 34), $u['type'], $u['purchase_date'], number_format($u['price'], 0, ',', '.'),
            $u['akumulasi_code'] ?? '-', $u['expense_code'] ?? '-', $u['life_months'] . ' bln' . ($u['exists'] ? ' (ada)' : ''),
        ], $plan['units']));
        foreach (array_slice($plan['warnings'], 0, 15) as $w) {
            $this->warn("  ! {$w}");
        }
        if (count($plan['warnings']) > 15) {
            $this->warn('  … ' . (count($plan['warnings']) - 15) . ' peringatan lainnya');
        }
        foreach (array_slice($plan['errors'], 0, 20) as $e) {
            $this->error("  x {$e}");
        }
        if (count($plan['errors']) > 20) {
            $this->error('  … ' . (count($plan['errors']) - 20) . ' error lainnya');
        }
    }
}
