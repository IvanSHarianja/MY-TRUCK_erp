<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Support\DocumentSequence;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class JournalService
{
    /**
     * Auto-generate nomor jurnal per company per bulan.
     * Format: J{YY}{MM}-{NNN}, contoh: J2606-001 (lanjut J2606-1000 setelah 999)
     */
    public function generateEntryNumber(Company $company, CarbonInterface $date): string
    {
        $prefix = sprintf('J%02d%02d-', $date->format('y'), $date->format('m'));

        return DocumentSequence::next(
            JournalEntry::withoutGlobalScopes()->where('company_id', $company->id),
            'entry_number',
            $prefix,
            3,
        );
    }

    /**
     * Validasi total debit = total kredit.
     * Setiap baris harus debit XOR kredit (tidak boleh keduanya, tidak boleh keduanya nol).
     *
     * @param array<int, array{debit?: float|int|string|null, kredit?: float|int|string|null}> $lines
     */
    public function validateBalance(array $lines): void
    {
        if (count($lines) < 2) {
            throw ValidationException::withMessages([
                'lines' => 'Jurnal minimal harus punya 2 baris (debit & kredit).',
            ]);
        }

        $totalDebit = 0.0;
        $totalKredit = 0.0;

        foreach ($lines as $i => $line) {
            $debit  = (float) ($line['debit'] ?? 0);
            $kredit = (float) ($line['kredit'] ?? 0);

            if ($debit > 0 && $kredit > 0) {
                throw ValidationException::withMessages([
                    "lines.$i" => 'Baris tidak boleh berisi Debit dan Kredit sekaligus.',
                ]);
            }

            if ($debit <= 0 && $kredit <= 0) {
                throw ValidationException::withMessages([
                    "lines.$i" => 'Baris harus berisi salah satu: Debit atau Kredit (> 0).',
                ]);
            }

            $totalDebit  += $debit;
            $totalKredit += $kredit;
        }

        // BUG-17: epsilon tolerance (bukan strict !==)
        if (abs($totalDebit - $totalKredit) > 0.005) {
            throw ValidationException::withMessages([
                'lines' => sprintf(
                    'Jurnal tidak balance! Debit Rp %s ≠ Kredit Rp %s (selisih Rp %s).',
                    number_format($totalDebit, 2, ',', '.'),
                    number_format($totalKredit, 2, ',', '.'),
                    number_format(abs($totalDebit - $totalKredit), 2, ',', '.'),
                ),
            ]);
        }
    }

    /**
     * Pastikan semua akun yang dipakai di lines adalah POSTABLE (bukan HEADER).
     * Akun header (yang punya children) tidak boleh di-post langsung.
     *
     * @param array<int, int> $accountIds
     */
    public function validateAccountsArePostable(array $accountIds): void
    {
        if (empty($accountIds)) return;

        // Cari akun-akun yang punya children (= header)
        $headerAccounts = Account::withoutGlobalScopes()
            ->whereIn('id', $accountIds)
            ->headers()
            ->get(['id', 'code', 'name']);

        if ($headerAccounts->isNotEmpty()) {
            $names = $headerAccounts->map(fn ($a) => "[{$a->code}] {$a->name}")->implode(', ');
            throw ValidationException::withMessages([
                'lines' => "Akun berikut adalah HEADER (punya sub-akun) dan tidak bisa di-post langsung di jurnal: {$names}. Pilih sub-akun spesifiknya.",
            ]);
        }
    }

    /**
     * Pastikan periode (year-month) belum di-close.
     */
    public function assertPeriodOpen(Company $company, int $year, int $month): void
    {
        $period = AccountingPeriod::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('period_year', $year)
            ->where('period_month', $month)
            ->first();

        if ($period && $period->isClosed()) {
            throw ValidationException::withMessages([
                'entry_date' => "Periode {$year}-{$month} sudah ditutup. Tidak bisa input jurnal baru.",
            ]);
        }
    }

    /**
     * Post jurnal: draft → posted.
     */
    public function post(JournalEntry $entry): JournalEntry
    {
        if (! $entry->isDraft()) {
            throw ValidationException::withMessages([
                'status' => "Hanya jurnal status DRAFT yang bisa di-post (status sekarang: {$entry->status}).",
            ]);
        }

        $entry->loadMissing('lines');

        $this->validateBalance($entry->lines->map(fn ($l) => [
            'debit'  => $l->debit,
            'kredit' => $l->kredit,
        ])->toArray());

        // Pastikan semua akun di lines adalah POSTABLE (bukan HEADER)
        $this->validateAccountsArePostable(
            $entry->lines->pluck('account_id')->unique()->all()
        );

        $company = Company::findOrFail($entry->company_id);
        $this->assertPeriodOpen($company, $entry->period_year, $entry->period_month);
        $this->assertCashTransferAllowed($entry, $company);

        // Akun Ikhtisar Laba Rugi (kategori penutup) hanya untuk jurnal penutup.
        // Tutup buku manual lewat Jurnal Umum (bukan jenis 'penutup') membuat
        // pendapatan/beban tahun itu hilang dari Laba Rugi — pakai menu Tutup Buku.
        if ($entry->document_type !== 'penutup') {
            $penutup = \App\Models\Account::withoutGlobalScopes()
                ->whereIn('id', $entry->lines->pluck('account_id')->unique()->all())
                ->where('category', 'penutup')
                ->first();
            if ($penutup) {
                throw ValidationException::withMessages([
                    'lines' => "Akun [{$penutup->code}] {$penutup->name} hanya dipakai jurnal tutup buku. "
                        . 'Gunakan menu Tutup Buku untuk memindahkan laba tahun berjalan ke Laba Ditahan.',
                ]);
            }
        }

        return DB::transaction(function () use ($entry) {
            $entry->update([
                'status'       => 'posted',
                'posted_by'    => Auth::id(),
                'posted_at'    => now(),
                'total_amount' => $entry->total_debit,
            ]);

            return $entry->refresh();
        });
    }

    /**
     * Pindah dana antar rekening wajib persetujuan Owner (masukan 2026-11-18).
     * Jurnal manual yang SEMUA barisnya akun kas/bank = transfer → hanya boleh
     * diposting pemegang izin "Setujui Transfer"; selain itu diarahkan ke menu
     * Transfer Antar Rekening. Jurnal Saldo Awal tidak termasuk.
     */
    private function assertCashTransferAllowed(JournalEntry $entry, Company $company): void
    {
        if (! ($user = Auth::user())) {
            return;
        }

        if ($entry->needsOwnerApproval() && ! $user->canIn($company, \App\Enums\Permission::CashTransferApprove)) {
            throw ValidationException::withMessages([
                'lines' => ($entry->document_type === 'saldo_awal'
                        ? 'Jurnal Saldo Awal'
                        : 'Jurnal ini memindahkan dana antar rekening kas/bank —')
                    . ' wajib disetujui Owner. Biarkan sebagai draft; Owner akan memeriksa lalu mempostingnya.',
            ]);
        }
    }

    /**
     * Void jurnal yang sudah di-posted: buat jurnal pembalik.
     * Jurnal asli tetap, tapi statusnya jadi 'void' dan reversed_by_id ke jurnal pembalik.
     */
    public function void(JournalEntry $entry, ?string $reason = null): JournalEntry
    {
        $entry->loadMissing('lines');

        return DB::transaction(function () use ($entry, $reason) {
            // BUG-25: Lock + re-check di dalam tx. Cegah 2 void concurrent
            // yang keduanya bikin jurnal pembalik untuk entry sama.
            $locked = JournalEntry::withoutGlobalScopes()
                ->where('id', $entry->id)
                ->lockForUpdate()
                ->first();

            if (! $locked || ! $locked->isPosted()) {
                throw ValidationException::withMessages([
                    'status' => "Hanya jurnal status POSTED yang bisa di-void (status sekarang: {$locked?->status}).",
                ]);
            }

            $reverseDate = Carbon::today();
            $company = Company::findOrFail($entry->company_id);

            // Void menghapus angka jurnal dari periode ASLINYA (laporan mengabaikan
            // jurnal void + pembaliknya). Periode yang sudah tutup buku tidak boleh
            // berubah diam-diam: koreksi lewat jurnal penyesuaian di periode berjalan,
            // atau buka kembali bukunya dulu (audit laporan keuangan 2026-11-24).
            $origYear  = (int) ($locked->period_year ?: Carbon::parse($locked->entry_date)->year);
            $origMonth = (int) ($locked->period_month ?: Carbon::parse($locked->entry_date)->month);
            $origPeriod = AccountingPeriod::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('period_year', $origYear)
                ->where('period_month', $origMonth)
                ->first();
            if ($origPeriod && $origPeriod->isClosed()) {
                throw ValidationException::withMessages([
                    'status' => sprintf(
                        'Jurnal %s ada di periode %02d/%d yang sudah ditutup buku, jadi tidak bisa di-void (laporan periode itu akan berubah). '
                        . 'Catat koreksinya sebagai jurnal Penyesuaian di periode berjalan, atau minta Owner membuka kembali buku tahun %d.',
                        $locked->entry_number, $origMonth, $origYear, $origYear,
                    ),
                ]);
            }

            // BUG-22: cek periode pembalik belum tutup buku
            $this->assertPeriodOpen($company, $reverseDate->year, $reverseDate->month);

            // BUG-11: Refactor pakai createEntryWithLines (race-safe entry_number)
            $reverse = $this->createEntryWithLines(
                company:          $company,
                date:             $reverseDate,
                entryDataFactory: fn (string $entryNumber): array => [
                    'company_id'       => $entry->company_id,
                    'entry_number'     => $entryNumber,
                    'entry_date'       => $reverseDate,
                    'document_number'  => 'REV-' . $entry->entry_number,
                    'document_type'    => 'pembalik',
                    'business_unit_id' => $entry->business_unit_id,
                    'description'      => 'Jurnal pembalik untuk ' . $entry->entry_number
                        . ($reason ? '. Alasan: ' . $reason : ''),
                    'period_year'      => $reverseDate->year,
                    'period_month'     => $reverseDate->month,
                    'status'           => 'posted',
                    'created_by'       => Auth::id() ?? $entry->created_by,
                    'posted_by'        => Auth::id() ?? $entry->created_by,
                    'posted_at'        => now(),
                    'total_amount'     => $entry->total_amount,
                ],
                linesFactory:     fn (JournalEntry $rev): array => $entry->lines->map(fn ($line) => [
                    'account_id'  => $line->account_id,
                    'description' => 'Pembalik: ' . ($line->description ?? ''),
                    'debit'       => $line->kredit,
                    'kredit'      => $line->debit,
                ])->toArray(),
            );

            $entry->update([
                'status'         => 'void',
                'reversed_by_id' => $reverse->id,
            ]);

            return $entry->refresh();
        });
    }

    /**
     * Hapus draft jurnal (hanya untuk status draft).
     */
    public function deleteDraft(JournalEntry $entry): void
    {
        if (! $entry->isDraft()) {
            throw ValidationException::withMessages([
                'status' => "Hanya jurnal DRAFT yang bisa dihapus. Untuk jurnal posted, gunakan Void.",
            ]);
        }

        $entry->delete();
    }

    /**
     * Atomic create JournalEntry + lines dengan retry pada unique-constraint collision.
     *
     * Race condition di `generateEntryNumber()` (SELECT max → INSERT) bisa menghasilkan
     * entry_number duplikat saat dua request bersamaan. Karena tabel `journal_entries`
     * punya unique (company_id, entry_number), INSERT yang collision akan throw
     * UniqueConstraintViolationException — kita tangkap & retry dengan nomor baru.
     *
     * Pola pakai:
     * ```php
     * $journal = $journalService->createEntryWithLines(
     *     $company, $date,
     *     entryDataFactory: fn (string $entryNumber) => [
     *         'company_id'       => $company->id,
     *         'entry_number'     => $entryNumber,
     *         'entry_date'       => $date,
     *         // ... field lain
     *     ],
     *     linesFactory: fn (JournalEntry $entry) => [
     *         ['account_id' => 1, 'debit' => 1000, 'kredit' => 0, 'sort_order' => 1],
     *         ['account_id' => 2, 'debit' => 0, 'kredit' => 1000, 'sort_order' => 2],
     *     ],
     * );
     * ```
     *
     * @param  Company         $company
     * @param  CarbonInterface $date
     * @param  callable        $entryDataFactory  fn(string $entryNumber): array $entryData
     * @param  callable        $linesFactory      fn(JournalEntry $entry): array<int, array>
     * @param  int             $maxAttempts       default 5, exponential backoff
     */
    public function createEntryWithLines(
        Company $company,
        CarbonInterface $date,
        callable $entryDataFactory,
        callable $linesFactory,
        int $maxAttempts = 5,
    ): JournalEntry {
        $attempt = 0;
        $lastException = null;

        while ($attempt < $maxAttempts) {
            $attempt++;
            try {
                return DB::transaction(function () use ($company, $date, $entryDataFactory, $linesFactory) {
                    $entryNumber = $this->generateEntryNumber($company, $date);

                    /** @var JournalEntry $entry */
                    $entry = JournalEntry::create($entryDataFactory($entryNumber));

                    foreach ($linesFactory($entry) as $i => $lineData) {
                        JournalEntryLine::create(array_merge(
                            ['journal_entry_id' => $entry->id, 'sort_order' => $i + 1],
                            $lineData,
                        ));
                    }

                    return $entry->load('lines.account');
                });
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                // Retry dengan exponential backoff + jitter (10–50ms × 2^attempt)
                $lastException = $e;
                $baseSleep = 10_000 * (2 ** ($attempt - 1));
                usleep(random_int($baseSleep, $baseSleep + 40_000));
            }
        }

        // Setelah maxAttempts, throw exception terakhir
        throw $lastException ?? new \RuntimeException(
            "Gagal generate entry_number unik setelah {$maxAttempts} percobaan."
        );
    }
}
