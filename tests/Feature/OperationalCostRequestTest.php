<?php

namespace Tests\Feature;

use App\Filament\Pages\Reports\DailyReport;
use App\Filament\Resources\ArmadaContracts\Pages\EditArmadaContract;
use App\Filament\Resources\ArmadaContracts\RelationManagers\RitLogsRelationManager;
use App\Filament\Resources\OperationalCosts\OperationalCostResource;
use App\Filament\Resources\OperationalCosts\Pages\ListOperationalCosts;
use App\Models\Account;
use App\Models\ArmadaContract;
use App\Models\Asset;
use App\Models\Company;
use App\Models\Debt;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\OperationalCostRequest;
use App\Models\RitLog;
use App\Models\User;
use App\Services\Accounting\IncomeStatementByAssetService;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\OperationalCostRequestService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** Biaya dari log harian → pengajuan ke keuangan → bayar (masukan 2026-11-23). */
class OperationalCostRequestTest extends TestCase
{
    private Company $company;
    private User $owner;
    private Asset $truck;
    private Employee $budi;
    private ArmadaContract $contract;
    private Account $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createTenant();
        $this->owner = $this->createTenantUser($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        Filament::setCurrentPanel('admin');
        $this->bank = Account::create([
            'company_id' => $this->company->id, 'code' => '111100-01', 'parent_code' => '111100', 'name' => 'Bank BCA',
            'category' => 'aset', 'normal_balance' => 'debit', 'role' => 'cash', 'is_active' => true,
        ]);
        $this->truck = Asset::create(['company_id' => $this->company->id, 'asset_code' => 'DT-01', 'name' => 'Hino', 'type' => 'dump_truck',
            'purchase_date' => '2024-01-01', 'purchase_price' => 1, 'salvage_value' => 0, 'useful_life_months' => 12, 'status' => 'aktif']);
        $this->budi = Employee::create(['company_id' => $this->company->id, 'employee_id' => 'DRV-1', 'name' => 'Budi', 'position' => 'driver', 'is_active' => true]);
        $this->contract = ArmadaContract::create([
            'company_id' => $this->company->id, 'contract_number' => 'KA26-0009', 'client_id' => $this->createClient($this->company)->id,
            'tipe_kontrak' => 'all_in', 'route_description' => 'Kuari → Proyek', 'tarif_per_rit' => 300_000,
            'gaji_supir_per_hari' => 150_000, 'uang_makan_per_hari' => 50_000, 'uang_jalan_per_rit' => 40_000, 'premi_per_rit' => 10_000,
            'status' => 'aktif', 'started_at' => '2026-01-01', 'created_by' => $this->owner->id,
        ]);
    }

    private function rm()
    {
        return Livewire::test(RitLogsRelationManager::class, ['ownerRecord' => $this->contract, 'pageClass' => EditArmadaContract::class]);
    }

    private function logWithCost(array $amounts = ['gaji' => 150_000, 'makan' => 50_000, 'uang_jalan' => 160_000, 'premi' => 40_000]): RitLog
    {
        $log = RitLog::create(['company_id' => $this->company->id, 'armada_contract_id' => $this->contract->id, 'asset_id' => $this->truck->id,
            'driver_id' => $this->budi->id, 'log_date' => '2026-11-20', 'rit_count' => 4, 'created_by' => $this->owner->id]);
        app(OperationalCostRequestService::class)->syncFromLog($log, $amounts, $this->owner);

        return $log;
    }

