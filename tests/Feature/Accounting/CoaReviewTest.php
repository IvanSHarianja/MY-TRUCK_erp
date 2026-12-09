<?php

namespace Tests\Feature\Accounting;

use App\Enums\AccountRole;
use App\Filament\Resources\JournalEntries\Pages\ListJournalEntries;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\User;
use App\Services\Accounting\CoaReviewService;
use App\Services\Accounting\LedgerReconciliationService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * "Perlu Dicek COA" (masukan 2026-12-08): baris jurnal impor yang akunnya ditebak /
 * diparkir di Akun Penampung dibetulkan dari Jurnal Umum lewat jurnal reklasifikasi.
 */
class CoaReviewTest extends TestCase
{
    private Company $company;
    private User $owner;
    private CoaReviewService $svc;
    private Account $bank;
    private Account $pendapatan;
    private Account $piutang;
    private Account $penampung;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createTenant();
        $this->owner = $this->createTenantUser($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        Filament::setCurrentPanel('admin');
        $this->svc = app(CoaReviewService::class);

        $this->bank = Account::create(['company_id' => $this->company->id, 'code' => '111100-01', 'parent_code' => '111100', 'name' => 'Bank BCA',
            'category' => 'aset', 'normal_balance' => 'debit', 'role' => 'cash', 'is_active' => true]);
        $this->pendapatan = $this->postableAccount($this->company, '441200');
        $this->piutang = $this->postableAccount($this->company, '111200');
        $this->penampung = $this->svc->suspenseAccount($this->company->id);
    }

    /** Jurnal impor: D Piutang (tebakan) / K Penampung — seperti hasil migrasi LK. */
    private function imported(): JournalEntry
    {
        $entry = $this->makeJournalEntry($this->company, [
            ['account_id' => $this->piutang->id, 'debit' => 5_000_000, 'kredit' => 0, 'description' => 'Pendapatan atas tanah urug',
                'coa_review' => 'tebakan', 'coa_review_note' => 'Ditebak: debet bernama proyek'],
            ['account_id' => $this->penampung->id, 'debit' => 0, 'kredit' => 5_000_000, 'description' => 'Pendapatan atas tanah urug',
                'coa_review' => 'penampung', 'coa_review_note' => 'Akun kosong di Excel'],
        ], ['description' => 'Pendapatan atas tanah urug']);
        app(\App\Services\Accounting\JournalService::class)->post($entry);

        return $entry->fresh();
    }

    private function line(JournalEntry $e, string $review): JournalEntryLine
    {
        return $e->lines()->where('coa_review', $review)->sole();
    }

    public function test_akun_penampung_dibuat_sekali_dengan_peran(): void
    {
        $this->assertSame(CoaReviewService::SUSPENSE_CODE, $this->penampung->code);
        $this->assertSame(AccountRole::Suspense, $this->penampung->role);
        $this->assertSame($this->penampung->id, $this->svc->suspenseAccount($this->company->id)->id);
    }

    public function test_pindah_dari_penampung_lewat_jurnal_reklasifikasi(): void
    {
        $entry = $this->imported();
        $this->assertSame(1, $this->svc->pendingCount($this->company->id));
        $this->assertEquals(-5_000_000, $this->svc->suspenseBalance($this->company->id));

        $kor = $this->svc->resolve($this->line($entry, 'penampung'), $this->pendapatan, $this->owner);

        $this->assertNotNull($kor);
        $this->assertSame('posted', $kor->status);
        $this->assertTrue($kor->entry_date->isSameDay($entry->entry_date), 'koreksi di tanggal transaksi asal');
        $this->assertEquals(5_000_000, $kor->lines()->where('account_id', $this->penampung->id)->value('debit'));
        $this->assertEquals(5_000_000, $kor->lines()->where('account_id', $this->pendapatan->id)->value('kredit'));
        $this->assertEquals(0, $this->svc->suspenseBalance($this->company->id));
        // Jurnal asal tidak diubah.
        $this->assertSame($this->penampung->id, $this->line($entry, 'penampung')->account_id);
        $this->assertNotNull($this->line($entry, 'penampung')->coa_reviewed_at);
        $this->assertSame($kor->id, $this->line($entry, 'penampung')->coa_correction_entry_id);
        $this->assertSame(1, $this->svc->pendingCount($this->company->id), 'baris tebakan masih menunggu');
    }

    public function test_konfirmasi_tebakan_tanpa_jurnal_dan_tolak_penampung_atau_dobel(): void
    {
        $entry = $this->imported();
        $before = JournalEntry::count();

        $this->assertNull($this->svc->resolve($this->line($entry, 'tebakan'), $this->piutang, $this->owner));
        $this->assertSame($before, JournalEntry::count());

        $this->expectException(ValidationException::class);
        $this->svc->resolve($this->line($entry, 'penampung'), $this->penampung, $this->owner);
    }

    public function test_baris_yang_sudah_dicek_tidak_bisa_dicek_lagi(): void
    {
        $entry = $this->imported();
        $this->svc->resolve($this->line($entry, 'tebakan'), $this->piutang, $this->owner);

        $this->expectException(ValidationException::class);
        $this->svc->resolve($this->line($entry, 'tebakan'), $this->pendapatan, $this->owner);
    }

    public function test_tab_dan_aksi_cek_coa_di_jurnal_umum(): void
    {
        $entry = $this->imported();
        $penampung = $this->line($entry, 'penampung');
        $tebakan = $this->line($entry, 'tebakan');

        Livewire::test(ListJournalEntries::class)
            ->assertSet('activeTab', 'cek_coa')
            ->assertSee('Perlu Dicek COA')
            ->assertCanSeeTableRecords([$entry])
            ->assertActionVisible(TestAction::make('cek_coa')->table($entry))
            ->callAction(TestAction::make('cek_coa')->table($entry), data: [
                "akun_{$tebakan->id}" => $this->piutang->id,
                "akun_{$penampung->id}" => $this->pendapatan->id,
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(0, $this->svc->pendingCount($this->company->id));
        $this->assertEquals(0, $this->svc->suspenseBalance($this->company->id));
        Livewire::test(ListJournalEntries::class)->assertSet('activeTab', 'semua');
    }

    public function test_baris_dikosongkan_tetap_menunggu(): void
    {
        $entry = $this->imported();
        $tebakan = $this->line($entry, 'tebakan');
        $penampung = $this->line($entry, 'penampung');

        Livewire::test(ListJournalEntries::class)
            ->callAction(TestAction::make('cek_coa')->table($entry), data: [
                "akun_{$tebakan->id}" => $this->piutang->id,
                "akun_{$penampung->id}" => null,
            ]);

        $this->assertNotNull($tebakan->fresh()->coa_reviewed_at);
        $this->assertNull($penampung->fresh()->coa_reviewed_at);
    }

    public function test_tutup_buku_ditolak_dan_rekonsiliasi_menandai_penampung(): void
    {
        $this->imported();

        $row = collect(app(LedgerReconciliationService::class)->build($this->company->id)['rows'])
            ->firstWhere('label', 'Akun Penampung — Perlu Dicek (harus nol)');
        $this->assertEquals(5_000_000, $row['selisih']);

        try {
            $this->svc->assertClean($this->company->id, (int) now()->year);
            $this->fail('tutup buku seharusnya ditolak');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Perlu Dicek COA', collect($e->errors())->flatten()->implode(' '));
        }
    }
}
