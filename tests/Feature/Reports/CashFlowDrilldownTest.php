<?php

namespace Tests\Feature\Reports;

use App\Filament\Pages\Reports\CashFlow;
use App\Filament\Pages\Reports\CashFlowLak;
use App\Filament\Resources\JournalEntries\Pages\ListJournalEntries;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Accounting\CashFlowLakService;
use App\Services\Accounting\CashFlowService;
use App\Services\Accounting\JournalService;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Masukan 2026-11-28: klik nominal Arus Kas → daftar transaksinya;
 * penanda jurnal yang menunggu persetujuan Owner di Jurnal Umum.
 */
class CashFlowDrilldownTest extends TestCase
{
    private Company $company;
    private User $owner;
    private Account $bank;
    private Account $bank2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createTenant();
        $this->owner = $this->createTenantUser($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        Filament::setCurrentPanel('admin');
        $mk = fn ($code, $name) => Account::create(['company_id' => $this->company->id, 'code' => $code, 'parent_code' => '111100', 'name' => $name,
            'category' => 'aset', 'normal_balance' => 'debit', 'role' => 'cash', 'is_active' => true]);
        $this->bank = $mk('111100-01', 'Bank BCA');
        $this->bank2 = $mk('111100-02', 'Bank Mandiri');
    }

    private function jurnal(string $desc, array $lines, string $status = 'posted', string $type = 'manual'): JournalEntry
    {
        $d = Carbon::create(2026, 11, 10);

        return app(JournalService::class)->createEntryWithLines($this->company, $d, fn ($n) => [
            'company_id' => $this->company->id, 'entry_number' => $n, 'entry_date' => $d, 'document_type' => $type,
            'document_number' => 'BKK-' . random_int(100, 999), 'description' => $desc, 'period_year' => 2026, 'period_month' => 11,
            'status' => $status, 'created_by' => $this->owner->id, 'posted_by' => $this->owner->id, 'posted_at' => now(),
            'total_amount' => collect($lines)->sum('debit'),
        ], fn () => $lines);
    }

    public function test_rincian_nominal_arus_kas_sama_dengan_laporan(): void
    {
        $bbm = $this->postableAccount($this->company, '551100');
        $bunga = $this->postableAccount($this->company, '552700');
        $utang = $this->postableAccount($this->company, '222110');
        $this->jurnal('Solar DT-01', [
            ['account_id' => $bbm->id, 'debit' => 1_500_000, 'kredit' => 0],
            ['account_id' => $this->bank->id, 'debit' => 0, 'kredit' => 1_500_000],
        ]);
        // Cicilan: pokok (pendanaan) + bunga (operasi) dalam satu jurnal → dibagi.
        $this->jurnal('Cicilan bank', [
            ['account_id' => $utang->id, 'debit' => 4_000_000, 'kredit' => 0],
            ['account_id' => $bunga->id, 'debit' => 500_000, 'kredit' => 0],
            ['account_id' => $this->bank->id, 'debit' => 0, 'kredit' => 4_500_000],
        ]);
        // Transfer antar rekening — bukan arus kas.
        $this->jurnal('Pindah dana', [
            ['account_id' => $this->bank2->id, 'debit' => 9_000_000, 'kredit' => 0],
            ['account_id' => $this->bank->id, 'debit' => 0, 'kredit' => 9_000_000],
        ]);

        $svc = app(CashFlowService::class);
        $report = $svc->getReport($this->company->id, 2026, 11);
        $op = $svc->details($this->company->id, 2026, 11, 'operasi', 'out');
        $this->assertEquals($report['kasKeluarOperasi'], array_sum(array_column($op, 'amount')));
        $this->assertEquals(2_000_000, $report['kasKeluarOperasi']);
        $this->assertSame(['Solar DT-01', 'Cicilan bank'], array_column($op, 'description'));
        $this->assertStringContainsString('552700', $op[1]['account']);
        $this->assertEquals([4_000_000], array_column($svc->details($this->company->id, 2026, 11, 'pendanaan', 'out'), 'amount'));

        Livewire::test(CashFlow::class)
            ->set('dari', '2026-11-01')->set('sampai', '2026-11-30')
            ->assertSee('cf-klik', false)
            ->mountAction('rincian', ['sumber' => 'psak', 'kategori' => 'operasi', 'arah' => 'out', 'judul' => 'Kas Keluar Operasi'])
            ->assertActionMounted('rincian')
            ->assertMountedActionModalSee(['Solar DT-01', 'Cicilan bank', '2.000.000'])
            ->assertMountedActionModalDontSee('Pindah dana');

        // LAK: total pengeluaran = Σ rincian.
        $lak = app(CashFlowLakService::class);
        $lr = $lak->getReport($this->company->id, 2026, 11);
        $all = $lak->details($this->company->id, 2026, 11, 'pengeluaran');
        $unmapped = $lak->details($this->company->id, 2026, 11, 'tidak_terpetakan.out');
        $this->assertEquals($lr['totalPengeluaran'], round(array_sum(array_column($all, 'amount')), 2));
        $this->assertEquals($lr['tidakTerpetakan']['keluar'], round(array_sum(array_column($unmapped, 'amount')), 2));
        Livewire::test(CashFlowLak::class)
            ->set('dari', '2026-11-01')->set('sampai', '2026-11-30')
            ->mountAction('rincian', ['sumber' => 'lak', 'key' => 'pengeluaran', 'judul' => 'Total Pengeluaran'])
            ->assertMountedActionModalSee('Cicilan bank');
    }

    public function test_jurnal_umum_menandai_permintaan_persetujuan_owner(): void
    {
        $pending = $this->jurnal('Pindah dana ke Mandiri', [
            ['account_id' => $this->bank2->id, 'debit' => 2_000_000, 'kredit' => 0],
            ['account_id' => $this->bank->id, 'debit' => 0, 'kredit' => 2_000_000],
        ], 'draft');
        $biasa = $this->jurnal('Draft biasa', [
            ['account_id' => $this->postableAccount($this->company, '551100')->id, 'debit' => 100_000, 'kredit' => 0],
            ['account_id' => $this->bank->id, 'debit' => 0, 'kredit' => 100_000],
        ], 'draft');

        // Owner: langsung dibukakan tab "Perlu Persetujuan Anda" + banner.
        Livewire::test(ListJournalEntries::class)
            ->assertSet('activeTab', 'menunggu')
            ->assertSee('Perlu Persetujuan Anda')
            ->assertSee('menunggu persetujuan Anda')
            ->assertCanSeeTableRecords([$pending])
            ->assertCanNotSeeTableRecords([$biasa])
            ->set('activeTab', 'semua')
            ->assertCanSeeTableRecords([$pending, $biasa]);

        // Setelah disetujui, penanda hilang.
        app(JournalService::class)->post($pending->fresh());
        Livewire::test(ListJournalEntries::class)
            ->assertSet('activeTab', 'semua')
            ->assertDontSee('menunggu persetujuan Anda');
    }
}