    public function test_input_ritase_membuat_pengajuan_dengan_default_standar_kontrak(): void
    {
        $this->rm()
            ->mountAction(TestAction::make('create')->table())
            // Default 1 rit: gaji 150rb, makan 50rb, uang jalan 40rb, premi 10rb.
            ->assertSchemaStateSet(['biaya_gaji' => '150000', 'biaya_uang_jalan' => '40000', 'biaya_premi' => '10000'], 'mountedActionSchema0')
            ->setActionData(['log_date' => '2026-11-20', 'asset_id' => $this->truck->id, 'driver_id' => $this->budi->id, 'rit_count' => 4])
            // rit berubah → uang jalan & premi ikut standar × 4 rit
            ->assertSchemaStateSet(['biaya_uang_jalan' => '160000', 'biaya_premi' => '40000'], 'mountedActionSchema0')
            ->setActionData(['biaya_uang_jalan' => '175.000'])   // admin koreksi sesuai uang yang diberikan
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $req = OperationalCostRequest::sole();
        $this->assertSame('menunggu', $req->status);
        $this->assertSame($this->budi->id, $req->employee_id);
        $this->assertSame($this->truck->id, $req->asset_id);
        $this->assertEquals(150_000 + 50_000 + 175_000 + 40_000, $req->total);
        $this->assertSame(0, JournalEntry::where('document_number', 'like', 'BOP-%')->count(), 'belum dijurnal');
        $this->assertSame('1', OperationalCostResource::getNavigationBadge());
    }

    public function test_keuangan_bayar_jurnal_beban_per_unit_dan_batal(): void
    {
        $log = $this->logWithCost();
        $req = OperationalCostRequest::sole();

        Livewire::test(ListOperationalCosts::class)
            ->assertCanSeeTableRecords([$req])
            ->callAction(TestAction::make('pay')->table($req), ['paid_date' => '2026-11-21', 'cash_account_id' => $this->bank->id])
            ->assertHasNoFormErrors();

        $req->refresh();
        $this->assertSame('dibayar', $req->status);
        $journal = $req->journalEntry;
        $this->assertSame('BOP-' . $req->id, $journal->document_number);
        $this->assertSame('2026-11-21', $journal->entry_date->toDateString());
        $this->assertEquals(400_000, (float) $journal->lines->where('account_id', $this->bank->id)->sum('kredit'));
        $this->assertTrue($journal->lines->where('debit', '>', 0)->every(fn ($l) => $l->asset_id === $this->truck->id));

        $pnl = collect(app(IncomeStatementByAssetService::class)->getReport($this->company->id, 2026, 11)['assets'])->firstWhere('asset_id', $this->truck->id);
        $this->assertEquals(400_000, $pnl['hpp'] + $pnl['beban_op']);

        // Log yang biayanya sudah dibayar: nominal terkunci, tidak bisa dihapus.
        try {
            app(OperationalCostRequestService::class)->syncFromLog($log, ['gaji' => 1]);
            $this->fail('nominal terkunci');
        } catch (ValidationException) {
        }
        try {
            $log->delete();
            $this->fail('log tidak boleh dihapus');
        } catch (ValidationException) {
        }
        // Tidak bisa di-void dari Jurnal Umum.
        try {
            app(JournalService::class)->void($journal, 'x');
            $this->fail('void manual ditolak');
        } catch (ValidationException) {
        }

        Livewire::test(ListOperationalCosts::class)->filterTable('status', ['dibayar'])
            ->callAction(TestAction::make('cancel')->table($req));
        $this->assertSame('menunggu', $req->fresh()->status);
        $this->assertSame('void', $journal->fresh()->status);

        $log->delete();
        $this->assertSame(0, OperationalCostRequest::count(), 'pengajuan menunggu ikut terhapus bersama log');
    }

