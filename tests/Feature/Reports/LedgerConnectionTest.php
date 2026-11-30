<?php

namespace Tests\Feature\Reports;

use App\Filament\Pages\Reports\GeneralLedger;
use App\Filament\Pages\Reports\LedgerReconciliation;
use App\Models\Account;
use App\Models\Asset;
use App\Models\BusinessUnit;
use App\Models\Company;
use App\Models\Debt;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Accounting\AssetLedgerService;
use App\Services\Accounting\BalanceSheetService;
use App\Services\Accounting\DebtService;
use App\Services\Accounting\GeneralLedgerService;
use App\Services\Accounting\IncomeStatementService;
use App\Services\Accounting\InvoiceService;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\LedgerReconciliationService;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Laporan keuangan tersambung ke modul (masukan 2026-11-28):
 * aset & hutang lama masuk Neraca, piutang per lini, Laba Rugi dari–sampai bulan,
 * Buku Besar bertingkat, Rekonsiliasi menu vs buku besar.
 */
class LedgerConnectionTest extends TestCase
{
    private Company $company;
    private User $owner;
    private Account $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createTenant();
        $this->owner = $this->createTenantUser($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        Filament::setCurrentPanel('admin');
        $this->bank = Account::create(['company_id' => $this->company->id, 'code' => '111100-01', 'parent_code' => '111100', 'name' => 'Bank BCA',
            'category' => 'aset', 'normal_balance' => 'debit', 'role' => 'cash', 'is_active' => true]);
    }

    private function saldo(string $code): float
    {
        return (float) DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')->where('j.company_id', $this->company->id)
            ->where('j.status', 'posted')->where('j.document_type', '!=', 'pembalik')->where('a.code', $code)
            ->sum(DB::raw('l.debit - l.kredit'));
    }

    private function asset(array $attr = []): Asset
    {
        return Asset::create(array_merge([
            'company_id' => $this->company->id, 'asset_code' => 'DT-01', 'name' => 'Hino 500', 'type' => 'dump_truck',
            'purchase_date' => '2024-01-10', 'purchase_price' => 450_000_000, 'salvage_value' => 0, 'useful_life_months' => 96,
            'status' => 'aktif',
        ], $attr));
    }

    public function test_aset_lama_masuk_neraca_sebagai_saldo_awal(): void
    {
        $asset = $this->asset(['perolehan' => 'saldo_awal', 'akumulasi_awal' => 150_000_000]);

        $j = $asset->fresh()->perolehanJournal;
        $this->assertSame('AST-' . $asset->id, $j->document_number);
        $this->assertSame('saldo_awal', $j->document_type);
        $this->assertEquals(450_000_000, $this->saldo('112100'), 'Aset Tetap Armada');
        $this->assertEquals(-150_000_000, $this->saldo('112105'), 'Akumulasi penyusutan awal');
        $this->assertEquals(-300_000_000, $this->saldo('331500'), 'Ekuitas Saldo Awal');
        $this->assertTrue($j->lines->every(fn ($l) => $l->asset_id === null), 'tanpa asset_id → akumulasi penyusutan tidak dobel');

        $bs = app(BalanceSheetService::class)->getReport($this->company->id, (int) now()->year, (int) now()->month);
        $this->assertTrue($bs['isBalanced']);

        // Void manual dari Jurnal Umum ditolak.
        try {
            app(JournalService::class)->void($j, 'x');
            $this->fail('jurnal aset tidak boleh di-void manual');
        } catch (ValidationException) {
        }

        // Ubah harga → jurnal lama void, jurnal baru.
        $asset->update(['purchase_price' => 500_000_000]);
        $this->assertSame('void', $j->fresh()->status);
        $this->assertEquals(500_000_000, $this->saldo('112100'));
        $this->assertEquals(-350_000_000, $this->saldo('331500'));

        // Hapus aset → jurnal di-void, Neraca kembali nol.
        $asset->fresh()->delete();
        $this->assertEquals(0, $this->saldo('112100'));
        $this->assertEquals(0, $this->saldo('112105'));
    }

