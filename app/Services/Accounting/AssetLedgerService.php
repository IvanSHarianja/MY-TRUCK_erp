<?php

namespace App\Services\Accounting;

use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\Asset;
use App\Models\BusinessUnit;
use App\Models\Company;
use App\Models\JournalEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Jurnal PEROLEHAN aset tetap (AST-{id}) — audit laporan keuangan 2026-11-28.
 *
 * Dulu menu Armada & Alat Berat hanya menyimpan data aset: Neraca tidak memuat
 * Aset Tetap, sementara jurnal penyusutan terus mengurangi akumulasi → nilai
 * buku di Neraca minus. Sekarang setiap aset ber-harga punya satu jurnal:
 *
 *   saldo_awal (aset lama)  Dr Aset Tetap (harga)  / Cr Akumulasi (akumulasi awal)
 *                                                  / Cr Ekuitas Saldo Awal (sisanya)
 *   kas (beli tunai)        Dr Aset Tetap          / Cr Kas/Bank
 *   hutang (kredit/leasing) Dr Aset Tetap          / Cr Kas (uang muka, opsional)
 *                                                  / Cr Akun Hutang (sisanya)
 *
 * Baris jurnal SENGAJA tidak diberi asset_id: penyusutan (DepreciationService)
 * menghitung akumulasi per aset = akumulasi_awal + baris ber-asset_id; bila baris
 * akumulasi awal ikut ber-asset_id, akumulasi terhitung dua kali. Aset dikenali
 * lewat source jurnal (Asset) & No. Bukti AST-{id}.
 *
 * Aset diubah (harga, jenis, akun, cara perolehan) → jurnal lama di-void, jurnal
 * baru dibuat. Aset dihapus → jurnal di-void.
 */
class AssetLedgerService
{
    public const PEROLEHAN = [
        'saldo_awal' => 'Aset lama (sudah dimiliki sebelum memakai MY-TRUCK)',
        'kas'        => 'Dibeli tunai dari rekening',
        'hutang'     => 'Dibeli kredit / leasing',
    ];

    /** Field aset yang mengubah isi jurnal perolehan. */
    public const LEDGER_FIELDS = [
        'perolehan', 'perolehan_account_id', 'perolehan_dp', 'perolehan_dp_account_id',
        'purchase_price', 'akumulasi_awal', 'type', 'account_id', 'purchase_date',
    ];

    /** True selama service ini me-void jurnalnya sendiri (void manual dari Jurnal Umum ditolak). */
    public static bool $voiding = false;

    public function __construct(private JournalService $journals, private OpeningBalanceService $opening) {}

    public function fixedAssetAccount(Asset $asset): ?Account
    {
        if ($asset->account_id) {
            $acc = Account::withoutGlobalScopes()->where('company_id', $asset->company_id)->find($asset->account_id);
            if ($acc && $acc->isPostable() && $acc->category === 'aset' && $acc->normal_balance === 'debit') {
                return $acc;
            }
        }

        return match ($asset->type) {
            'dump_truck', 'excavator', 'bulldozer', 'wheel_loader' => Account::findByRoleOrCode(AccountRole::FixedAssetArmada, '112100', $asset->company_id),
            'kendaraan_operasional' => Account::findByRoleOrCode(AccountRole::FixedAssetKendaraan, '112120', $asset->company_id),
            default => Account::findByRoleOrCode(AccountRole::FixedAssetKantor, '112110', $asset->company_id),
        };
    }

    /** Sama dengan akun akumulasi yang dipakai DepreciationService. */
    public function akumulasiAccount(Asset $asset): ?Account
    {
        $role = match ($asset->defaultAkumulasiCode()) {
            '112105' => AccountRole::AkumulasiArmada,
            '112125' => AccountRole::AkumulasiKendaraan,
            default  => AccountRole::AkumulasiKantor,
        };

        return Account::findByRoleOrCode($role, $asset->defaultAkumulasiCode(), $asset->company_id);
    }

    /** Jurnal perolehan aktif (posted) milik aset, atau null. */
    public function journalOf(Asset $asset): ?JournalEntry
    {
        if (! $asset->perolehan_journal_id) {
            return null;
        }
        $j = JournalEntry::withoutGlobalScopes()->find($asset->perolehan_journal_id);

        return $j && $j->isPosted() ? $j : null;
    }