    /** Masukan 2026-12-07: bayar kurang dari total → sisa tercatat, bukan dianggap lunas. */
    public function test_bayar_sebagian_sisa_jadi_hutang_lalu_dilunasi(): void
    {
        $this->logWithCost();   // total 400.000
        $req = OperationalCostRequest::sole();
        $saldo = fn (string $code) => (float) JournalEntry::query()->join('journal_entry_lines as l', 'l.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')->where('journal_entries.status', 'posted')
            ->where('journal_entries.document_type', '!=', 'pembalik')->where('a.code', $code)->sum(\Illuminate\Support\Facades\DB::raw('l.debit - l.kredit'));

        Livewire::test(ListOperationalCosts::class)
            ->callAction(TestAction::make('pay')->table($req), ['paid_date' => '2026-11-21', 'cash_account_id' => $this->bank->id, 'dibayar' => '250000'])
            ->assertHasNoFormErrors();

        $req->refresh();
        $this->assertSame('sebagian', $req->status);
        $this->assertEquals(400_000, $req->total, 'biaya tetap penuh');
        $this->assertEquals(250_000, $req->paid_amount);
        $this->assertEquals(150_000, $req->sisa());
        $this->assertEquals(-250_000, $saldo('111100-01'));
        $this->assertEquals(-150_000, $saldo('221120'), 'sisa = utang ke karyawan');
        $this->assertEquals(400_000, $saldo('551200') + $saldo('552200'), 'beban dicatat penuh');
        $this->assertSame('karyawan', $req->debt->jenis);
        $this->assertSame('1', OperationalCostResource::getNavigationBadge(), 'sisa tetap terhitung di badge');

        // Batal bayar saat belum ada pembayaran sisa → kembali menunggu, hutang dihapus.
        app(OperationalCostRequestService::class)->cancel($req);
        $this->assertSame('menunggu', $req->fresh()->status);
        $this->assertSame(0, Debt::count());

        // Bayar sebagian lagi, lalu lunasi sisanya dalam dua kali.
        app(OperationalCostRequestService::class)->pay($req->fresh(), $this->owner, ['paid_date' => '2026-11-21', 'cash_account_id' => $this->bank->id, 'dibayar' => 250_000]);
        Livewire::test(ListOperationalCosts::class)
            ->callAction(TestAction::make('paySisa')->table($req->fresh()), ['paid_date' => '2026-11-25', 'cash_account_id' => $this->bank->id, 'amount' => '100000'])
            ->assertHasNoFormErrors();
        $req->refresh();
        $this->assertSame('sebagian', $req->status);
        $this->assertEquals(50_000, $req->sisa());
        $this->assertEquals(350_000, $req->paid_amount);

        app(OperationalCostRequestService::class)->paySisa($req, $this->owner, ['paid_date' => '2026-11-28', 'cash_account_id' => $this->bank->id]);
        $req->refresh();
        $this->assertSame('dibayar', $req->status);
        $this->assertEquals(400_000, $req->paid_amount);
        $this->assertEquals(0, $saldo('221120'));
        $this->assertEquals(-400_000, $saldo('111100-01'));

        // Lebih dari yang harus dibayar → ditolak.
        $this->logWithCost();
        $other = OperationalCostRequest::where('status', 'menunggu')->sole();
        $this->expectException(ValidationException::class);
        app(OperationalCostRequestService::class)->pay($other, $this->owner, ['paid_date' => '2026-11-21', 'cash_account_id' => $this->bank->id, 'dibayar' => 500_000]);
    }

    /** Data lama: terlanjur Dibayar padahal sebagian (nominal diturunkan) → Catat Kekurangan → Bayar Sisa. */
    public function test_catat_kekurangan_untuk_data_lama_yang_terlanjur_lunas(): void
    {
        // Rit 4: standar kontrak gaji 150rb + makan 50rb + uang jalan 160rb + premi 40rb = 400rb.
        $this->logWithCost();
        $req = OperationalCostRequest::sole();
        // Cara lama: nominal diturunkan saat Bayar → dianggap lunas 250rb.
        app(OperationalCostRequestService::class)->pay($req, $this->owner, ['paid_date' => '2026-11-21', 'cash_account_id' => $this->bank->id,
            'amounts' => ['gaji' => 150_000, 'makan' => 50_000, 'uang_jalan' => 50_000, 'premi' => 0]]);
        $req->refresh();
        $this->assertSame('dibayar', $req->status);
        $this->assertEquals(250_000, $req->total);

        $this->assertSame([$req->id], OperationalCostResource::suspectedShortfallIds());
        Livewire::test(ListOperationalCosts::class)
            ->filterTable('status', ['dibayar'])->filterTable('kurang_bayar', true)
            ->assertCanSeeTableRecords([$req])
            ->mountAction(TestAction::make('shortfall')->table($req))
            ->assertSchemaStateSet(['uang_jalan' => '160000', 'premi' => '40000'], 'mountedActionSchema0')
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $req->refresh();
        $this->assertSame('sebagian', $req->status);
        $this->assertEquals(400_000, $req->total);
        $this->assertEquals(250_000, $req->paid_amount);
        $this->assertEquals(150_000, $req->sisa());
        $koreksi = JournalEntry::where('document_number', 'BOP-' . $req->id . '-K')->sole();
        $this->assertEquals(150_000, (float) $koreksi->total_amount);
        $this->assertTrue($koreksi->lines->where('debit', '>', 0)->every(fn ($l) => $l->asset_id === $this->truck->id));
        $this->assertSame([], OperationalCostResource::suspectedShortfallIds());

        app(OperationalCostRequestService::class)->paySisa($req, $this->owner, ['paid_date' => '2026-11-28', 'cash_account_id' => $this->bank->id]);
        $this->assertSame('dibayar', $req->fresh()->status);
        $this->assertEquals(400_000, $req->fresh()->paid_amount);

        // Batal Bayar seluruhnya: kedua jurnal di-void, biaya kembali ke nominal sebelum koreksi.
        app(\App\Services\Accounting\DebtService::class)->cancelPayment($req->fresh()->debt->installments()->first(), $this->owner);
        app(OperationalCostRequestService::class)->cancel($req->fresh());
        $req->refresh();
        $this->assertSame('menunggu', $req->status);
        $this->assertEquals(250_000, $req->total);
        $this->assertSame('void', $koreksi->fresh()->status);
    }

