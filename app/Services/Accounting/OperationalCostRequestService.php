<?php

namespace App\Services\Accounting;

use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\BusinessUnit;
use App\Models\Company;
use App\Models\Debt;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\OperationalCostRequest;
use App\Models\RentalLog;
use App\Models\RitLog;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pengajuan biaya operasional dari log harian ke keuangan (masukan 2026-11-23).
 *
 *   Admin input ritase / jam kerja + nominal biaya (gaji, makan, uang jalan,
 *   premi, solar) → pengajuan 'menunggu' (tidak ada jurnal).
 *   Keuangan:
 *     - pay()    : jurnal beban aktual Dr Beban (per komponen, tag unit) / Cr Kas,
 *                  tanggal bayar → 'dibayar'.
 *     - toDebt() : beban diakui di tanggal log, Dr Beban / Cr Utang Gaji, hutang ke
 *                  karyawan dibayar dari menu Hutang & Cicilan → 'hutang'.
 *     - cancel() : batalkan bayar / hutang → kembali 'menunggu'.
 *
 * Laba Rugi tetap memakai biaya aktual (keputusan 2026-11-20): tidak ada jurnal
 * sebelum keuangan memproses pengajuan.
 */
class OperationalCostRequestService
{
    /** true saat service sendiri me-void jurnalnya (jurnal lain ditolak di JournalEntryObserver). */
    public static bool $voiding = false;

    public function __construct(
        private JournalService $journals,
        private DebtService $debts,
    ) {}

    /**
     * Simpan / perbarui pengajuan dari log. Total 0 → pengajuan yang masih
     * menunggu dihapus. Pengajuan yang sudah diproses keuangan tidak boleh
     * berubah nominal / unitnya.
     *
     * @param array{solar?:mixed, gaji?:mixed, makan?:mixed, uang_jalan?:mixed, premi?:mixed} $amounts
     */
    public function syncFromLog(RitLog|RentalLog $log, array $amounts, ?User $user = null): ?OperationalCostRequest
    {
        $values = [];
        foreach (array_keys(OperationalCostRequest::COMPONENTS) as $k) {
            $v = round((float) ($amounts[$k] ?? 0));
            if ($v < 0) {
                throw ValidationException::withMessages(["biaya_{$k}" => 'Nominal biaya tidak boleh negatif.']);
            }
            $values[$k] = $v;
        }
        $total = array_sum($values);

        return DB::transaction(function () use ($log, $values, $total, $user) {
            $req = OperationalCostRequest::withoutGlobalScopes()
                ->where('source_type', $log->getMorphClass())->where('source_id', $log->id)
                ->lockForUpdate()->first();

            $meta = $this->metaFor($log);

            if ($req && ! $req->isPending()) {
                $changed = $req->asset_id !== $meta['asset_id']
                    || collect($values)->contains(fn ($v, $k) => abs($v - (float) $req->{$k}) >= 1);
                if ($changed) {
                    throw ValidationException::withMessages(['biaya_gaji' =>
                        'Biaya log ini sudah diproses keuangan (' . OperationalCostRequest::STATUS[$req->status] . '). '
                        . 'Minta keuangan membatalkannya di menu Biaya Operasional sebelum mengubah nominal / unit.']);
                }
                $req->update(['employee_id' => $meta['employee_id'], 'keterangan' => $meta['keterangan']]);

                return $req;
            }

            if ($total <= 0) {
                $req?->delete();

                return null;
            }

            $data = $meta + $values + ['total' => $total, 'status' => 'menunggu'];
            if ($req) {
                $req->update($data);

                return $req->refresh();
            }

            return OperationalCostRequest::create($data + [
                'company_id'  => $log->company_id,
                'source_type' => $log->getMorphClass(),
                'source_id'   => $log->id,
                'created_by'  => $user?->id ?? $log->created_by,
            ]);
        });
    }

