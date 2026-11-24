<?php

namespace Tests\Feature\Reports;

use App\Models\Account;
use App\Models\Asset;
use App\Models\BusinessUnit;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Accounting\AssetDepreciationReportService;
use App\Services\Accounting\BalanceSheetService;
use App\Services\Accounting\CashFlowService;
use App\Services\Accounting\EquityStatementService;
use App\Services\Accounting\IncomeStatementMatrixService;
use App\Services\Accounting\IncomeStatementService;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\YearEndClosingService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Audit laporan keuangan 2026-11-24 — gelombang 1 (angka yang salah). */
class FinancialReportAuditTest extends TestCase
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
        $this->bank = Account::create([
            'company_id' => $this->company->id, 'code' => '111100-01', 'parent_code' => '111100', 'name' => 'Bank BCA',
            'category' => 'aset', 'normal_balance' => 'debit', 'role' => 'cash', 'is_active' => true,
        ]);
    }

    private function acc(string $code): int
    {
        return $this->postableAccount($this->company, $code)->id;
    }

    /** @param array<int, array{0:int,1:float,2:float}> $lines [account_id, debit, kredit] */
    private function jurnal(string $date, array $lines, array $attrs = []): JournalEntry
    {
        return app(JournalService::class)->post($this->makeJournalEntry(
            $this->company,
            array_map(fn ($l) => ['account_id' => $l[0], 'debit' => $l[1], 'kredit' => $l[2]], $lines),
            $attrs,
            Carbon::parse($date),
        ));
    }

    // ── 1. Void di periode yang sudah tutup buku ────────────────────────

    public function test_void_jurnal_di_tahun_yang_sudah_ditutup_ditolak_sampai_buku_dibuka(): void
    {
        $inv = $this->jurnal('2025-12-10', [[$this->bank->id, 10_000_000, 0], [$this->acc('441100'), 0, 10_000_000]]);
        $closing = app(YearEndClosingService::class);
        $closing->close($this->company, 2025);

        try {
            app(JournalService::class)->void($inv->fresh(), 'salah input');
            $this->fail('void di periode tertutup harus ditolak');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('sudah ditutup buku', collect($e->errors())->flatten()->first());
        }
        $this->assertEquals(10_000_000, app(IncomeStatementService::class)->getNetProfit($this->company->id, 2025));

        $closing->reopen($this->company, 2025, 'koreksi auditor');
        app(JournalService::class)->void($inv->fresh(), 'salah input');
        $this->assertSame('void', $inv->fresh()->status);
    }

    // ── 2. Laporan Perubahan Ekuitas ────────────────────────────────────

    public function test_perubahan_ekuitas_format_standar_dan_sama_dengan_neraca(): void
    {
        // 2025: saldo awal modal 100 jt, laba 20 jt, lalu tutup buku.
        $this->jurnal('2025-01-01', [[$this->bank->id, 100_000_000, 0], [$this->acc('331100'), 0, 100_000_000]], ['document_type' => 'saldo_awal']);
        $this->jurnal('2025-06-01', [[$this->bank->id, 20_000_000, 0], [$this->acc('441100'), 0, 20_000_000]]);
        app(YearEndClosingService::class)->close($this->company, 2025);

        // 2026: setoran 50 jt, prive 5 jt, laba 8 jt, posting ke akun ekuitas lain (331400) 3 jt.
        $this->jurnal('2026-02-01', [[$this->bank->id, 50_000_000, 0], [$this->acc('331100'), 0, 50_000_000]]);
        $this->jurnal('2026-03-01', [[$this->acc('331200'), 5_000_000, 0], [$this->bank->id, 0, 5_000_000]]);
        $this->jurnal('2026-04-01', [[$this->bank->id, 8_000_000, 0], [$this->acc('441100'), 0, 8_000_000]]);
        $this->jurnal('2026-05-01', [[$this->bank->id, 3_000_000, 0], [$this->acc('331400'), 0, 3_000_000]]);

        $r = app(EquityStatementService::class)->getReport($this->company->id, 2026, null);
        $this->assertEquals(120_000_000, $r['saldoAwal'], 'ekuitas 31 Des 2025 = modal 100 + laba 20');
        $this->assertEquals(50_000_000, $r['setoranModal']);
        $this->assertEquals(5_000_000, $r['prive']);
        $this->assertEquals(3_000_000, $r['mutasiLain'], 'akun ekuitas lain ikut dihitung');
        $this->assertEquals(8_000_000, $r['labaPeriode']);
        $neraca = app(BalanceSheetService::class)->getReport($this->company->id, 2026, null);
        $this->assertEquals($neraca['totalEkuitas'], $r['totalEkuitas']);
        $this->assertEquals(176_000_000, $r['totalEkuitas']);
        $this->assertEquals(0, $r['selisih']);

        // Tahun yang sudah ditutup: laba tetap tampil (dulu 0).
        $r25 = app(EquityStatementService::class)->getReport($this->company->id, 2025, null);
        $this->assertEquals(20_000_000, $r25['labaPeriode']);
        $this->assertEquals(100_000_000, $r25['saldoAwalJurnal']);
        $this->assertEquals(120_000_000, $r25['totalEkuitas']);
        $this->assertEquals(0, $r25['selisih']);
    }

    // ── 3 & 4. Arus Kas ─────────────────────────────────────────────────

    public function test_arus_kas_setoran_modal_pendanaan_dan_cicilan_dibagi(): void
    {
        $this->jurnal('2026-03-01', [[$this->bank->id, 500_000_000, 0], [$this->acc('331100'), 0, 500_000_000]]);
        // Cicilan: pokok 9 jt (Utang Bank) + bunga 1 jt / Kas 10 jt.
        $this->jurnal('2026-03-10', [[$this->acc('222110'), 9_000_000, 0], [$this->acc('552700'), 1_000_000, 0], [$this->bank->id, 0, 10_000_000]]);
        // Transfer antar rekening + biaya admin 6.500.
        $mandiri = Account::create([
            'company_id' => $this->company->id, 'code' => '111100-02', 'parent_code' => '111100', 'name' => 'Bank Mandiri',
            'category' => 'aset', 'normal_balance' => 'debit', 'role' => 'cash', 'is_active' => true,
        ]);
        $this->jurnal('2026-03-15', [[$mandiri->id, 1_000_000, 0], [$this->acc('552500'), 6_500, 0], [$this->bank->id, 0, 1_006_500]]);

        $c = app(CashFlowService::class)->getReport($this->company->id, 2026, 3);
        $this->assertEquals(500_000_000, $c['kasMasukPendanaan'], 'setoran modal = pendanaan');
        $this->assertEquals(0, $c['kasMasukOperasi']);
        $this->assertEquals(9_000_000, $c['kasKeluarPendanaan'], 'pokok cicilan');
        $this->assertEquals(1_000_000 + 6_500, $c['kasKeluarOperasi'], 'bunga + biaya admin saja, bukan transfer bruto');
        $this->assertEquals($c['saldoAwal'] + $c['kenaikanBersih'], $c['saldoAkhir']);
        $this->assertEquals(500_000_000 - 10_000_000 - 6_500, $c['saldoAkhir']);
    }

    // ── 5. Laba Rugi per Lini dengan lini nonaktif ──────────────────────

    public function test_laba_rugi_per_lini_tetap_jalan_dengan_lini_nonaktif(): void
    {
        $bong = BusinessUnit::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'BONG')->first();
        $this->jurnal('2026-04-01', [[$this->bank->id, 7_000_000, 0], [$this->acc('441400'), 0, 7_000_000]], ['business_unit_id' => $bong->id]);
        $bong->update(['is_active' => false]);

        $r = app(IncomeStatementMatrixService::class)->getReport($this->company->id, 2026, null);
        $this->assertContains($bong->id, $r['columns']);
        $this->assertEquals(7_000_000, $r['revenuePerLini'][$bong->id]);
        $this->assertEquals(app(IncomeStatementService::class)->getReport($this->company->id, 2026)['totalPendapatan'], array_sum($r['revenuePerLini']));
    }

    // ── 6. Laporan penyusutan tanggal lampau ────────────────────────────

    public function test_laporan_penyusutan_per_tanggal_lampau(): void
    {
        Asset::create(['company_id' => $this->company->id, 'asset_code' => 'DT-26', 'name' => 'Truk Baru', 'type' => 'dump_truck',
            'purchase_date' => '2026-06-01', 'purchase_price' => 500_000_000, 'salvage_value' => 0, 'useful_life_months' => 96, 'status' => 'aktif']);
        $lama = Asset::create(['company_id' => $this->company->id, 'asset_code' => 'DT-20', 'name' => 'Truk Lama', 'type' => 'dump_truck',
            'purchase_date' => '2020-01-01', 'purchase_price' => 300_000_000, 'salvage_value' => 0, 'useful_life_months' => 96, 'status' => 'aktif']);

        // Penyusutan Feb 2026 3 jt lalu di-void: tidak boleh mengurangi akumulasi dua kali.
        $dep = app(JournalService::class)->post($this->makeJournalEntry($this->company, [
            ['account_id' => $this->acc('552100'), 'asset_id' => $lama->id, 'debit' => 3_000_000, 'kredit' => 0],
            ['account_id' => $this->acc('112105'), 'asset_id' => $lama->id, 'debit' => 0, 'kredit' => 3_000_000],
        ], [], Carbon::parse('2026-02-28')));
        app(JournalService::class)->void($dep, 'salah');

        $r = app(AssetDepreciationReportService::class)->getReport($this->company->id, 2026, 3);
        $codes = collect($r['rows'])->pluck('asset_code')->all();
        $this->assertNotContains('DT-26', $codes, 'aset yang dibeli Juni 2026 tidak ada di laporan Maret 2026');
        $row = collect($r['rows'])->firstWhere('asset_code', 'DT-20');
        $this->assertEqualsWithDelta((float) $lama->fresh()->akumulasi_awal, $row['akumulasi'], 0.01, 'void penyusutan = 0, bukan minus');
    }

    // ── Gelombang 2: Laba Rugi bertingkat (SAK EMKM/ETAP) ───────────────

    public function test_laba_rugi_bertingkat_dan_konsisten_di_semua_tampilan(): void
    {
        $armd = BusinessUnit::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'ARMD')->value('id');
        $truk = Asset::create(['company_id' => $this->company->id, 'asset_code' => 'DT-01', 'name' => 'Hino', 'type' => 'dump_truck',
            'purchase_date' => '2024-01-01', 'purchase_price' => 1, 'salvage_value' => 0, 'useful_life_months' => 96, 'status' => 'aktif']);

        $this->jurnal('2026-05-01', [[$this->bank->id, 100_000_000, 0], [$this->acc('441200'), 0, 100_000_000]], ['business_unit_id' => $armd]);  // usaha
        $this->jurnal('2026-05-02', [[$this->acc('551100'), 40_000_000, 0], [$this->bank->id, 0, 40_000_000]], ['business_unit_id' => $armd]);   // HPP
        $this->jurnal('2026-05-03', [[$this->acc('552200'), 20_000_000, 0], [$this->bank->id, 0, 20_000_000]]);                                   // operasional
        $this->jurnal('2026-05-04', [[$this->bank->id, 5_000_000, 0], [$this->acc('441900'), 0, 5_000_000]]);                                     // pendapatan lain
        $this->jurnal('2026-05-05', [[$this->acc('552700'), 3_000_000, 0], [$this->bank->id, 0, 3_000_000]]);                                     // bunga (lain-lain)
        $this->jurnal('2026-05-06', [[$this->acc('554100'), 2_000_000, 0], [$this->bank->id, 0, 2_000_000]]);                                     // PPh
        // Pendapatan yang ditandai unit (sebagian besar tidak ditandai).
        app(JournalService::class)->post($this->makeJournalEntry($this->company, [
            ['account_id' => $this->bank->id, 'debit' => 10_000_000, 'kredit' => 0],
            ['account_id' => $this->acc('441200'), 'asset_id' => $truk->id, 'debit' => 0, 'kredit' => 10_000_000],
        ], ['business_unit_id' => $armd], Carbon::parse('2026-05-07')));

        $r = app(IncomeStatementService::class)->getReport($this->company->id, 2026, 5);
        $this->assertEquals(110_000_000, $r['totalPendapatan'], 'pendapatan lain tidak menaikkan pendapatan usaha');
        $this->assertEquals(70_000_000, $r['labaKotor']);
        $this->assertEquals(20_000_000, $r['totalBebanOp'], 'bunga bukan beban operasional');
        $this->assertEquals(50_000_000, $r['labaUsaha']);
        $this->assertEquals(5_000_000, $r['totalPendapatanLain']);
        $this->assertEquals(3_000_000, $r['totalBebanLain']);
        $this->assertEquals(52_000_000, $r['labaSebelumPajak']);
        $this->assertEquals(2_000_000, $r['totalBebanPajak']);
        $this->assertEquals(50_000_000, $r['labaBersih']);

        // Per lini: laba bersih total sama dengan ringkasan.
        $mx = app(IncomeStatementMatrixService::class)->getReport($this->company->id, 2026, 5);
        $this->assertEquals(50_000_000, $mx['totalLabaBersih']);
        $this->assertEquals(5_000_000 - 3_000_000 - 2_000_000, $mx['totalLain']);

        // Per unit: baris "tidak ditandai unit" menjembatani ke laba perusahaan; filter → total ikut filter.
        $u = app(\App\Services\Accounting\IncomeStatementByAssetService::class)->getReport($this->company->id, 2026, 5);
        $this->assertEquals(50_000_000, $u['labaPerusahaan']);
        $this->assertEquals(50_000_000, $u['totals']['laba_bersih'] + $u['untagged']['laba_bersih']);
        $f = \App\Services\Accounting\IncomeStatementByAssetService::applyFilters($u, 'excavator');
        $this->assertSame([], $f['assets']);
        $this->assertEquals(0, $f['totals']['revenue'], 'total ikut filter jenis');
        $this->assertTrue($f['filtered']);

        // Neraca tetap balance dengan laba bersih yang sama.
        $bs = app(BalanceSheetService::class)->getReport($this->company->id, 2026, 5);
        $this->assertTrue($bs['isBalanced']);
        $this->assertEquals(50_000_000, $bs['labaBerjalan']);
    }

    public function test_judul_periode_menyebut_cakupan(): void
    {
        $this->assertSame('1 Januari – 30 November 2026', \App\Support\ReportPeriod::range(2026, 11));
        $this->assertSame('Bulan November 2026', \App\Support\ReportPeriod::month(2026, 11));
        $this->assertSame('Per 30 November 2026', \App\Support\ReportPeriod::asOf(2026, 11));
        $this->assertSame('1 Januari – 31 Desember 2026', \App\Support\ReportPeriod::range(2026, null));
    }

    // ── Gelombang 3: penyajian Neraca ───────────────────────────────────

    public function test_neraca_cerukan_dan_uang_muka_aset_disajikan_terpisah(): void
    {
        $mandiri = Account::create([
            'company_id' => $this->company->id, 'code' => '111100-02', 'parent_code' => '111100', 'name' => 'Bank Mandiri',
            'category' => 'aset', 'normal_balance' => 'debit', 'role' => 'cash', 'is_active' => true,
        ]);
        $this->jurnal('2026-01-01', [[$this->bank->id, 50_000_000, 0], [$this->acc('331100'), 0, 50_000_000]], ['document_type' => 'saldo_awal']);
        // Mandiri minus 4 jt (cerukan), uang muka beli excavator 20 jt.
        $this->jurnal('2026-02-01', [[$this->acc('552500'), 4_000_000, 0], [$mandiri->id, 0, 4_000_000]]);
        $this->jurnal('2026-02-02', [[$this->acc('113100'), 20_000_000, 0], [$this->bank->id, 0, 20_000_000]]);

        $b = app(BalanceSheetService::class)->getReport($this->company->id, 2026, 2);
        $this->assertTrue($b['isBalanced']);
        $this->assertFalse($b['asetLancar']->contains('account_id', $mandiri->id), 'rekening minus tidak tampil sebagai aset negatif');
        $cer = $b['kwjbLancar']->firstWhere('account_id', $mandiri->id);
        $this->assertNotNull($cer);
        $this->assertEquals(4_000_000, $cer->nilai);
        $this->assertStringContainsString('Cerukan', $cer->name);
        $this->assertEquals(30_000_000, $b['totalAsetLancar']);
        $this->assertEquals(20_000_000, $b['totalAsetTidakLancarLain']);
        $this->assertEquals(0, $b['totalAsetTetap'], 'uang muka bukan aset tetap');
        $this->assertEquals(50_000_000, $b['totalAset']);
        $this->assertEquals(4_000_000 + 46_000_000, $b['totalPasiva']);

        // Arus Kas tetap: saldo akhir kas = BCA 30 jt − Mandiri 4 jt.
        $this->assertEquals(26_000_000, app(CashFlowService::class)->getReport($this->company->id, 2026, 2)['saldoAkhir']);
    }

    public function test_akun_ikhtisar_hanya_untuk_jurnal_tutup_buku(): void
    {
        $this->expectException(ValidationException::class);
        $this->jurnal('2026-12-31', [[$this->acc('441100'), 1_000_000, 0], [$this->acc('959000'), 0, 1_000_000]]);
    }
}