    public function test_bayar_sekaligus_dan_jadikan_hutang_karyawan(): void
    {
        $this->logWithCost();
        $log2 = RitLog::create(['company_id' => $this->company->id, 'armada_contract_id' => $this->contract->id, 'asset_id' => $this->truck->id,
            'driver_id' => $this->budi->id, 'log_date' => '2026-11-21', 'rit_count' => 2, 'created_by' => $this->owner->id]);
        app(OperationalCostRequestService::class)->syncFromLog($log2, ['uang_jalan' => 80_000], $this->owner);
        [$a, $b] = OperationalCostRequest::orderBy('id')->get()->all();

        // Satu dijadikan hutang ke karyawan (akhir bulan, dibayar bulan depan).
        app(OperationalCostRequestService::class)->toDebt($b, $this->owner, '2026-12-05');
        $b->refresh();
        $this->assertSame('hutang', $b->status);
        $this->assertSame('2026-11-21', $b->journalEntry->entry_date->toDateString(), 'beban di tanggal kerja');
        $debt = Debt::sole();
        $this->assertSame('karyawan', $debt->jenis);
        $this->assertSame($this->budi->id, $debt->employee_id);
        $this->assertEquals(80_000, $debt->pokok);

        Livewire::test(ListOperationalCosts::class)
            ->callTableBulkAction('payBulk', [$a], ['paid_date' => '2026-11-22', 'cash_account_id' => $this->bank->id]);
        $this->assertSame('dibayar', $a->fresh()->status);
        $this->assertNull(OperationalCostResource::getNavigationBadge());

        // Batal hutang → hutang karyawan dihapus, kembali menunggu.
        app(OperationalCostRequestService::class)->cancel($b);
        $this->assertSame(0, Debt::count());
        $this->assertSame('menunggu', $b->fresh()->status);
    }

    public function test_biaya_menunggu_tampil_di_laporan_harian(): void
    {
        $this->logWithCost();

        Livewire::test(DailyReport::class)
            ->set('data.tanggal', '2026-11-22')
            ->assertSee('Biaya Operasional Menunggu Dibayar')
            ->assertSee('Budi');
    }

    public function test_bukti_transfer_diunggah_saat_bayar_bukan_di_log(): void
    {
        // Form log tidak lagi punya isian bukti transfer.
        $this->rm()->mountAction(TestAction::make('create')->table())
            ->assertFormFieldDoesNotExist('bukti_tf_path', 'mountedActionSchema0');

        $this->logWithCost();
        $req = OperationalCostRequest::sole();
        app(OperationalCostRequestService::class)->pay($req, $this->owner, [
            'paid_date' => '2026-11-21', 'cash_account_id' => $this->bank->id, 'bukti_tf_path' => 'bukti-tf/1/2026/11/tf.jpg',
        ]);

        $req->refresh();
        $this->assertSame('bukti-tf/1/2026/11/tf.jpg', $req->journalEntry->bukti_tf_path);
        $this->assertSame('bukti-tf/1/2026/11/tf.jpg', $req->bukti_tf_path, 'tombol Lihat Bukti di Biaya Operasional');
        Livewire::test(ListOperationalCosts::class)->filterTable('status', ['dibayar'])
            ->assertActionVisible(TestAction::make('lihat_bukti')->table($req));
    }

