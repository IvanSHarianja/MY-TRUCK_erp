<?php

namespace App\Services\Accounting;

use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\Company;
use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Models\JournalEntry;
use App\Models\MaterialPurchase;
use App\Models\User;
use App\Support\DocumentSequence;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hutang & cicilan perusahaan.
 *
 *   create()   — catat hutang + jadwal cicilan (pokok rata, bunga flat % per tahun).
 *                Bila dana pinjaman masuk ke rekening ("Dana diterima di"), jurnal
 *                Dr Kas / Cr Utang dibuat. Kosong = hutang lama yang sudah ada di
 *                saldo awal / jurnal sebelumnya (tanpa jurnal baru).
 *   pay()      — bayar 1 cicilan: Dr Utang (pokok) + Dr Beban Bunga (bunga + denda) / Cr Kas.
 *   cancelPayment() — void jurnal pembayaran, cicilan kembali "belum".
 *   createForPurchase() — pembelian material kredit → hutang vendor 1x bayar
 *                (jurnal utangnya sudah dibuat MaterialPurchaseService).
 */
class DebtService
{
    /**
     * True selama service ini me-void jurnalnya sendiri (batal bayar / hapus).
     * Void jurnal hutang dari Jurnal Umum ditolak JournalEntryObserver —
     * status cicilan tidak ikut berubah dan jadi tidak sinkron dengan buku.
     */
    public static bool $voiding = false;

    public function __construct(private JournalService $journals) {}

    private function voidOwnJournal(JournalEntry $journal, string $reason): void
    {
        self::$voiding = true;
        try {
            $this->journals->void($journal, $reason);
        } finally {
            self::$voiding = false;
        }
    }