    /** Log dihapus: pengajuan menunggu ikut terhapus; yang sudah diproses menahan penghapusan. */
    public function onLogDeleting(RitLog|RentalLog $log): void
    {
        $req = OperationalCostRequest::withoutGlobalScopes()
            ->where('source_type', $log->getMorphClass())->where('source_id', $log->id)->first();
        if (! $req) {
            return;
        }
        if (! $req->isPending()) {
            throw ValidationException::withMessages(['log' =>
                'Biaya log ini sudah diproses keuangan (' . OperationalCostRequest::STATUS[$req->status] . '). '
                . 'Minta keuangan membatalkannya di menu Biaya Operasional sebelum menghapus log.']);
        }
        $req->delete();
    }

    /** @return array{asset_id:?int, employee_id:?int, business_unit_id:?int, log_date:string, contract_number:?string, keterangan:string} */
    private function metaFor(RitLog|RentalLog $log): array
    {
        if ($log instanceof RitLog) {
            $contract = $log->armadaContract;
            $bu = 'ARMD';
            $employee = $log->driver_id;
            $qty = $contract && $contract->satuan() === 'per_hari'
                ? rtrim(rtrim(number_format((float) $log->hari_kerja, 1, ',', '.'), '0'), ',') . ' hari'
                : (int) $log->rit_count . ' rit';
            $ket = "Ritase {$qty}";
        } else {
            $contract = $log->rentalContract;
            $bu = 'RENT';
            $employee = $log->operator_id;
            $ket = 'Jam kerja ' . rtrim(rtrim(number_format((float) $log->jam_kerja, 2, ',', '.'), '0'), ',') . ' jam';
        }

        return [
            'asset_id'         => $log->asset_id,
            'employee_id'      => $employee,
            'business_unit_id' => BusinessUnit::withoutGlobalScopes()->where('company_id', $log->company_id)->where('code', $bu)->value('id'),
            'log_date'         => Carbon::parse($log->log_date)->toDateString(),
            'contract_number'  => $contract?->contract_number,
            'keterangan'       => mb_substr($ket . ($contract?->contract_number ? " — {$contract->contract_number}" : ''), 0, 255),
        ];
    }

