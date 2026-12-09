<?php

namespace App\Services\Accounting;

use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Perlu Dicek COA" — baris jurnal impor histori yang akunnya ditebak otomatis
 * atau diparkir di Akun Penampung. Keuangan membetulkannya dari Jurnal Umum.
 *
 * Jurnal posted TIDAK diubah (kebijakan: posted hanya dikoreksi lewat jurnal lain):
 * pembetulan = jurnal reklasifikasi bertanggal sama, mis. baris kredit Rp X di
 * Penampung → D Penampung X / K Pendapatan X. Sumbernya sama dengan jurnal asal,
 * jadi ikut terhapus bila batch impornya dibatalkan.
 */
class CoaReviewService
{
    public const SUSPENSE_CODE = '199999';

    public function __construct(private JournalService $journals) {}

    public function suspenseAccount(int $companyId): Account
    {
        $acc = Account::findByRoleOrCode(AccountRole::Suspense, self::SUSPENSE_CODE, $companyId);
        if ($acc) {
            return $acc;
        }
        if (Account::withoutGlobalScopes()->where('company_id', $companyId)->where('code', self::SUSPENSE_CODE)->exists()) {
            throw ValidationException::withMessages(['coa' => 'Akun ' . self::SUSPENSE_CODE . ' sudah dipakai akun lain. Tandai satu akun dengan peran "Akun Penampung — Perlu Dicek" di Daftar Akun.']);
        }

        return Account::create([
            'company_id' => $companyId, 'code' => self::SUSPENSE_CODE, 'name' => 'Akun Penampung — Perlu Dicek',
            'category' => 'aset', 'sub_category' => 'aset_lancar', 'normal_balance' => 'debit',
            'cash_flow_category' => 'operasi', 'role' => AccountRole::Suspense->value,
            'tax_type' => 'non_pajak', 'is_active' => true,
            'notes' => 'Dibuat otomatis untuk transaksi impor yang akunnya belum diketahui. Saldo harus nol sebelum tutup buku.',
        ]);
    }

    /** Jurnal posted yang masih punya baris "Perlu Dicek COA". */
    public function pendingEntries(Builder $query, int $companyId): Builder
    {
        return $query->where('journal_entries.company_id', $companyId)->where('journal_entries.status', 'posted')
            ->whereHas('lines', fn ($q) => $q->needsCoaReview());
    }

    public function pendingCount(int $companyId): int
    {
        return $this->pendingEntries(JournalEntry::withoutGlobalScopes(), $companyId)->count();
    }

    /** Saldo Akun Penampung (0 bila akunnya belum pernah dibuat). */
    public function suspenseBalance(int $companyId, ?string $until = null): float
    {
        $acc = Account::findByRoleOrCode(AccountRole::Suspense, self::SUSPENSE_CODE, $companyId);
        if (! $acc) {
            return 0.0;
        }

        return round((float) DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('j.company_id', $companyId)->where('j.status', 'posted')->where('l.account_id', $acc->id)
            ->when($until, fn ($q) => $q->where('j.entry_date', '<=', $until))
            ->sum(DB::raw('l.debit - l.kredit')), 2);
    }