    /**
     * @param array{jenis:string, kreditur:string, vendor_id?:?int, employee_id?:?int, payable_account_id:int, pokok:mixed,
     *              bunga_mode?:string, bunga_pct?:mixed, bunga_nominal?:mixed, tenor_bulan:int,
     *              tanggal_mulai:mixed, jatuh_tempo_pertama:mixed,
     *              jadwal?:list<array{due_date:mixed, pokok:mixed, bunga?:mixed}>,
     *              disbursement_account_id?:?int, notes?:?string} $data
     *
     * Bunga: 'persen' (flat % / tahun x pokok), 'nominal' (Rp sama tiap bulan), atau
     * jadwal manual (`jadwal` diisi -> pokok & bunga per cicilan bebas, tenor = jumlah baris).
     */
    public function create(Company $company, User $user, array $data): Debt
    {
        $jenis = (string) ($data['jenis'] ?? '');
        if (! array_key_exists($jenis, Debt::JENIS)) {
            throw ValidationException::withMessages(['jenis' => 'Pilih jenis hutang.']);
        }
        $kreditur = trim((string) ($data['kreditur'] ?? ''));
        if ($kreditur === '') {
            throw ValidationException::withMessages(['kreditur' => 'Isi nama kreditur (bank / leasing / vendor).']);
        }
        $payable = Account::withoutGlobalScopes()->where('company_id', $company->id)->find($data['payable_account_id'] ?? 0);
        if (! $payable || $payable->category !== 'kewajiban' || ! $payable->isPostable()) {
            throw ValidationException::withMessages(['payable_account_id' => 'Pilih akun hutang (kategori Kewajiban, sub-akun).']);
        }
        $pokok = round((float) ($data['pokok'] ?? 0));
        if ($pokok <= 0) {
            throw ValidationException::withMessages(['pokok' => 'Pokok hutang harus lebih dari 0.']);
        }
        $mulai = Carbon::parse($data['tanggal_mulai'] ?? today());
        $mode = (string) ($data['bunga_mode'] ?? 'persen');
        $bunga = 0.0;
        $bungaNominal = null;

        if (! empty($data['jadwal'])) {
            $mode = 'manual';
            $rows = $this->manualSchedule($data['jadwal'], $pokok, $mulai);
            $tenor = count($rows);
            $tempo = Carbon::parse($rows[0]['due_date']);
        } else {
            $tenor = (int) ($data['tenor_bulan'] ?? 0);
            if ($tenor < 1 || $tenor > 360) {
                throw ValidationException::withMessages(['tenor_bulan' => 'Tenor 1 – 360 bulan.']);
            }
            if ($mode === 'anuitas') {
                $bunga = (float) ($data['bunga_pct'] ?? 0);
                if ($bunga <= 0 || $bunga > 100) {
                    throw ValidationException::withMessages(['bunga_pct' => 'Kredit anuitas: isi bunga efektif 0 – 100% per tahun.']);
                }
            } elseif ($mode === 'nominal') {
                $bungaNominal = round((float) ($data['bunga_nominal'] ?? 0));
                if ($bungaNominal < 0) {
                    throw ValidationException::withMessages(['bunga_nominal' => 'Bunga per bulan tidak boleh negatif.']);
                }
            } else {
                $mode = 'persen';
                $bunga = (float) ($data['bunga_pct'] ?? 0);
                if ($bunga < 0 || $bunga > 100) {
                    throw ValidationException::withMessages(['bunga_pct' => 'Bunga 0 – 100% per tahun.']);
                }
            }
            $tempo = Carbon::parse($data['jatuh_tempo_pertama'] ?? $mulai->copy()->addMonthNoOverflow());
            if ($tempo->lt($mulai)) {
                throw ValidationException::withMessages(['jatuh_tempo_pertama' => 'Jatuh tempo pertama tidak boleh sebelum tanggal mulai.']);
            }
            $rows = $mode === 'anuitas'
                ? $this->annuitySchedule($pokok, $bunga, $tenor, $tempo,
                    (int) ($data['pembulatan_angsuran'] ?? self::ANUITAS_BULAT_ANGSURAN),
                    (int) ($data['pembulatan_bunga'] ?? self::ANUITAS_BULAT_BUNGA))
                : $this->schedule($pokok, $bunga, $tenor, $tempo, $bungaNominal);
        }

        // Asal hutang (audit 2026-11-28): dana masuk rekening (Dr Kas), hutang lama
        // sebelum MY-TRUCK (Dr Ekuitas Saldo Awal), atau sudah dijurnal di tempat lain
        // (pembelian aset/material kredit, transaksi beban) → tanpa jurnal baru.
        $asal = (string) ($data['asal'] ?? (! empty($data['disbursement_account_id']) ? 'rekening' : 'tercatat'));
        if (! array_key_exists($asal, Debt::ASAL)) {
            throw ValidationException::withMessages(['asal' => 'Pilih asal hutang.']);
        }
        $cash = null;
        if ($asal === 'rekening') {
            if (empty($data['disbursement_account_id'])) {
                throw ValidationException::withMessages(['disbursement_account_id' => 'Pilih rekening tempat dana pinjaman diterima.']);
            }
            $cash = $this->cashAccount($company, (int) $data['disbursement_account_id'], 'disbursement_account_id');
            $this->journals->assertPeriodOpen($company, $mulai->year, $mulai->month);
        }

        return DB::transaction(function () use ($company, $user, $data, $jenis, $kreditur, $payable, $pokok, $tenor, $bunga, $mode, $bungaNominal, $rows, $mulai, $tempo, $cash, $asal) {
            $debt = DocumentSequence::createWithRetry(fn () => Debt::create([
                'company_id'          => $company->id,
                'debt_number'         => $this->nextNumber($company, $mulai),
                'jenis'               => $jenis,
                'kreditur'            => mb_substr($kreditur, 0, 150),
                'vendor_id'           => $data['vendor_id'] ?? null,
                'employee_id'         => $data['employee_id'] ?? null,
                'payable_account_id'  => $payable->id,
                'pokok'               => $pokok,
                'bunga_pct'           => $bunga,
                'bunga_mode'          => $mode,
                'bunga_nominal'       => $bungaNominal,
                'tenor_bulan'         => $tenor,
                'tanggal_mulai'       => $mulai->toDateString(),
                'jatuh_tempo_pertama' => $tempo->toDateString(),
                'status'              => 'aktif',
                'asal'                => $asal,
                'source_type'         => $data['source_type'] ?? null,
                'source_id'           => $data['source_id'] ?? null,
                'notes'               => $data['notes'] ?? null,
                'created_by'          => $user->id,
            ]));

            foreach ($rows as $row) {
                $debt->installments()->create($row + ['company_id' => $company->id]);
            }

            if ($cash) {
                $journal = $this->post($company, $mulai, $debt->debt_number, 'bkm', $debt,
                    "Pencairan {$debt->debt_number} — {$kreditur}", $user->id, [
                        ['account_id' => $cash->id, 'description' => "Dana pinjaman dari {$kreditur}", 'debit' => $pokok, 'kredit' => 0],
                        ['account_id' => $payable->id, 'description' => "Hutang {$debt->debt_number}", 'debit' => 0, 'kredit' => $pokok],
                    ], $data['bukti_tf_path'] ?? null);
                $debt->update(['disbursement_journal_id' => $journal->id]);
            } elseif ($asal === 'saldo_awal') {
                $this->postOpening($debt, $company, $user->id);
            }

            return $debt->refresh();
        });
    }