    /**
     * Bayar pengajuan: jurnal beban aktual per komponen (tag unit) / Kas.
     *
     * Pembayaran sebagian (masukan 2026-12-07): `dibayar` = kas yang dibayarkan sekarang.
     * Bila kurang dari total − potongan kasbon, beban TETAP dicatat penuh; sisanya
     * Cr Utang Gaji + Hutang ke Karyawan (menu Hutang & Cicilan), status 'sebagian',
     * dan dilunasi lewat paySisa(). Nominal komponen tetap = koreksi BIAYA.
     *
     * @param array{paid_date:mixed, cash_account_id:int, amounts?:array<string, mixed>, bukti_tf_path?:?string, dibayar?:mixed, potong_kasbon?:mixed} $data
     */
    public function pay(OperationalCostRequest $request, User $user, array $data): OperationalCostRequest
    {
        $company = Company::withoutGlobalScopes()->findOrFail($request->company_id);
        $date = Carbon::parse($data['paid_date'] ?? today());
        $cash = Account::withoutGlobalScopes()->where('company_id', $company->id)->find($data['cash_account_id'] ?? 0);
        if (! $cash || ! in_array($cash->id, Account::cashAccountIds($company->id), true)) {
            throw ValidationException::withMessages(['cash_account_id' => 'Pilih rekening kas / bank.']);
        }
        $this->journals->assertPeriodOpen($company, $date->year, $date->month);

        return DB::transaction(function () use ($request, $user, $data, $company, $date, $cash) {
            $req = $this->lockPending($request);
            $this->applyAmounts($req, $data['amounts'] ?? null);

            // Kasbon karyawan dipotong dari pembayaran ini (masukan 2026-11-26):
            // Cr Piutang Karyawan sebesar potongan, kas keluar sisanya.
            $kasbon = app(EmployeeAdvanceService::class);
            $potong = round((float) ($data['potong_kasbon'] ?? 0));
            $potongLine = $kasbon->creditLine($company->id, $req->employee_id, $potong, (float) $req->total);

            $harusTunai = (float) $req->total - $potong;
            $tunai = isset($data['dibayar']) && $data['dibayar'] !== null && $data['dibayar'] !== ''
                ? round((float) $data['dibayar']) : $harusTunai;
            if ($tunai < 0 || $tunai > $harusTunai) {
                throw ValidationException::withMessages(['dibayar' => sprintf(
                    'Dibayar sekarang harus 0 – Rp %s (total biaya − potongan kasbon).', number_format($harusTunai, 0, ',', '.'))]);
            }
            $sisa = round($harusTunai - $tunai, 2);

            $payable = null;
            $employee = null;
            if ($sisa > 0) {
                $employee = $req->employee_id ? Employee::withoutGlobalScopes()->find($req->employee_id) : null;
                if (! $employee) {
                    throw ValidationException::withMessages(['dibayar' =>
                        'Pembayaran sebagian butuh supir / operator di log (sisanya dicatat sebagai hutang ke karyawan tersebut). Lengkapi lognya, atau bayar penuh.']);
                }
                $payable = Account::findByRoleOrCode(AccountRole::PayableGaji, '221120', $company->id)
                    ?? throw ValidationException::withMessages(['dibayar' => 'Akun Utang Gaji (peran "payable_gaji" / kode 221120) belum ada di Daftar Akun.']);
            }

            $credits = array_values(array_filter([
                $potongLine,
                $tunai > 0 ? ['account_id' => $cash->id, 'description' => 'Dibayar ' . ($req->employee?->name ?? 'tunai'),
                    'debit' => 0, 'kredit' => $tunai] : null,
                $sisa > 0 ? ['account_id' => $payable->id, 'description' => "Sisa belum dibayar ke {$employee->name}",
                    'debit' => 0, 'kredit' => $sisa] : null,
            ]));

            $journal = $this->postJournal($company, $req, $date, $user, $credits, $data['bukti_tf_path'] ?? null);
            if ($potongLine) {
                $kasbon->recordDeduction($journal, $req->employee_id, $potong, $req, 'Potong dari ' . $req->keterangan);
            }

            $debt = null;
            if ($sisa > 0) {
                $debt = $this->debts->create($company, $user, [
                    'jenis'               => 'karyawan',
                    'kreditur'            => $employee->name,
                    'employee_id'         => $employee->id,
                    'payable_account_id'  => $payable->id,
                    'pokok'               => $sisa,
                    'tenor_bulan'         => 1,
                    'tanggal_mulai'       => $date,
                    'jatuh_tempo_pertama' => $date,
                    'source_type'         => $req->getMorphClass(),
                    'source_id'           => $req->id,
                    'notes'               => "Sisa biaya operasional {$req->keterangan} ({$req->log_date->format('d/m/Y')})",
                ]);
            }

            $req->update([
                'status' => $sisa > 0 ? 'sebagian' : 'dibayar', 'paid_date' => $date->toDateString(), 'cash_account_id' => $cash->id,
                'journal_entry_id' => $journal->id, 'paid_by' => $user->id,
                'paid_amount' => $tunai + $potong, 'debt_id' => $debt?->id,
            ]);

            return $req->refresh();
        });
    }

