<?php

namespace App\Services\Accounting;

use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeAdvanceEntry;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Kasbon karyawan (masukan 2026-11-26).
 *
 *   give()     — keuangan mencairkan kasbon: Dr Piutang Karyawan / Cr Kas.
 *   cancel()   — batalkan kasbon (void jurnal) selama sisa kasbon karyawan cukup.
 *   creditLine() + recordDeduction() — potong kasbon di jurnal pembayaran gaji /
 *                uang jalan: baris Cr Piutang Karyawan, kas yang keluar berkurang.
 *   Potongan ikut hilang saat jurnal pembayarannya di-void (JournalEntryObserver).
 */
class EmployeeAdvanceService
{
    /** true saat service me-void jurnal kasbonnya sendiri. */
    public static bool $voiding = false;

    public function __construct(private JournalService $journals) {}

    public function receivableAccount(int $companyId): Account
    {
        return Account::findByRoleOrCode(AccountRole::ReceivableKaryawan, '111280', $companyId)
            ?? throw ValidationException::withMessages(['potong_kasbon' =>
                'Akun Piutang Karyawan (Kasbon) — kode 111280 / peran "Piutang Karyawan (Kasbon)" — belum ada di Daftar Akun.']);
    }

    /** Sisa kasbon seorang karyawan (Σ kasbon − Σ potongan). */
    public function balance(int $employeeId): float
    {
        $rows = EmployeeAdvanceEntry::withoutGlobalScopes()->where('employee_id', $employeeId)
            ->selectRaw("SUM(CASE WHEN jenis = 'kasbon' THEN amount ELSE -amount END) as saldo")->value('saldo');

        return round((float) $rows, 2);
    }

    /** @return Collection<int, object{employee_id:int, name:string, kasbon:float, potongan:float, sisa:float}> */
    public function balances(int $companyId): Collection
    {
        return DB::table('employee_advance_entries as e')
            ->join('employees as k', 'k.id', '=', 'e.employee_id')
            ->where('e.company_id', $companyId)
            ->groupBy('e.employee_id', 'k.name', 'k.position')
            ->selectRaw("e.employee_id, k.name, k.position,
                SUM(CASE WHEN e.jenis = 'kasbon' THEN e.amount ELSE 0 END) as kasbon,
                SUM(CASE WHEN e.jenis = 'potongan' THEN e.amount ELSE 0 END) as potongan")
            ->get()
            ->map(function ($r) {
                $r->sisa = round((float) $r->kasbon - (float) $r->potongan, 2);

                return $r;
            })
            ->sortByDesc('sisa')->values();
    }

    /**
     * Biaya admin transfer (masukan 2026-12-09) ditanggung perusahaan: Dr Beban
     * Administrasi, kas keluar = kasbon + biaya admin. Kasbon karyawan tetap sebesar nominal.
     *
     * @param array{employee_id:int, tanggal:mixed, amount:mixed, cash_account_id:int, admin_fee?:mixed, keterangan?:?string, bukti_tf_path?:?string} $data
     */
    public function give(Company $company, User $user, array $data): EmployeeAdvanceEntry
    {
        $employee = Employee::withoutGlobalScopes()->where('company_id', $company->id)->find($data['employee_id'] ?? 0)
            ?? throw ValidationException::withMessages(['employee_id' => 'Pilih karyawan.']);
        $amount = round((float) ($data['amount'] ?? 0));
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Nominal kasbon harus lebih dari 0.']);
        }
        $cash = Account::withoutGlobalScopes()->where('company_id', $company->id)->find($data['cash_account_id'] ?? 0);
        if (! $cash || ! in_array($cash->id, Account::cashAccountIds($company->id), true)) {
            throw ValidationException::withMessages(['cash_account_id' => 'Pilih rekening kas / bank.']);
        }
        $fee = round(max(0, (float) ($data['admin_fee'] ?? 0)));
        $feeAccount = $fee > 0
            ? (Account::findByRoleOrCode(AccountRole::OpexAdmin, '552500', $company->id)
                ?? throw ValidationException::withMessages(['admin_fee' => 'Akun Beban Administrasi (552500) belum ada di Daftar Akun.']))
            : null;
        $date = Carbon::parse($data['tanggal'] ?? today());
        $this->journals->assertPeriodOpen($company, $date->year, $date->month);
        $piutang = $this->receivableAccount($company->id);
        $ket = trim((string) ($data['keterangan'] ?? '')) ?: 'Kasbon';

        return DB::transaction(function () use ($company, $user, $employee, $amount, $cash, $date, $piutang, $ket, $data, $fee, $feeAccount) {
            $entry = EmployeeAdvanceEntry::create([
                'company_id' => $company->id, 'employee_id' => $employee->id, 'jenis' => 'kasbon',
                'tanggal' => $date->toDateString(), 'amount' => $amount, 'keterangan' => mb_substr($ket, 0, 255),
                'cash_account_id' => $cash->id, 'bukti_tf_path' => $data['bukti_tf_path'] ?? null, 'created_by' => $user->id,
            ]);
            $journal = $this->journals->createEntryWithLines(
                company: $company,
                date: $date,
                entryDataFactory: fn (string $n): array => [
                    'company_id' => $company->id, 'entry_number' => $n, 'entry_date' => $date,
                    'document_number' => 'KSB-' . $entry->id, 'document_type' => 'bkk',
                    'source_type' => $entry->getMorphClass(), 'source_id' => $entry->id,
                    'description' => "Kasbon {$employee->name} — {$ket}",
                    'period_year' => $date->year, 'period_month' => $date->month,
                    'status' => 'posted', 'created_by' => $user->id, 'posted_by' => $user->id, 'posted_at' => now(),
                    'total_amount' => $amount + $fee, 'bukti_tf_path' => $data['bukti_tf_path'] ?? null,
                ],
                linesFactory: fn (): array => array_values(array_filter([
                    ['account_id' => $piutang->id, 'description' => "Kasbon {$employee->name}", 'debit' => $amount, 'kredit' => 0],
                    $feeAccount ? ['account_id' => $feeAccount->id, 'description' => "Biaya admin transfer kasbon {$employee->name}", 'debit' => $fee, 'kredit' => 0] : null,
                    ['account_id' => $cash->id, 'description' => "Kasbon {$employee->name}" . ($fee > 0 ? ' + biaya admin' : ''), 'debit' => 0, 'kredit' => $amount + $fee],
                ])),
            );
            $entry->update(['journal_entry_id' => $journal->id]);

            return $entry->refresh();
        });
    }