    /**
     * Susun isi jurnal perolehan. Melempar ValidationException bila isian kurang.
     *
     * @return array{date: Carbon, type: string, description: string, lines: list<array<string, mixed>>}
     */
    public function plan(Asset $asset): array
    {
        $company = Company::withoutGlobalScopes()->findOrFail($asset->company_id);
        $price = round((float) $asset->purchase_price);
        $akum = round((float) $asset->akumulasi_awal);
        $label = "[{$asset->asset_code}] {$asset->name}";

        $fixed = $this->fixedAssetAccount($asset)
            ?? throw ValidationException::withMessages(['account_id' => 'Akun Aset Tetap untuk jenis aset ini tidak ditemukan di Daftar Akun.']);
        $lines = [['account_id' => $fixed->id, 'description' => "{$label} — harga perolehan", 'debit' => $price, 'kredit' => 0]];

        $mode = (string) $asset->perolehan;
        if ($mode !== 'saldo_awal' && $akum > 0) {
            throw ValidationException::withMessages(['akumulasi_awal' => 'Akumulasi penyusutan awal hanya untuk aset lama (cara perolehan "Aset lama"). Aset yang baru dibeli: isi 0.']);
        }
        if ($akum > $price) {
            throw ValidationException::withMessages(['akumulasi_awal' => 'Akumulasi penyusutan awal tidak boleh melebihi harga beli.']);
        }

        if ($mode === 'saldo_awal') {
            if ($akum > 0) {
                $akAcc = $this->akumulasiAccount($asset)
                    ?? throw ValidationException::withMessages(['akumulasi_awal' => 'Akun Akumulasi Penyusutan untuk jenis aset ini tidak ditemukan.']);
                $lines[] = ['account_id' => $akAcc->id, 'description' => "{$label} — akumulasi penyusutan s/d mulai MY-TRUCK", 'debit' => 0, 'kredit' => $akum];
            }
            if ($price - $akum > 0) {
                $lines[] = ['account_id' => $this->opening->equityAccount($company->id)->id, 'description' => "{$label} — saldo awal aset", 'debit' => 0, 'kredit' => $price - $akum];
            }
            $date = $this->opening->date($company, $asset->purchase_date, $asset->created_at);

            return ['date' => $date, 'type' => 'saldo_awal', 'description' => "Saldo awal aset {$label}", 'lines' => $lines];
        }

        $date = Carbon::parse($asset->purchase_date ?? today());
        $this->journals->assertPeriodOpen($company, $date->year, $date->month);

        if ($mode === 'kas') {
            $cash = $this->cash($company, (int) $asset->perolehan_account_id, 'perolehan_account_id');
            $lines[] = ['account_id' => $cash->id, 'description' => "Pembelian {$label}", 'debit' => 0, 'kredit' => $price];

            return ['date' => $date, 'type' => 'jual_beli', 'description' => "Pembelian aset {$label}", 'lines' => $lines];
        }

        if ($mode === 'hutang') {
            $payable = Account::withoutGlobalScopes()->where('company_id', $company->id)->find($asset->perolehan_account_id);
            if (! $payable || $payable->category !== 'kewajiban' || ! $payable->isPostable()) {
                throw ValidationException::withMessages(['perolehan_account_id' => 'Pilih akun hutang (Utang Leasing / Utang Bank / Utang Vendor).']);
            }
            $dp = round((float) $asset->perolehan_dp);
            if ($dp < 0 || $dp >= $price) {
                throw ValidationException::withMessages(['perolehan_dp' => 'Uang muka harus 0 sampai kurang dari harga beli.']);
            }
            if ($dp > 0) {
                $cash = $this->cash($company, (int) $asset->perolehan_dp_account_id, 'perolehan_dp_account_id');
                $lines[] = ['account_id' => $cash->id, 'description' => "Uang muka {$label}", 'debit' => 0, 'kredit' => $dp];
            }
            $lines[] = ['account_id' => $payable->id, 'description' => "Hutang pembelian {$label}", 'debit' => 0, 'kredit' => $price - $dp];

            return ['date' => $date, 'type' => 'jual_beli', 'description' => "Pembelian kredit aset {$label}", 'lines' => $lines];
        }

        throw ValidationException::withMessages(['perolehan' => 'Pilih cara perolehan aset.']);
    }

    /**
     * Samakan jurnal perolehan dengan data aset. Tanpa cara perolehan / harga 0
     * → tidak ada jurnal (jurnal lama di-void).
     */
    public function sync(Asset $asset): ?JournalEntry
    {
        return DB::transaction(function () use ($asset) {
            $existing = $this->journalOf($asset);
            $wanted = ($asset->perolehan && (float) $asset->purchase_price > 0) ? $this->plan($asset) : null;

            if ($existing && $wanted && $this->sameContent($existing, $wanted)) {
                return $existing;
            }
            if ($existing) {
                $this->voidOwn($existing, "Data aset {$asset->asset_code} diubah");
            }
            $journal = $wanted ? $this->post($asset, $wanted) : null;
            DB::table('assets')->where('id', $asset->id)->update(['perolehan_journal_id' => $journal?->id]);
            $asset->perolehan_journal_id = $journal?->id;

            return $journal;
        });
    }