    /**
     * Bayar sisa biaya yang dibayar sebagian. Nominal boleh kurang dari sisa —
     * cicilan hutangnya dipecah, sisanya tetap menunggu. Lunas → status 'dibayar'.
     *
     * @param array{paid_date:mixed, cash_account_id:int, amount?:mixed, bukti_tf_path?:?string} $data
     */
    public function paySisa(OperationalCostRequest $request, User $user, array $data): OperationalCostRequest
    {
        return DB::transaction(function () use ($request, $user, $data) {
            $req = OperationalCostRequest::withoutGlobalScopes()->lockForUpdate()->findOrFail($request->id);
            $inst = $req->status === 'sebagian' && $req->debt_id
                ? \App\Models\DebtInstallment::withoutGlobalScopes()->where('debt_id', $req->debt_id)->where('status', 'belum')->orderBy('ke')->lockForUpdate()->first()
                : null;
            if (! $inst) {
                throw ValidationException::withMessages(['amount' => 'Tidak ada sisa yang perlu dibayar.']);
            }
            $sisa = (float) \App\Models\DebtInstallment::withoutGlobalScopes()->where('debt_id', $req->debt_id)->where('status', 'belum')->sum('pokok');
            $amount = isset($data['amount']) && $data['amount'] !== null && $data['amount'] !== '' ? round((float) $data['amount']) : (float) $inst->pokok;
            if ($amount <= 0 || $amount > $sisa) {
                throw ValidationException::withMessages(['amount' => 'Nominal harus 1 – Rp ' . number_format($sisa, 0, ',', '.') . '.']);
            }

            // Bayar sebagian dari sisa: pecah cicilan (yang dibayar sekarang + cicilan baru untuk sisanya).
            if ($amount < (float) $inst->pokok) {
                $rest = (float) $inst->pokok - $amount;
                $inst->update(['pokok' => $amount]);
                \App\Models\DebtInstallment::withoutGlobalScopes()->where('debt_id', $req->debt_id)->where('ke', '>', $inst->ke)->increment('ke');
                \App\Models\DebtInstallment::create([
                    'company_id' => $req->company_id, 'debt_id' => $req->debt_id, 'ke' => $inst->ke + 1,
                    'due_date' => $inst->due_date, 'pokok' => $rest, 'bunga' => 0, 'status' => 'belum',
                ]);
                \App\Models\Debt::withoutGlobalScopes()->whereKey($req->debt_id)->increment('tenor_bulan');
            }

            $this->debts->pay($inst->fresh(), $user, [
                'paid_date' => $data['paid_date'] ?? today(), 'cash_account_id' => $data['cash_account_id'] ?? 0,
                'bunga' => 0, 'bukti_tf_path' => $data['bukti_tf_path'] ?? null,
            ]);

            return $req->refresh();
        });
    }

    /**
     * Standar kontrak × pemakaian log (rit / jam / hari) — pembanding untuk biaya
     * lama yang "Dibayar" padahal nominalnya diturunkan (dulu dianggap koreksi).
     *
     * @return array<string, float>
     */
    public function standardFor(OperationalCostRequest $req): array
    {
        $log = $req->source;

        return $log ? \App\Filament\Support\OperationalCostFields::logDefaults($log) : [];
    }