    /**
     * Tetapkan akun yang benar untuk satu baris bertanda.
     * Akun sama dengan baris (dan bukan Penampung) = konfirmasi tebakan.
     * Akun lain = jurnal reklasifikasi.
     */
    public function resolve(JournalEntryLine $line, Account $target, User $user): ?JournalEntry
    {
        return DB::transaction(function () use ($line, $target, $user) {
            /** @var JournalEntryLine $line */
            $line = JournalEntryLine::query()->lockForUpdate()->findOrFail($line->id);
            $entry = JournalEntry::withoutGlobalScopes()->findOrFail($line->journal_entry_id);
            $company = Company::withoutGlobalScopes()->findOrFail($entry->company_id);

            if (! $line->coa_review || $line->coa_reviewed_at) {
                throw ValidationException::withMessages(['coa' => 'Baris ini sudah dicek.']);
            }
            if ($entry->status !== 'posted') {
                throw ValidationException::withMessages(['coa' => 'Jurnal ini sudah tidak berstatus posted.']);
            }
            if ((int) $target->company_id !== (int) $company->id
                || ! Account::withoutGlobalScopes()->whereKey($target->id)->postable()->exists()) {
                throw ValidationException::withMessages(['coa' => "Akun {$target->code} tidak bisa dipakai (bukan akun detail PT ini)."]);
            }
            if ($target->role === AccountRole::Suspense) {
                throw ValidationException::withMessages(['coa' => 'Pilih akun tujuan selain Akun Penampung.']);
            }

            $correction = null;
            if ((int) $target->id !== (int) $line->account_id) {
                $this->journals->assertPeriodOpen($company, (int) $entry->period_year, (int) $entry->period_month);
                $amount = (float) $line->debit > 0 ? (float) $line->debit : (float) $line->kredit;
                $isDebit = (float) $line->debit > 0;
                $from = Account::withoutGlobalScopes()->findOrFail($line->account_id);
                $desc = mb_substr("Koreksi COA {$entry->entry_number}: {$from->code} → {$target->code} — " . ($line->description ?? ''), 0, 255);

                $correction = $this->journals->createEntryWithLines(
                    company: $company,
                    date: $entry->entry_date,
                    entryDataFactory: fn (string $n): array => [
                        'company_id'       => $company->id,
                        'entry_number'     => $n,
                        'entry_date'       => $entry->entry_date,
                        'document_number'  => mb_substr('KOR-' . ($entry->document_number ?: $entry->entry_number) . '-' . $line->id, 0, 100),
                        'document_type'    => 'manual',
                        'source_type'      => $entry->source_type,
                        'source_id'        => $entry->source_id,
                        'business_unit_id' => $entry->business_unit_id,
                        'description'      => $desc,
                        'period_year'      => $entry->period_year,
                        'period_month'     => $entry->period_month,
                        'status'           => 'posted',
                        'created_by'       => $user->id,
                        'posted_by'        => $user->id,
                        'posted_at'        => now(),
                        'total_amount'     => $amount,
                    ],
                    // Pindahkan nominal dari akun lama ke akun benar, di sisi yang sama.
                    linesFactory: fn (): array => [
                        ['account_id' => $target->id, 'asset_id' => $line->asset_id, 'description' => $desc,
                            'debit' => $isDebit ? $amount : 0, 'kredit' => $isDebit ? 0 : $amount],
                        ['account_id' => $from->id, 'asset_id' => $line->asset_id, 'description' => $desc,
                            'debit' => $isDebit ? 0 : $amount, 'kredit' => $isDebit ? $amount : 0],
                    ],
                );
            }

            $line->update([
                'coa_reviewed_at' => now(), 'coa_reviewed_by' => $user->id,
                'coa_correction_entry_id' => $correction?->id,
            ]);

            activity()->performedOn($entry)->causedBy($user)->event('cek_coa')
                ->withProperties(['baris' => $line->id, 'akun' => $target->code, 'koreksi' => $correction?->entry_number])
                ->log($correction ? "Koreksi COA baris #{$line->id} ke {$target->code} ({$correction->entry_number})" : "Konfirmasi akun baris #{$line->id} ({$target->code})");

            return $correction;
        });
    }

    /** Pengaman tutup buku: penampung harus nol & tidak ada baris yang belum dicek. */
    public function assertClean(int $companyId, int $year): void
    {
        $pending = JournalEntryLine::query()->needsCoaReview()
            ->whereHas('journalEntry', fn ($q) => $q->withoutGlobalScopes()->where('company_id', $companyId)
                ->where('status', 'posted')->where('period_year', '<=', $year))
            ->count();
        $saldo = $this->suspenseBalance($companyId, "{$year}-12-31");
        if ($pending > 0 || abs($saldo) >= 0.01) {
            throw ValidationException::withMessages(['year' => "Masih ada {$pending} baris jurnal \"Perlu Dicek COA\""
                . (abs($saldo) >= 0.01 ? ' dan saldo Akun Penampung Rp ' . number_format($saldo, 0, ',', '.') : '')
                . " — selesaikan di Jurnal Umum › tab Perlu Dicek COA sebelum tutup buku {$year}."]);
        }
    }
}