    /**
     * Hutang lama (sebelum MY-TRUCK) → Neraca: Dr Ekuitas Saldo Awal / Cr Akun Hutang
     * sebesar POKOK hutang. Cicilan yang sudah dibayar lewat MY-TRUCK (Dr Utang)
     * mengurangi saldo itu, jadi saldo akun hutang = sisa pokok.
     */
    private function postOpening(Debt $debt, Company $company, int $userId): JournalEntry
    {
        $opening = app(OpeningBalanceService::class);
        $equity = $opening->equityAccount($company->id);
        $date = $opening->date($company, $debt->tanggal_mulai, $debt->created_at);
        $journal = $this->post($company, $date, $debt->debt_number, 'saldo_awal', $debt,
            "Saldo awal hutang {$debt->debt_number} — {$debt->kreditur}", $userId, [
                ['account_id' => $equity->id, 'description' => "Saldo awal hutang {$debt->kreditur}", 'debit' => (float) $debt->pokok, 'kredit' => 0],
                ['account_id' => $debt->payable_account_id, 'description' => "Hutang {$debt->debt_number} (saldo awal)", 'debit' => 0, 'kredit' => (float) $debt->pokok],
            ]);
        $debt->update(['disbursement_journal_id' => $journal->id, 'asal' => 'saldo_awal']);

        return $journal;
    }

    /** Hutang tercatat tanpa jurnal (data sebelum audit 2026-11-28) yang bisa dicatat sebagai saldo awal. */
    public function canRecordOpening(Debt $debt): bool
    {
        if ($debt->source_type || in_array($debt->asal, ['rekening', 'saldo_awal'], true)) {
            return false;
        }
        $j = $debt->disbursement_journal_id ? $debt->disbursementJournal : null;

        return ! ($j && $j->isPosted());
    }

    /** Tombol "Catat ke Neraca (saldo awal)" untuk hutang lama tanpa jurnal. */
    public function recordOpening(Debt $debt, User $user): JournalEntry
    {
        return DB::transaction(function () use ($debt, $user) {
            $locked = Debt::withoutGlobalScopes()->lockForUpdate()->findOrFail($debt->id);
            if (! $this->canRecordOpening($locked)) {
                throw ValidationException::withMessages(['asal' => "Hutang {$locked->debt_number} sudah tercatat di Buku Besar / berasal dari transaksi lain."]);
            }

            return $this->postOpening($locked, Company::withoutGlobalScopes()->findOrFail($locked->company_id), $user->id);
        });
    }

    /** Jadwal otomatis dari isian form (dipakai form Catat Hutang & pembanding "jadwal tidak diubah"). */
    public function scheduleFromInput(float $pokok, string $mode, float $bungaPct, ?float $bungaNominal, int $tenor,
        CarbonInterface $firstDue, ?int $bulatAngsuran = null, ?int $bulatBunga = null): array
    {
        return match ($mode) {
            'anuitas' => $this->annuitySchedule($pokok, $bungaPct, $tenor, $firstDue,
                $bulatAngsuran ?? self::ANUITAS_BULAT_ANGSURAN, $bulatBunga ?? self::ANUITAS_BULAT_BUNGA),
            'nominal' => $this->schedule($pokok, 0, $tenor, $firstDue, $bungaNominal ?? 0),
            default   => $this->schedule($pokok, $bungaPct, $tenor, $firstDue),
        };
    }

    /** Pembulatan default — sama dengan jadwal angsuran BPR (Kredit Anuitas). */
    public const ANUITAS_BULAT_ANGSURAN = 1000;
    public const ANUITAS_BULAT_BUNGA = 100;