    public function test_aset_dibeli_tunai_dan_kredit(): void
    {
        $this->asset(['perolehan' => 'kas', 'perolehan_account_id' => $this->bank->id, 'purchase_date' => now()->toDateString()]);
        $this->assertEquals(450_000_000, $this->saldo('112100'));
        $this->assertEquals(-450_000_000, $this->saldo('111100-01'));

        $leasing = $this->postableAccount($this->company, '222100');
        $this->asset(['asset_code' => 'EX-01', 'type' => 'excavator', 'purchase_price' => 1_000_000_000, 'purchase_date' => now()->toDateString(),
            'perolehan' => 'hutang', 'perolehan_account_id' => $leasing->id, 'perolehan_dp' => 200_000_000, 'perolehan_dp_account_id' => $this->bank->id]);
        $this->assertEquals(1_450_000_000, $this->saldo('112100'));
        $this->assertEquals(-650_000_000, $this->saldo('111100-01'));
        $this->assertEquals(-800_000_000, $this->saldo('222100'));

        // Akumulasi awal hanya untuk aset lama.
        $this->expectException(ValidationException::class);
        $this->asset(['asset_code' => 'DT-09', 'perolehan' => 'kas', 'perolehan_account_id' => $this->bank->id, 'akumulasi_awal' => 1_000, 'purchase_date' => now()->toDateString()]);
    }

    public function test_aset_lama_tanpa_jurnal_dicatat_dari_rekonsiliasi(): void
    {
        $asset = $this->asset();   // data lama: tanpa cara perolehan → belum berjurnal
        $this->assertNull($asset->fresh()->perolehan_journal_id);

        $rec = app(LedgerReconciliationService::class)->build($this->company->id);
        $this->assertFalse($rec['ok']);
        $this->assertEquals(450_000_000, collect($rec['rows'])->firstWhere('group', 'Aset Tetap')['selisih']);
        $this->assertCount(1, $rec['unrecordedAssets']);

        Livewire::test(LedgerReconciliation::class)->assertSee('DT-01')->callAction('catat_aset');

        $this->assertSame('saldo_awal', $asset->fresh()->perolehan);
        $this->assertEquals(450_000_000, $this->saldo('112100'));
        $this->assertTrue(app(LedgerReconciliationService::class)->build($this->company->id)['ok']);
    }

    public function test_hutang_lama_dicatat_ke_neraca(): void
    {
        $data = ['jenis' => 'bank', 'kreditur' => 'Bank BRI', 'payable_account_id' => $this->postableAccount($this->company, '222110')->id,
            'pokok' => 200_000_000, 'bunga_pct' => 0, 'tenor_bulan' => 10, 'tanggal_mulai' => '2026-01-05', 'jatuh_tempo_pertama' => '2026-02-05'];

        $debt = app(DebtService::class)->create($this->company, $this->owner, $data + ['asal' => 'saldo_awal']);
        $this->assertSame('saldo_awal', $debt->asal);
        $this->assertEquals(-200_000_000, $this->saldo('222110'));
        $this->assertEquals(200_000_000, $this->saldo('331500'));
        $this->assertFalse(app(DebtService::class)->canRecordOpening($debt));

        // Hutang lama dari sebelum fitur ini (tanpa jurnal) → tombol Catat ke Neraca.
        $old = app(DebtService::class)->create($this->company, $this->owner, array_merge($data, ['kreditur' => 'Leasing X', 'pokok' => 50_000_000, 'tenor_bulan' => 5]));
        $this->assertSame('tercatat', $old->asal);
        $old->update(['asal' => null]);
        $this->assertTrue(app(DebtService::class)->canRecordOpening($old->fresh()));
        $this->assertCount(1, app(LedgerReconciliationService::class)->build($this->company->id)['unrecordedDebts']);

        app(DebtService::class)->recordOpening($old->fresh(), $this->owner);
        $this->assertEquals(-250_000_000, $this->saldo('222110'));

        // Hapus hutang → jurnal saldo awal di-void.
        app(DebtService::class)->delete($old->fresh());
        $this->assertEquals(-200_000_000, $this->saldo('222110'));
    }