    public function cancel(EmployeeAdvanceEntry $entry): void
    {
        if (! $entry->isKasbon()) {
            throw ValidationException::withMessages(['entry' => 'Potongan dibatalkan lewat pembayarannya (Batal Bayar / Void transaksi).']);
        }
        DB::transaction(function () use ($entry) {
            $locked = EmployeeAdvanceEntry::withoutGlobalScopes()->lockForUpdate()->findOrFail($entry->id);
            if ($this->balance($locked->employee_id) < (float) $locked->amount - 0.005) {
                throw ValidationException::withMessages(['entry' =>
                    'Kasbon ini sudah (sebagian) dipotong dari pembayaran. Batalkan potongannya dulu.']);
            }
            $journal = $locked->journal_entry_id ? JournalEntry::withoutGlobalScopes()->find($locked->journal_entry_id) : null;
            if ($journal && $journal->isPosted()) {
                self::$voiding = true;
                try {
                    $this->journals->void($journal, 'Batal kasbon');
                } finally {
                    self::$voiding = false;
                }
            }
            DB::table('employee_advance_entries')->where('id', $locked->id)->delete();
        });
    }

    /**
     * Validasi potongan & baris jurnal Cr Piutang Karyawan untuk jurnal pembayaran.
     * Null bila tidak ada potongan.
     */
    public function creditLine(int $companyId, ?int $employeeId, float $potong, float $maxBayar): ?array
    {
        $potong = round(max(0, $potong));
        if ($potong <= 0) {
            return null;
        }
        if (! $employeeId) {
            throw ValidationException::withMessages(['potong_kasbon' => 'Potong kasbon butuh karyawan yang dibayar.']);
        }
        $sisa = $this->balance($employeeId);
        if ($potong > $sisa + 0.005) {
            throw ValidationException::withMessages(['potong_kasbon' =>
                'Potongan melebihi sisa kasbon karyawan (Rp ' . number_format($sisa, 0, ',', '.') . ').']);
        }
        if ($potong > $maxBayar + 0.005) {
            throw ValidationException::withMessages(['potong_kasbon' => 'Potongan kasbon melebihi jumlah yang dibayar.']);
        }
        $name = Employee::withoutGlobalScopes()->find($employeeId)?->name;

        return [
            'account_id'  => $this->receivableAccount($companyId)->id,
            'description' => 'Potong kasbon' . ($name ? " {$name}" : ''),
            'debit'       => 0,
            'kredit'      => $potong,
        ];
    }

    /** Catat potongan setelah jurnal pembayarannya terbentuk. */
    public function recordDeduction(JournalEntry $journal, int $employeeId, float $potong, ?Model $source, string $keterangan): void
    {
        if ($potong <= 0) {
            return;
        }
        EmployeeAdvanceEntry::create([
            'company_id' => $journal->company_id, 'employee_id' => $employeeId, 'jenis' => 'potongan',
            'tanggal' => Carbon::parse($journal->entry_date)->toDateString(), 'amount' => round($potong),
            'keterangan' => mb_substr($keterangan, 0, 255), 'journal_entry_id' => $journal->id,
            'source_type' => $source?->getMorphClass(), 'source_id' => $source?->getKey(),
            'created_by' => $journal->created_by,
        ]);
    }
}