    /**
     * Kredit ANUITAS (bunga efektif menurun, angsuran tetap) — masukan 2026-11-26,
     * dicocokkan dengan jadwal BPR: pinjaman 1 M, 10%/th, 48 bln → angsuran 25.363.000,
     * cicilan 1 pokok 17.029.600 + bunga 8.333.400.
     *
     *   angsuran = PMT(r = %/12, n) dibulatkan KE ATAS ke $bulatAngsuran
     *   bunga ke-i = sisa pokok × r dibulatkan KE ATAS ke $bulatBunga
     *   pokok ke-i = angsuran − bunga; cicilan terakhir melunasi sisa pokok.
     *
     * @return list<array{ke:int, due_date:string, pokok:float, bunga:float}>
     */
    public function annuitySchedule(float $pokok, float $bungaPctYear, int $tenor, CarbonInterface $firstDue,
        int $bulatAngsuran = self::ANUITAS_BULAT_ANGSURAN, int $bulatBunga = self::ANUITAS_BULAT_BUNGA): array
    {
        $r = $bungaPctYear / 100 / 12;
        $up = fn (float $v, int $step) => $step > 1 ? ceil(round($v, 6) / $step) * $step : round($v);
        $angsuran = $r > 0 ? $pokok * $r / (1 - (1 + $r) ** (-$tenor)) : $pokok / $tenor;
        $angsuran = $up($angsuran, max(1, $bulatAngsuran));

        $rows = [];
        $saldo = $pokok;
        for ($i = 0; $i < $tenor; $i++) {
            $b = $up($saldo * $r, max(1, $bulatBunga));
            $p = $i === $tenor - 1 ? $saldo : min($saldo, $angsuran - $b);
            $saldo = round($saldo - $p, 2);
            $rows[] = [
                'ke'       => $i + 1,
                'due_date' => Carbon::parse($firstDue)->addMonthsNoOverflow($i)->toDateString(),
                'pokok'    => $p,
                'bunga'    => $b,
            ];
            if ($saldo <= 0 && $i < $tenor - 1) {
                break;   // angsuran terlalu besar dibanding pokok (tenor pendek) — sudah lunas
            }
        }

        return $rows;
    }

    /**
     * Pokok dibagi rata (sisa pembulatan di cicilan terakhir); bunga flat per bulan.
     *
     * @return list<array{ke:int, due_date:string, pokok:float, bunga:float}>
     */
    public function schedule(float $pokok, float $bungaPctYear, int $tenor, CarbonInterface $firstDue, ?float $bungaNominal = null): array
    {
        $perPokok = floor($pokok / $tenor);
        // Bunga per bulan: nominal Rp yang diisi, atau flat % per tahun x pokok.
        $perBunga = $bungaNominal !== null ? round($bungaNominal) : round($pokok * $bungaPctYear / 100 / 12);
        $rows = [];
        for ($i = 0; $i < $tenor; $i++) {
            $rows[] = [
                'ke'       => $i + 1,
                'due_date' => Carbon::parse($firstDue)->addMonthsNoOverflow($i)->toDateString(),
                'pokok'    => $i === $tenor - 1 ? $pokok - $perPokok * ($tenor - 1) : $perPokok,
                'bunga'    => $perBunga,
            ];
        }

        return $rows;
    }

    /**
     * Jadwal yang diisi manual: tiap cicilan boleh beda pokok & bunga.
     * Total pokok wajib sama dengan pokok hutang; diurutkan menurut jatuh tempo.
     *
     * @param  iterable<array{due_date:mixed, pokok:mixed, bunga?:mixed}>  $input
     * @return list<array{ke:int, due_date:string, pokok:float, bunga:float}>
     */
    public function manualSchedule(iterable $input, float $pokok, CarbonInterface $mulai): array
    {
        $rows = collect($input)->values()->map(function ($r, $i) use ($mulai) {
            $n = $i + 1;
            if (empty($r['due_date'])) {
                throw ValidationException::withMessages(['jadwal' => "Cicilan ke-{$n}: isi tanggal jatuh tempo."]);
            }
            $due = Carbon::parse($r['due_date']);
            if ($due->lt($mulai)) {
                throw ValidationException::withMessages(['jadwal' => "Cicilan ke-{$n}: jatuh tempo sebelum tanggal mulai."]);
            }
            $p = round((float) ($r['pokok'] ?? 0));
            $b = round((float) ($r['bunga'] ?? 0));
            if ($p < 0 || $b < 0 || $p + $b <= 0) {
                throw ValidationException::withMessages(['jadwal' => "Cicilan ke-{$n}: pokok/bunga tidak boleh negatif dan tidak boleh keduanya 0."]);
            }

            return ['due_date' => $due->toDateString(), 'pokok' => $p, 'bunga' => $b];
        })->sortBy('due_date')->values();

        if ($rows->isEmpty() || $rows->count() > 360) {
            throw ValidationException::withMessages(['jadwal' => 'Jadwal berisi 1 – 360 cicilan.']);
        }
        $total = (float) $rows->sum('pokok');
        if (abs($total - $pokok) >= 1) {
            throw ValidationException::withMessages(['jadwal' => sprintf(
                'Total pokok di jadwal (Rp %s) harus sama dengan pokok hutang (Rp %s).',
                number_format($total, 0, ',', '.'), number_format($pokok, 0, ',', '.'),
            )]);
        }

        return $rows->map(fn ($r, $i) => ['ke' => $i + 1] + $r)->all();
    }