    /** Aset dihapus → jurnal perolehannya di-void. */
    public function remove(Asset $asset): void
    {
        if ($j = $this->journalOf($asset)) {
            $this->voidOwn($j, "Aset {$asset->asset_code} dihapus");
        }
    }

    /**
     * Aset ber-harga yang belum punya jurnal perolehan (data sebelum fitur ini).
     *
     * @return \Illuminate\Support\Collection<int, Asset>
     */
    public function unrecorded(int $companyId)
    {
        return Asset::withoutGlobalScopes()->where('company_id', $companyId)
            ->where('purchase_price', '>', 0)
            ->where(fn ($q) => $q->whereNull('perolehan_journal_id')
                ->orWhereNotIn('perolehan_journal_id', JournalEntry::withoutGlobalScopes()->select('id')->where('status', 'posted')))
            ->orderBy('asset_code')->get();
    }

    /**
     * Catat aset lama (belum berjurnal) sebagai SALDO AWAL. Dipakai tombol di
     * Rekonsiliasi Buku Besar & command aset:catat-saldo-awal.
     *
     * @return array{posted: list<string>, errors: array<string, string>}
     */
    public function recordOpening(int $companyId, ?array $assetIds = null): array
    {
        $posted = [];
        $errors = [];
        foreach ($this->unrecorded($companyId) as $asset) {
            if ($assetIds !== null && ! in_array($asset->id, $assetIds, true)) {
                continue;
            }
            try {
                DB::transaction(function () use ($asset) {
                    if (! $asset->perolehan) {
                        DB::table('assets')->where('id', $asset->id)->update(['perolehan' => 'saldo_awal']);
                        $asset->perolehan = 'saldo_awal';
                    }
                    $this->sync($asset);
                });
                $posted[] = $asset->asset_code;
            } catch (ValidationException $e) {
                $errors[$asset->asset_code] = collect($e->errors())->flatten()->first();
            }
        }

        return compact('posted', 'errors');
    }

    private function post(Asset $asset, array $plan): JournalEntry
    {
        $company = Company::withoutGlobalScopes()->findOrFail($asset->company_id);
        $bu = BusinessUnit::withoutGlobalScopes()->where('company_id', $company->id)->where('code', $asset->defaultBusinessUnitCode())->value('id');
        $date = $plan['date'];
        $userId = Auth::id() ?? $company->users()->value('users.id') ?? 1;

        return $this->journals->createEntryWithLines(
            company: $company,
            date: $date,
            entryDataFactory: fn (string $n): array => [
                'company_id'       => $company->id,
                'entry_number'     => $n,
                'entry_date'       => $date,
                'document_number'  => "AST-{$asset->id}",
                'document_type'    => $plan['type'],
                'source_type'      => $asset->getMorphClass(),
                'source_id'        => $asset->id,
                'business_unit_id' => $bu,
                'description'      => $plan['description'],
                'period_year'      => $date->year,
                'period_month'     => $date->month,
                'status'           => 'posted',
                'created_by'       => $userId,
                'posted_by'        => $userId,
                'posted_at'        => now(),
                'total_amount'     => (float) collect($plan['lines'])->sum('debit'),
            ],
            linesFactory: fn (): array => $plan['lines'],
        );
    }

    private function sameContent(JournalEntry $j, array $plan): bool
    {
        // Keterangan tidak dibandingkan: ganti nama aset tidak perlu jurnal baru.
        $have = $j->lines()->orderBy('id')->get()->map(fn ($l) => [(int) $l->account_id, round((float) $l->debit), round((float) $l->kredit)])->all();
        $want = collect($plan['lines'])->map(fn ($l) => [(int) $l['account_id'], round((float) $l['debit']), round((float) $l['kredit'])])->all();

        return $have === $want && $j->document_type === $plan['type']
            && Carbon::parse($j->entry_date)->toDateString() === $plan['date']->toDateString();
    }

    private function voidOwn(JournalEntry $j, string $reason): void
    {
        self::$voiding = true;
        try {
            $this->journals->void($j, $reason);
        } finally {
            self::$voiding = false;
        }
    }

    private function cash(Company $company, int $id, string $field): Account
    {
        if (! in_array($id, array_map('intval', Account::cashAccountIds($company->id)), true)) {
            throw ValidationException::withMessages([$field => 'Pilih rekening kas/bank.']);
        }

        return Account::withoutGlobalScopes()->findOrFail($id);
    }
}