    public function test_piutang_invoice_masuk_akun_per_lini(): void
    {
        $make = fn (string $bu, int $amount) => app(InvoiceService::class)->issue(
            $this->makeDraftInvoice($this->company, ['business_unit_code' => $bu, 'amount' => $amount]));

        $rent = $make('RENT', 10_000_000);
        $make('ARMD', 3_000_000);
        $make('RENT', 2_000_000);

        $this->assertEquals(12_000_000, $this->saldo('111200-RENT'));
        $this->assertEquals(3_000_000, $this->saldo('111200-ARMD'));
        $this->assertEquals(0, $this->saldo('111200'));
        $acc = Account::where('company_id', $this->company->id)->where('code', '111200-RENT')->first();
        $this->assertSame('Piutang Usaha — ' . BusinessUnit::find($rent->business_unit_id)->name, $acc->name);
        $this->assertTrue(app(LedgerReconciliationService::class)->build($this->company->id)['ok']);

        // Pembayaran mengurangi piutang lini yang sama.
        app(\App\Services\Accounting\PaymentService::class)->pay($rent->fresh(), $this->bank, 4_000_000, now());
        $this->assertEquals(8_000_000, $this->saldo('111200-RENT'));
    }

    public function test_laba_rugi_dari_sampai_bulan(): void
    {
        $rev = $this->postableAccount($this->company, '441100');
        foreach ([3 => 1_000_000, 4 => 2_000_000, 5 => 4_000_000] as $m => $amt) {
            $d = Carbon::create(2026, $m, 15);
            app(JournalService::class)->createEntryWithLines($this->company, $d, fn ($n) => [
                'company_id' => $this->company->id, 'entry_number' => $n, 'entry_date' => $d, 'document_type' => 'manual',
                'description' => 'x', 'period_year' => 2026, 'period_month' => $m, 'status' => 'posted',
                'created_by' => $this->owner->id, 'posted_by' => $this->owner->id, 'posted_at' => now(), 'total_amount' => $amt,
            ], fn () => [
                ['account_id' => $this->bank->id, 'debit' => $amt, 'kredit' => 0],
                ['account_id' => $rev->id, 'debit' => 0, 'kredit' => $amt],
            ]);
        }

        $is = app(IncomeStatementService::class);
        $this->assertEquals(7_000_000, $is->getReport($this->company->id, 2026, 5)['totalPendapatan'], 'Jan–Mei');
        $this->assertEquals(2_000_000, $is->getReport($this->company->id, 2026, 4, null, 4)['totalPendapatan'], 'April saja');
        $this->assertEquals(6_000_000, $is->getReport($this->company->id, 2026, 5, null, 4)['totalPendapatan'], 'Apr–Mei');
        $this->assertSame('1 April – 31 Mei 2026', \App\Support\ReportPeriod::range(2026, 5, 4));
        $this->assertSame([4, 5], \App\Support\ReportPeriod::normalizeRange(5, 4), 'dari > sampai ditukar');
    }

    public function test_buku_besar_bertingkat_induk_dan_sub_akun(): void
    {
        Account::create(['company_id' => $this->company->id, 'code' => '111100-02', 'parent_code' => '111100', 'name' => 'Bank Mandiri',
            'category' => 'aset', 'normal_balance' => 'debit', 'role' => 'cash', 'is_active' => true]);
        $mandiri = Account::where('company_id', $this->company->id)->where('code', '111100-02')->first();
        $modal = $this->postableAccount($this->company, '331100');
        $d = now();
        app(JournalService::class)->createEntryWithLines($this->company, $d, fn ($n) => [
            'company_id' => $this->company->id, 'entry_number' => $n, 'entry_date' => $d, 'document_type' => 'manual',
            'description' => 'Setor modal', 'period_year' => $d->year, 'period_month' => $d->month, 'status' => 'posted',
            'created_by' => $this->owner->id, 'posted_by' => $this->owner->id, 'posted_at' => now(), 'total_amount' => 5_000_000,
        ], fn () => [
            ['account_id' => $this->bank->id, 'debit' => 3_000_000, 'kredit' => 0],
            ['account_id' => $mandiri->id, 'debit' => 2_000_000, 'kredit' => 0],
            ['account_id' => $modal->id, 'debit' => 0, 'kredit' => 5_000_000],
        ]);

        $parent = Account::where('company_id', $this->company->id)->where('code', '111100')->first();
        $gl = app(GeneralLedgerService::class)->build($this->company->id, $d->copy()->startOfMonth(), $d->copy()->endOfMonth(), $parent->id);
        $tree = collect($gl['tree']);
        $this->assertSame(['group', 'account', 'account'], $tree->pluck('type')->all());
        $this->assertEquals(5_000_000, $tree[0]['closing'], 'total induk = Σ sub-akun');
        $this->assertSame(1, $tree[1]['depth']);

        Livewire::test(GeneralLedger::class)->assertSee('Bank Mandiri')->assertSee('sub-akun');
    }
}