    /**
     * Data lama: biaya ditandai Dibayar padahal baru dibayar sebagian (dulu nominal
     * diturunkan saat Bayar). Biaya dikoreksi ke nominal sebenarnya; selisihnya
     * dicatat: Dr Beban (tag unit) / Cr Utang Gaji + Hutang ke Karyawan, status
     * 'sebagian' → dilunasi lewat Bayar Sisa. Jurnal bayar yang lama tidak diubah.
     *
     * @param array<string, mixed> $amounts nominal BIAYA sebenarnya per komponen
     */
    public function recordShortfall(OperationalCostRequest $request, User $user, array $amounts, mixed $date = null): OperationalCostRequest
    {
        $company = Company::withoutGlobalScopes()->findOrFail($request->company_id);

        return DB::transaction(function () use ($request, $user, $amounts, $date, $company) {
            $req = OperationalCostRequest::withoutGlobalScopes()->with(['employee', 'asset'])->lockForUpdate()->findOrFail($request->id);
            if ($req->status !== 'dibayar' || ! $req->journal_entry_id) {
                throw ValidationException::withMessages(['status' => 'Hanya biaya berstatus Dibayar yang bisa dicatat kekurangannya.']);
            }
            $employee = $req->employee_id ? Employee::withoutGlobalScopes()->find($req->employee_id) : null;
            if (! $employee) {
                throw ValidationException::withMessages(['status' => 'Log ini belum ada supir / operatornya — kekurangan dicatat sebagai hutang ke karyawan tersebut.']);
            }

            $before = [];
            $diff = [];
            foreach (array_keys(OperationalCostRequest::COMPONENTS) as $k) {
                $new = round((float) ($amounts[$k] ?? $req->{$k}));
                $old = (float) $req->{$k};
                if ($new < $old) {
                    throw ValidationException::withMessages([$k => OperationalCostRequest::COMPONENTS[$k] . ' tidak boleh lebih kecil dari yang sudah dicatat (Rp '
                        . number_format($old, 0, ',', '.') . '). Untuk menurunkan biaya, gunakan Batal Bayar.']);
                }
                $before[$k] = (int) $old;
                $diff[$k] = $new - $old;
            }
            $sisa = array_sum($diff);
            if ($sisa <= 0) {
                throw ValidationException::withMessages(['gaji' => 'Isi nominal biaya yang sebenarnya — lebih besar dari yang sudah dibayar.']);
            }

            $when = Carbon::parse($date ?: ($req->paid_date ?? today()));
            $this->journals->assertPeriodOpen($company, $when->year, $when->month);
            $payable = Account::findByRoleOrCode(AccountRole::PayableGaji, '221120', $company->id)
                ?? throw ValidationException::withMessages(['status' => 'Akun Utang Gaji (peran "payable_gaji" / kode 221120) belum ada di Daftar Akun.']);

            $journal = $this->postJournal($company, $req, $when, $user, [[
                'account_id' => $payable->id, 'description' => "Kekurangan bayar ke {$employee->name}",
                'debit' => 0, 'kredit' => $sisa,
            ]], null, $diff, 'BOP-' . $req->id . '-K', 'Kekurangan biaya operasional ');

            $debt = $this->debts->create($company, $user, [
                'jenis'               => 'karyawan',
                'kreditur'            => $employee->name,
                'employee_id'         => $employee->id,
                'payable_account_id'  => $payable->id,
                'pokok'               => $sisa,
                'tenor_bulan'         => 1,
                'tanggal_mulai'       => $when,
                'jatuh_tempo_pertama' => $when,
                'source_type'         => $req->getMorphClass(),
                'source_id'           => $req->id,
                'notes'               => "Kekurangan bayar biaya operasional {$req->keterangan} ({$req->log_date->format('d/m/Y')}) — jurnal {$journal->entry_number}",
            ]);

            $newValues = collect($before)->map(fn ($v, $k) => $v + $diff[$k])->all();
            $req->update($newValues + [
                'total'                 => array_sum($newValues),
                'paid_amount'           => (float) $req->paid_amount ?: array_sum($before),
                'status'                => 'sebagian',
                'debt_id'               => $debt->id,
                'biaya_sebelum_koreksi' => $before + ['total' => array_sum($before)],
            ]);

            return $req->refresh();
        });
    }

    /**
     * Status pengajuan mengikuti hutang sisanya: lunas → 'dibayar', ada cicilan
     * dibatalkan → kembali 'sebagian'. Dipanggil DebtService setelah bayar / batal bayar.
     */
    public static function syncFromDebt(\App\Models\Debt $debt): void
    {
        if ($debt->source_type !== (new OperationalCostRequest)->getMorphClass() || ! $debt->source_id) {
            return;
        }
        $req = OperationalCostRequest::withoutGlobalScopes()->find($debt->source_id);
        if (! $req || ! in_array($req->status, ['sebagian', 'dibayar'], true) || (int) $req->debt_id !== (int) $debt->id) {
            return;
        }
        $paidDebt = (float) $debt->installments()->where('status', 'lunas')->sum('pokok');
        $open = $debt->installments()->where('status', 'belum')->exists();
        $first = (float) $req->journalEntry?->lines->where('account_id', '!=', $debt->payable_account_id)->sum('kredit');
        $req->update([
            'status' => $open ? 'sebagian' : 'dibayar',
            'paid_amount' => round($first + $paidDebt, 2),
        ]);
    }