    /**
     * Ubah cicilan yang BELUM dibayar (jatuh tempo, pokok, bunga). Selisih pokok
     * dipindahkan ke cicilan belum-bayar TERAKHIR supaya total pokok tetap.
     *
     * @param array{due_date?:mixed, pokok?:mixed, bunga?:mixed} $data
     */
    public function updateInstallment(DebtInstallment $installment, array $data): DebtInstallment
    {
        return DB::transaction(function () use ($installment, $data) {
            $debt = Debt::withoutGlobalScopes()->lockForUpdate()->findOrFail($installment->debt_id);
            $locked = DebtInstallment::withoutGlobalScopes()->lockForUpdate()->findOrFail($installment->id);
            if ($locked->isPaid()) {
                throw ValidationException::withMessages(['pokok' => 'Cicilan yang sudah dibayar tidak bisa diubah. Batal Bayar dulu.']);
            }

            $pokok = round((float) ($data['pokok'] ?? $locked->pokok));
            $bunga = round((float) ($data['bunga'] ?? $locked->bunga));
            $due = Carbon::parse($data['due_date'] ?? $locked->due_date);
            if ($pokok < 0 || $bunga < 0 || $pokok + $bunga <= 0) {
                throw ValidationException::withMessages(['pokok' => 'Pokok/bunga tidak boleh negatif dan tidak boleh keduanya 0.']);
            }
            if ($due->lt(Carbon::parse($debt->tanggal_mulai))) {
                throw ValidationException::withMessages(['due_date' => 'Jatuh tempo tidak boleh sebelum tanggal mulai hutang.']);
            }

            $delta = $pokok - (float) $locked->pokok;
            if (abs($delta) >= 1) {
                $last = DebtInstallment::withoutGlobalScopes()->where('debt_id', $debt->id)->where('status', 'belum')
                    ->where('id', '!=', $locked->id)->orderByDesc('ke')->lockForUpdate()->first();
                if (! $last) {
                    throw ValidationException::withMessages(['pokok' => 'Ini satu-satunya cicilan yang belum dibayar; pokoknya harus tetap Rp '
                        . number_format((float) $locked->pokok, 0, ',', '.') . '.']);
                }
                $newLast = (float) $last->pokok - $delta;
                if ($newLast < 0 || $newLast + (float) $last->bunga <= 0) {
                    throw ValidationException::withMessages(['pokok' => "Pokok terlalu besar: cicilan ke-{$last->ke} (penampung selisih) menjadi minus/nol."]);
                }
                $last->update(['pokok' => $newLast]);
            }

            $locked->update(['pokok' => $pokok, 'bunga' => $bunga, 'due_date' => $due->toDateString()]);
            if ($debt->bunga_mode !== 'manual') {
                $debt->update(['bunga_mode' => 'manual']);
            }

            return $locked->refresh();
        });
    }