    /** Log lama (dibuat sebelum menu ini ada), sudah ditagih ke klien — Edit terkunci. */
    private function oldInvoicedLog(): RitLog
    {
        $log = RitLog::create(['company_id' => $this->company->id, 'armada_contract_id' => $this->contract->id, 'asset_id' => $this->truck->id,
            'driver_id' => $this->budi->id, 'log_date' => '2026-11-18', 'rit_count' => 3, 'created_by' => $this->owner->id]);
        app(\App\Services\Accounting\ArmadaContractService::class)->tagih($this->contract->fresh(), \Illuminate\Support\Carbon::parse('2026-11-20'));

        return $log->fresh();
    }

    public function test_log_yang_sudah_ditagih_bisa_ajukan_biaya_lewat_aksi_baris(): void
    {
        $log = $this->oldInvoicedLog();
        $this->assertNotNull($log->invoice_id);

        $this->rm()
            ->assertActionHidden(TestAction::make('edit')->table($log))
            ->assertActionVisible(TestAction::make('biaya_operasional')->table($log))
            // Default = standar kontrak × 3 rit: gaji 150rb, makan 50rb, uang jalan 120rb, premi 30rb.
            ->mountAction(TestAction::make('biaya_operasional')->table($log))
            ->assertSchemaStateSet(['biaya_uang_jalan' => '120000', 'biaya_premi' => '30000'], 'mountedActionSchema0')
            ->setActionData(['biaya_uang_jalan' => 100_000])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $req = OperationalCostRequest::sole();
        $this->assertSame('menunggu', $req->status);
        $this->assertEquals(100_000, $req->uang_jalan);
        $this->assertEquals(150_000 + 50_000 + 100_000 + 30_000, $req->total);
    }

    public function test_perintah_isi_log_lama(): void
    {
        $this->oldInvoicedLog();
        // Log lama dengan jurnal biaya standar otomatis (BBK-RT) — dilewati kecuali --ganti-jurnal-lama.
        $legacyLog = RitLog::create(['company_id' => $this->company->id, 'armada_contract_id' => $this->contract->id, 'asset_id' => $this->truck->id,
            'driver_id' => $this->budi->id, 'log_date' => '2026-11-19', 'rit_count' => 1, 'created_by' => $this->owner->id]);
        $bbk = app(JournalService::class)->post($this->makeJournalEntry($this->company, [
            ['account_id' => $this->postableAccount($this->company, '552200')->id, 'debit' => 200_000, 'kredit' => 0],
            ['account_id' => $this->bank->id, 'debit' => 0, 'kredit' => 200_000],
        ], ['document_number' => 'BBK-RT-' . $legacyLog->id, 'document_type' => 'bkk'], \Illuminate\Support\Carbon::parse('2026-11-19')));
        RitLog::withoutEvents(fn () => $legacyLog->update(['journal_entry_id' => $bbk->id]));

        $this->artisan('biaya-operasional:isi-log-lama', ['--dari' => '2026-11-01'])->assertSuccessful();
        $this->assertSame(0, OperationalCostRequest::count(), 'pratinjau tidak menyimpan');

        $this->artisan('biaya-operasional:isi-log-lama', ['--dari' => '2026-11-01', '--simpan' => true])->assertSuccessful();
        $this->assertSame(1, OperationalCostRequest::count(), 'log dengan jurnal BBK lama dilewati');

        $this->artisan('biaya-operasional:isi-log-lama', ['--dari' => '2026-11-01', '--simpan' => true, '--ganti-jurnal-lama' => true])->assertSuccessful();
        $this->assertSame(2, OperationalCostRequest::count());
        $this->assertSame('void', $bbk->fresh()->status, 'biaya standar lama di-void, diganti pengajuan');
        $this->assertNull($legacyLog->fresh()->journal_entry_id);
    }
}