    /**
     * Belum dibayar: beban diakui di tanggal log (Dr Beban / Cr Utang Gaji) dan
     * tercatat sebagai Hutang ke Karyawan, dibayar dari menu Hutang & Cicilan.
     */
    public function toDebt(OperationalCostRequest $request, User $user, mixed $dueDate = null): OperationalCostRequest
    {
        $company = Company::withoutGlobalScopes()->findOrFail($request->company_id);
        $logDate = Carbon::parse($request->log_date);
        $this->journals->assertPeriodOpen($company, $logDate->year, $logDate->month);
        $payable = Account::findByRoleOrCode(AccountRole::PayableGaji, '221120', $company->id)
            ?? throw ValidationException::withMessages(['debt' => 'Akun Utang Gaji (peran "payable_gaji" / kode 221120) belum ada di Daftar Akun.']);

        return DB::transaction(function () use ($request, $user, $dueDate, $company, $logDate, $payable) {
            $req = $this->lockPending($request);
            $employee = $req->employee_id ? Employee::withoutGlobalScopes()->find($req->employee_id) : null;
            if (! $employee) {
                throw ValidationException::withMessages(['debt' =>
                    'Log ini belum ada supir / operatornya. Lengkapi di log harian, atau bayar langsung.']);
            }
            $due = $dueDate ? Carbon::parse($dueDate) : $logDate->copy();
            if ($due->lt($logDate)) {
                $due = $logDate->copy();
            }

            $journal = $this->postJournal($company, $req, $logDate, $user, [[
                'account_id' => $payable->id, 'description' => "Belum dibayar ke {$employee->name}",
                'debit' => 0, 'kredit' => (float) $req->total,
            ]]);

            $debt = $this->debts->create($company, $user, [
                'jenis'               => 'karyawan',
                'kreditur'            => $employee->name,
                'employee_id'         => $employee->id,
                'payable_account_id'  => $payable->id,
                'pokok'               => $req->total,
                'tenor_bulan'         => 1,
                'tanggal_mulai'       => $logDate,
                'jatuh_tempo_pertama' => $due,
                'source_type'         => $req->getMorphClass(),
                'source_id'           => $req->id,
                'notes'               => "{$req->keterangan} ({$logDate->format('d/m/Y')}): {$req->rincian()}",
            ]);

            $req->update(['status' => 'hutang', 'journal_entry_id' => $journal->id, 'debt_id' => $debt->id, 'paid_by' => $user->id]);

            return $req->refresh();
        });
    }

    /** Batalkan pembayaran / hutang → kembali 'menunggu'. */
    public function cancel(OperationalCostRequest $request): OperationalCostRequest
    {
        return DB::transaction(function () use ($request) {
            $req = OperationalCostRequest::withoutGlobalScopes()->lockForUpdate()->findOrFail($request->id);
            if ($req->isPending()) {
                return $req;
            }

            if ($req->debt_id && ($debt = Debt::withoutGlobalScopes()->lockForUpdate()->find($req->debt_id))) {
                if ($debt->installments()->where('status', 'lunas')->exists()) {
                    throw ValidationException::withMessages(['debt' =>
                        "Hutang {$debt->debt_number} ke karyawan sudah dibayar. Batal Bayar dulu di menu Hutang & Cicilan."]);
                }
                $debt->installments()->delete();
                $debt->delete();
            }

            // Jurnal bayar + jurnal koreksi kekurangan (BOP-{id}-K) milik pengajuan ini.
            $journals = JournalEntry::withoutGlobalScopes()->where('company_id', $req->company_id)
                ->where('source_type', $req->getMorphClass())->where('source_id', $req->id)
                ->where('status', 'posted')->where('document_type', '!=', 'pembalik')->orderByDesc('id')->get();
            foreach ($journals as $journal) {
                self::$voiding = true;
                try {
                    $this->journals->void($journal, 'Batal proses biaya operasional ' . $req->keterangan);
                } finally {
                    self::$voiding = false;
                }
            }

            $req->update([
                'status' => 'menunggu', 'paid_date' => null, 'cash_account_id' => null,
                'journal_entry_id' => null, 'debt_id' => null, 'paid_by' => null, 'paid_amount' => null,
                // Koreksi kekurangan dibatalkan juga → biaya kembali ke nominal sebelum koreksi.
                ...($req->biaya_sebelum_koreksi ?? []),
                'biaya_sebelum_koreksi' => null,
            ]);

            return $req->refresh();
        });
    }

    private function lockPending(OperationalCostRequest $request): OperationalCostRequest
    {
        $req = OperationalCostRequest::withoutGlobalScopes()->with(['employee', 'asset'])->lockForUpdate()->findOrFail($request->id);
        if (! $req->isPending()) {
            throw ValidationException::withMessages(['status' => 'Biaya ini sudah diproses (' . OperationalCostRequest::STATUS[$req->status] . ').']);
        }

        return $req;
    }