    /** Pembelian material kredit → hutang vendor 1x bayar (tanpa jurnal baru). */
    public function createForPurchase(MaterialPurchase $purchase, CarbonInterface|string|null $dueDate, User $user): Debt
    {
        $company = Company::withoutGlobalScopes()->findOrFail($purchase->company_id);
        $payable = Account::findByRoleOrCode(AccountRole::PayableVendor, '221100', $company->id);
        $purchase->loadMissing(['vendor', 'material']);
        $date = Carbon::parse($purchase->purchase_date);
        $due = $dueDate ? Carbon::parse($dueDate) : $date->copy()->addDays(30);

        return $this->create($company, $user, [
            'jenis'               => 'vendor',
            'kreditur'            => $purchase->vendor?->name ?? 'Vendor',
            'vendor_id'           => $purchase->vendor_id,
            'payable_account_id'  => $payable?->id,
            'pokok'               => $purchase->total_amount,
            'bunga_pct'           => 0,
            'tenor_bulan'         => 1,
            'tanggal_mulai'       => $date,
            'jatuh_tempo_pertama' => $due->lt($date) ? $date : $due,
            'source_type'         => $purchase->getMorphClass(),
            'source_id'           => $purchase->id,
            'notes'               => "Pembelian kredit {$purchase->purchase_number} — {$purchase->material?->name}",
        ]);
    }

    /**
     * @param array{paid_date:mixed, cash_account_id:int, bunga?:mixed, denda?:mixed, bukti_tf_path?:?string} $data
     */
    public function pay(DebtInstallment $installment, User $user, array $data): DebtInstallment
    {
        $company = Company::withoutGlobalScopes()->findOrFail($installment->company_id);
        $cash = $this->cashAccount($company, (int) ($data['cash_account_id'] ?? 0), 'cash_account_id');
        $date = Carbon::parse($data['paid_date'] ?? today());
        $this->journals->assertPeriodOpen($company, $date->year, $date->month);

        $bunga = round((float) ($data['bunga'] ?? $installment->bunga));
        $denda = round((float) ($data['denda'] ?? 0));
        if ($bunga < 0 || $denda < 0) {
            throw ValidationException::withMessages(['bunga' => 'Bunga/denda tidak boleh negatif.']);
        }
        $bebanBunga = null;
        if ($bunga + $denda > 0) {
            $bebanBunga = Account::findByRoleOrCode(AccountRole::OpexBunga, '552700', $company->id)
                ?? throw ValidationException::withMessages(['bunga' => 'Akun Beban Bunga (peran "opex_bunga" / kode 552700) belum ada di Daftar Akun.']);
        }

        return DB::transaction(function () use ($installment, $company, $user, $cash, $date, $bunga, $denda, $bebanBunga, $data) {
            // Kunci hutang dulu (urutan sama dgn delete): bayar dua cicilan terakhir
            // bersamaan dulu bisa meninggalkan status "Berjalan" padahal lunas.
            $debt = Debt::withoutGlobalScopes()->with('payableAccount')->lockForUpdate()->findOrFail($installment->debt_id);
            $locked = DebtInstallment::withoutGlobalScopes()->lockForUpdate()->findOrFail($installment->id);
            if ($locked->isPaid()) {
                throw ValidationException::withMessages(['status' => "Cicilan ke-{$locked->ke} sudah lunas."]);
            }
            $pokok = (float) $locked->pokok;
            $total = $pokok + $bunga + $denda;

            $lines = [['account_id' => $debt->payable_account_id, 'description' => "Pokok cicilan ke-{$locked->ke}", 'debit' => $pokok, 'kredit' => 0]];
            if ($bebanBunga && $bunga + $denda > 0) {
                $lines[] = ['account_id' => $bebanBunga->id, 'description' => 'Bunga' . ($denda > 0 ? ' + denda' : '') . " cicilan ke-{$locked->ke}", 'debit' => $bunga + $denda, 'kredit' => 0];
            }
            $lines[] = ['account_id' => $cash->id, 'description' => "Bayar {$debt->kreditur}", 'debit' => 0, 'kredit' => $total];

            $journal = $this->post($company, $date, "{$debt->debt_number}/{$locked->ke}", 'bkk', $locked,
                "Cicilan ke-{$locked->ke}/{$debt->tenor_bulan} {$debt->debt_number} — {$debt->kreditur}", $user->id, $lines,
                $data['bukti_tf_path'] ?? null);

            $locked->update([
                'status' => 'lunas', 'paid_date' => $date->toDateString(), 'paid_pokok' => $pokok,
                'paid_bunga' => $bunga, 'denda' => $denda ?: null, 'cash_account_id' => $cash->id,
                'journal_entry_id' => $journal->id, 'paid_by' => $user->id,
            ]);

            $this->refreshStatus($debt);

            return $locked->refresh();
        });
    }

