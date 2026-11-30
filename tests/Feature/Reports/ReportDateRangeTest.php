<?php

namespace Tests\Feature\Reports;

use App\Filament\Pages\Reports\BalanceSheet;
use App\Filament\Pages\Reports\EquityStatement;
use App\Filament\Pages\Reports\IncomeStatementUnified;
use App\Models\Account;
use App\Models\Company;
use App\Models\User;
use App\Services\Accounting\BalanceSheetService;
use App\Services\Accounting\CashFlowService;
use App\Services\Accounting\EquityStatementService;
use App\Services\Accounting\IncomeStatementService;
use App\Services\Accounting\JournalService;
use App\Support\DateRange;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/** Masukan 2026-11-28: laporan keuangan memakai filter "Dari tanggal – Sampai tanggal" seperti Buku Besar. */
class ReportDateRangeTest extends TestCase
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

        $rev = $this->postableAccount($this->company, '441100');
        $modal = $this->postableAccount($this->company, '331100');
        $this->jurnal('2026-10-30', $modal, 10_000_000, 'Setor modal');
        foreach (['2026-11-03' => 1_000_000, '2026-11-15' => 2_000_000, '2026-11-25' => 4_000_000] as $d => $amt) {
            $this->jurnal($d, $rev, $amt, "Sewa {$d}");
        }
    }

    private function jurnal(string $date, Account $lawan, int $amt, string $desc): void
    {
        $d = Carbon::parse($date);
        app(JournalService::class)->createEntryWithLines($this->company, $d, fn ($n) => [
            'company_id' => $this->company->id, 'entry_number' => $n, 'entry_date' => $d, 'document_type' => 'manual',
            'description' => $desc, 'period_year' => $d->year, 'period_month' => $d->month, 'status' => 'posted',
            'created_by' => $this->owner->id, 'posted_by' => $this->owner->id, 'posted_at' => now(), 'total_amount' => $amt,
        ], fn () => [
            ['account_id' => $this->bank->id, 'debit' => $amt, 'kredit' => 0],
            ['account_id' => $lawan->id, 'debit' => 0, 'kredit' => $amt],
        ]);
    }

    public function test_laporan_mengikuti_rentang_tanggal(): void
    {
        $range = new DateRange('2026-11-10', '2026-11-20');
        $c = $this->company->id;

        $is = app(IncomeStatementService::class)->getReport($c, 2026, null, null, null, $range);
        $this->assertEquals(2_000_000, $is['totalPendapatan'], 'hanya 15 Nov');

        $bs = app(BalanceSheetService::class)->getReport($c, 2026, null, Carbon::parse('2026-11-20'));
        $this->assertTrue($bs['isBalanced']);
        $this->assertEquals(13_000_000, $bs['totalAset'], 'modal 10 jt + sewa 3 Nov & 15 Nov');

        $eq = app(EquityStatementService::class)->getReport($c, 2026, null, $range);
        $this->assertEquals(11_000_000, $eq['saldoAwal'], 'ekuitas per 9 Nov');
        $this->assertEquals(2_000_000, $eq['labaPeriode']);
        $this->assertEquals(0, $eq['selisih']);

        $cf = app(CashFlowService::class)->getReport($c, 2026, null, $range);
        $this->assertEquals(11_000_000, $cf['saldoAwal']);
        $this->assertEquals(2_000_000, $cf['kasMasukOperasi']);
        $this->assertEquals(13_000_000, $cf['saldoAkhir']);
        $this->assertEquals(1, count(app(CashFlowService::class)->details($c, 2026, null, 'operasi', 'in', $range)));

        $this->assertSame('10 November 2026 – 20 November 2026', $range->label());
        $this->assertSame('Per 20 November 2026', $range->asOfLabel());
        $this->assertEquals(new DateRange('2026-11-20', '2026-11-10'), $range, 'tanggal terbalik ditukar');
    }

    public function test_halaman_dan_pdf_memakai_tanggal(): void
    {
        Livewire::test(IncomeStatementUnified::class)
            ->assertSee('Dari tanggal')->assertSee('Sampai tanggal')
            ->set('dari', '2026-11-01')->set('sampai', '2026-11-20')
            ->assertSee('1 November 2026 – 20 November 2026')
            ->assertSee('3.000.000');

        Livewire::test(BalanceSheet::class)
            ->assertSee('Per tanggal')->assertDontSee('Dari tanggal')
            ->set('sampai', '2026-11-30')
            ->assertSee('Per 30 November 2026');

        Livewire::test(EquityStatement::class)
            ->set('dari', '2026-11-01')->set('sampai', '2026-11-30')
            ->assertSee('1 November 2026 – 30 November 2026');

        $this->get(route('pdf.income-statement', ['tenant' => $this->company->slug, 'dari' => '2026-11-01', 'sampai' => '2026-11-20']))
            ->assertOk();
        $this->get(route('pdf.balance-sheet', ['tenant' => $this->company->slug, 'sampai' => '2026-11-20']))
            ->assertOk();
    }
}