    /** Koreksi nominal saat bayar (opsional). */
    private function applyAmounts(OperationalCostRequest $req, ?array $amounts): void
    {
        if ($amounts === null) {
            return;
        }
        $values = [];
        foreach (array_keys(OperationalCostRequest::COMPONENTS) as $k) {
            $v = round((float) ($amounts[$k] ?? $req->{$k}));
            if ($v < 0) {
                throw ValidationException::withMessages(["amounts.{$k}" => 'Nominal tidak boleh negatif.']);
            }
            $values[$k] = $v;
        }
        if (array_sum($values) <= 0) {
            throw ValidationException::withMessages(['amounts' => 'Total biaya harus lebih dari 0.']);
        }
        $req->update($values + ['total' => array_sum($values)]);
    }

    /** Akun beban per komponen. */
    private function expenseAccounts(int $companyId): array
    {
        $need = fn (AccountRole $role, string $code, string $label) => Account::findByRoleOrCode($role, $code, $companyId)
            ?? throw ValidationException::withMessages(['status' => "Akun {$label} (kode {$code}) belum ada di Daftar Akun."]);

        return [
            'solar'      => fn () => $need(AccountRole::CogsBbm, '551100', 'Beban BBM'),
            'gaji'       => fn () => $need(AccountRole::OpexGaji, '552200', 'Beban Gaji'),
            'makan'      => fn () => $need(AccountRole::OpexGaji, '552200', 'Beban Gaji'),
            'uang_jalan' => fn () => $need(AccountRole::CogsPremiUangJalan, '551200', 'Beban Premi & Uang Jalan'),
            'premi'      => fn () => $need(AccountRole::CogsPremiUangJalan, '551200', 'Beban Premi & Uang Jalan'),
        ];
    }

    /** @param list<array{account_id:int, description:string, debit:float, kredit:float}> $creditLines */
    private function postJournal(Company $company, OperationalCostRequest $req, Carbon $date, User $user, array $creditLines, ?string $buktiTfPath = null,
        ?array $debitAmounts = null, ?string $docNumber = null, ?string $descPrefix = null): JournalEntry
    {
        $accounts = $this->expenseAccounts($company->id);
        $prefix = $req->asset ? '[' . $req->asset->asset_code . '] ' : '';
        $who = $req->employee?->name;

        $lines = [];
        foreach (OperationalCostRequest::COMPONENTS as $k => $label) {
            $amount = (float) ($debitAmounts[$k] ?? ($debitAmounts === null ? $req->{$k} : 0));
            if ($amount > 0) {
                $lines[] = [
                    'account_id'  => $accounts[$k]()->id,
                    'asset_id'    => $req->asset_id,
                    'description' => $prefix . $label . ($who ? " — {$who}" : ''),
                    'debit'       => $amount,
                    'kredit'      => 0,
                ];
            }
        }
        array_push($lines, ...$creditLines);

        return $this->journals->createEntryWithLines(
            company:          $company,
            date:             $date,
            entryDataFactory: fn (string $n): array => [
                'company_id'       => $company->id,
                'entry_number'     => $n,
                'entry_date'       => $date,
                'document_number'  => $docNumber ?? 'BOP-' . $req->id,
                'document_type'    => 'bkk',
                'business_unit_id' => $req->business_unit_id,
                'source_type'      => $req->getMorphClass(),
                'source_id'        => $req->id,
                'description'      => ($descPrefix ?? 'Biaya operasional ') . $req->keterangan . ' (' . $req->log_date->format('d/m/Y') . ')'
                    . ($who ? " — {$who}" : ''),
                'period_year'      => $date->year,
                'period_month'     => $date->month,
                'status'           => 'posted',
                'created_by'       => $user->id,
                'posted_by'        => $user->id,
                'posted_at'        => now(),
                'total_amount'     => (float) ($debitAmounts !== null ? array_sum($debitAmounts) : $req->total),
                'bukti_tf_path'    => $buktiTfPath,
            ],
            linesFactory: fn (): array => $lines,
        );
    }
}