    public function cancelPayment(DebtInstallment $installment, User $user): DebtInstallment
    {
        return DB::transaction(function () use ($installment, $user) {
            Debt::withoutGlobalScopes()->lockForUpdate()->findOrFail($installment->debt_id);
            $locked = DebtInstallment::withoutGlobalScopes()->lockForUpdate()->findOrFail($installment->id);
            if (! $locked->isPaid()) {
                throw ValidationException::withMessages(['status' => "Cicilan ke-{$locked->ke} belum dibayar."]);
            }
            $journal = $locked->journal_entry_id ? JournalEntry::withoutGlobalScopes()->find($locked->journal_entry_id) : null;
            if ($journal && $journal->isPosted()) {
                $this->voidOwnJournal($journal, "Batal bayar cicilan ke-{$locked->ke} oleh {$user->name}");
            }
            $locked->update([
                'status' => 'belum', 'paid_date' => null, 'paid_pokok' => null, 'paid_bunga' => null,
                'denda' => null, 'cash_account_id' => null, 'journal_entry_id' => null, 'paid_by' => null,
            ]);
            $this->refreshStatus(Debt::withoutGlobalScopes()->findOrFail($locked->debt_id));

            return $locked->refresh();
        });
    }

    /** Hapus hutang — hanya bila belum ada cicilan dibayar. Jurnal pencairan di-void. */
    public function delete(Debt $debt): void
    {
        DB::transaction(function () use ($debt) {
            $locked = Debt::withoutGlobalScopes()->lockForUpdate()->findOrFail($debt->id);
            if ($locked->installments()->where('status', 'lunas')->exists()) {
                throw ValidationException::withMessages(['debt' => 'Sudah ada cicilan dibayar. Batalkan pembayarannya dulu.']);
            }
            if ($locked->source_type) {
                throw ValidationException::withMessages(['debt' => 'Hutang ini dibuat otomatis (pembelian kredit / biaya operasional / transaksi beban) — batalkan dari sumbernya.']);
            }
            $journal = $locked->disbursement_journal_id ? JournalEntry::withoutGlobalScopes()->find($locked->disbursement_journal_id) : null;
            if ($journal && $journal->isPosted()) {
                $this->voidOwnJournal($journal, "Hapus hutang {$locked->debt_number}");
            }
            $locked->installments()->delete();
            $locked->delete();
        });
    }

    /** Sisa pokok belum dibayar. */
    public function outstanding(Debt $debt): float
    {
        return (float) $debt->installments()->where('status', 'belum')->sum('pokok');
    }

    private function refreshStatus(Debt $debt): void
    {
        $open = $debt->installments()->where('status', 'belum')->exists();
        $debt->update(['status' => $open ? 'aktif' : 'lunas']);
        // Sisa Biaya Operasional yang dibayar sebagian ikut berubah status.
        OperationalCostRequestService::syncFromDebt($debt);
    }

    private function cashAccount(Company $company, int $id, string $field): Account
    {
        if (! in_array($id, array_map('intval', Account::cashAccountIds($company->id)), true)) {
            throw ValidationException::withMessages([$field => 'Pilih rekening kas/bank.']);
        }

        return Account::withoutGlobalScopes()->findOrFail($id);
    }

    private function nextNumber(Company $company, CarbonInterface $date): string
    {
        return DocumentSequence::next(
            Debt::withoutGlobalScopes()->where('company_id', $company->id),
            'debt_number', 'HT' . $date->format('ym') . '-', 3,
        );
    }

    private function post(Company $company, CarbonInterface $date, string $docNumber, string $type, $source, string $description, int $userId, array $lines, ?string $buktiTfPath = null): JournalEntry
    {
        $total = (float) collect($lines)->sum('debit');

        return $this->journals->createEntryWithLines(
            company:          $company,
            date:             $date,
            entryDataFactory: fn (string $n): array => [
                'company_id'      => $company->id,
                'entry_number'    => $n,
                'entry_date'      => $date,
                'document_number' => $docNumber,
                'document_type'   => $type,
                'source_type'     => $source->getMorphClass(),
                'source_id'       => $source->id,
                'description'     => $description,
                'period_year'     => $date->year,
                'period_month'    => $date->month,
                'status'          => 'posted',
                'created_by'      => $userId,
                'posted_by'       => $userId,
                'posted_at'       => now(),
                'total_amount'    => $total,
                'bukti_tf_path'   => $buktiTfPath,
            ],
            linesFactory: fn (): array => $lines,
        );
    }
}
