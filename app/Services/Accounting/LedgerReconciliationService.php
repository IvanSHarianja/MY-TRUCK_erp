<?php

namespace App\Services\Accounting;

use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\Debt;
use Illuminate\Support\Facades\DB;

/**
 * Rekonsiliasi Buku Besar — angka di menu operasional dibanding saldo akunnya
 * di Buku Besar (audit 2026-11-28: Neraca tidak memuat aset & hutang yang ada
 * di menu). Selisih ≠ 0 = ada data menu yang belum / salah dijurnal.
 *
 * Saldo buku besar mengikuti aturan Neraca: jurnal posted, tanpa pembalik.
 */
class LedgerReconciliationService
{
    public function __construct(private AssetLedgerService $assets, private DebtService $debts) {}

    /**
     * @return array{rows: list<array{group: string, label: string, menu: float, ledger: float, selisih: float, hint: ?string}>,
     *   unrecordedAssets: \Illuminate\Support\Collection, unrecordedDebts: \Illuminate\Support\Collection, ok: bool}
     */
    public function build(int $companyId): array
    {
        $rows = [];
        $add = function (string $group, string $label, float $menu, float $ledger, ?string $hint = null) use (&$rows) {
            $rows[] = ['group' => $group, 'label' => $label, 'menu' => round($menu, 2), 'ledger' => round($ledger, 2),
                'selisih' => round($menu - $ledger, 2), 'hint' => abs($menu - $ledger) >= 1 ? $hint : null];
        };

        // === Aset tetap ===
        $fixedIds = Account::withoutGlobalScopes()->where('company_id', $companyId)->where('sub_category', 'aset_tetap')
            ->where('normal_balance', 'debit')->where(fn ($q) => $q->whereNull('role')->orWhere('role', '!=', AccountRole::PrepaidFixedAsset->value))
            ->pluck('id')->all();
        $akumIds = Account::withoutGlobalScopes()->where('company_id', $companyId)->where('sub_category', 'aset_tetap')
            ->where('normal_balance', 'kredit')->pluck('id')->all();
        $assetQ = DB::table('assets')->where('company_id', $companyId);
        $add('Aset Tetap', 'Harga perolehan (menu Armada & Alat Berat)', (float) (clone $assetQ)->sum('purchase_price'), $this->gl($companyId, $fixedIds),
            'Ada aset yang belum tercatat di Buku Besar — gunakan tombol "Catat aset lama ke Neraca" atau isi Cara Perolehan di form aset.');
        $akumMenu = (float) (clone $assetQ)->sum('akumulasi_awal') + -$this->gl($companyId, $akumIds, onlyAssetLines: true);
        $add('Aset Tetap', 'Akumulasi penyusutan (awal + jurnal penyusutan)', $akumMenu, -$this->gl($companyId, $akumIds),
            'Akumulasi penyusutan awal aset lama belum dijurnal — catat aset lama ke Neraca.');

        // === Persediaan ===
        foreach (['jual' => [AccountRole::InventoryMaterial, '111260', 'Persediaan material (stok × harga rata-rata)'],
            'sparepart' => [AccountRole::InventorySparepart, '111270', 'Persediaan sparepart (stok × harga rata-rata)']] as $jenis => [$role, $code, $label]) {
            $stok = (float) DB::table('materials')->where('company_id', $companyId)->where('jenis', $jenis)->sum(DB::raw('current_stock * current_mac'));
            $add('Persediaan', $label, $stok, $this->gl($companyId, $this->roleIds($companyId, $role, $code)),
                'Stok berubah tanpa jurnal (mis. penyesuaian stok manual) atau jurnal persediaan dibuat manual.');
        }

        // === Piutang usaha: per akun piutang (per lini) ===
        $recIds = $this->roleIds($companyId, AccountRole::ReceivableUsaha, '111200');
        $sisaPerAkun = DB::table('invoices')->where('company_id', $companyId)->whereNotIn('status', ['draft', 'void'])
            ->groupBy('receivable_account_id')->selectRaw('receivable_account_id a, SUM(amount - paid_amount) s')->pluck('s', 'a');
        $recAccounts = Account::withoutGlobalScopes()->whereIn('id', array_unique(array_merge($recIds, $sisaPerAkun->keys()->filter()->all())))->orderBy('code')->get();
        foreach ($recAccounts as $acc) {
            $add('Piutang Usaha', "Sisa invoice — [{$acc->code}] {$acc->name}", (float) ($sisaPerAkun[$acc->id] ?? 0), $this->gl($companyId, [$acc->id]),
                'Ada jurnal manual ke akun piutang, atau pembayaran/invoice dicatat di luar menu Tagihan & Piutang.');
        }

        // === Hutang: per akun hutang yang dipakai menu Hutang & Cicilan ===
        $perAkun = DB::table('debts as d')->join('debt_installments as i', 'i.debt_id', '=', 'd.id')
            ->where('d.company_id', $companyId)->where('i.status', 'belum')
            ->groupBy('d.payable_account_id')->selectRaw('d.payable_account_id a, SUM(i.pokok) s')->pluck('s', 'a');
        $usedPayables = DB::table('debts')->where('company_id', $companyId)->distinct()->pluck('payable_account_id');
        foreach (Account::withoutGlobalScopes()->whereIn('id', $usedPayables)->orderBy('code')->get() as $acc) {
            $add('Hutang', "Sisa pokok (menu Hutang & Cicilan) — [{$acc->code}] {$acc->name}", (float) ($perAkun[$acc->id] ?? 0), -$this->gl($companyId, [$acc->id]),
                'Hutang lama belum dicatat ke Neraca (buka hutangnya → "Catat ke Neraca"), atau akun ini juga dipakai jurnal lain di luar menu Hutang.');
        }

        // === Kasbon & uang muka proyek ===
        $kasbon = (float) DB::table('employee_advance_entries')->where('company_id', $companyId)
            ->sum(DB::raw("CASE WHEN jenis = 'kasbon' THEN amount ELSE -amount END"));
        $add('Lainnya', 'Sisa kasbon karyawan (menu Kasbon)', $kasbon, $this->gl($companyId, $this->roleIds($companyId, AccountRole::ReceivableKaryawan, '111280')),
            'Ada jurnal manual ke akun Piutang Karyawan di luar menu Kasbon.');
        $dp = (float) DB::table('projects')->where('company_id', $companyId)->sum(DB::raw('dp_diterima - COALESCE(dp_dipotong, 0)'));
        $add('Lainnya', 'Sisa uang muka proyek (menu Proyek)', $dp, -$this->gl($companyId, $this->roleIds($companyId, AccountRole::UangMukaProyek, '221170')),
            'Ada jurnal manual ke akun Uang Muka Proyek di luar menu Proyek.');

        // === Akun Penampung (impor histori): harus nol ===
        $suspense = Account::idsByRole(AccountRole::Suspense, $companyId);
        if ($suspense) {
            $add('Lainnya', 'Akun Penampung — Perlu Dicek (harus nol)', 0, $this->gl($companyId, $suspense),
                'Masih ada transaksi impor yang akunnya belum ditentukan — Jurnal Umum › tab Perlu Dicek COA › Cek COA.');
        }

        $unrecordedDebts = Debt::withoutGlobalScopes()->with(['payableAccount', 'disbursementJournal'])->where('company_id', $companyId)
            ->where('status', 'aktif')->orderBy('debt_number')->get()
            ->filter(fn (Debt $d) => $this->debts->canRecordOpening($d))->values();

        return [
            'rows'             => $rows,
            'unrecordedAssets' => $this->assets->unrecorded($companyId),
            'unrecordedDebts'  => $unrecordedDebts,
            'ok'               => collect($rows)->every(fn ($r) => abs($r['selisih']) < 1),
        ];
    }

    /** Saldo (debit − kredit) akun-akun ini menurut Buku Besar. */
    private function gl(int $companyId, array $accountIds, bool $onlyAssetLines = false): float
    {
        if ($accountIds === []) {
            return 0.0;
        }

        return (float) DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('j.company_id', $companyId)->where('j.status', 'posted')->where('j.document_type', '!=', 'pembalik')
            ->whereIn('l.account_id', $accountIds)
            ->when($onlyAssetLines, fn ($q) => $q->whereNotNull('l.asset_id'))
            ->sum(DB::raw('l.debit - l.kredit'));
    }

    private function roleIds(int $companyId, AccountRole $role, string $code): array
    {
        return array_values(array_unique(array_filter(array_merge(
            Account::idsByRole($role, $companyId),
            [Account::findPostableByCode($code, $companyId)?->id],
        ))));
    }
}
