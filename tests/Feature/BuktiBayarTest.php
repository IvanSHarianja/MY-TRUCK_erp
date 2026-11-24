<?php

namespace Tests\Feature;

use App\Filament\Resources\Debts\Pages\ViewDebt;
use App\Filament\Resources\Debts\RelationManagers\InstallmentsRelationManager;
use App\Filament\Resources\JournalEntries\Pages\ListJournalEntries;
use App\Filament\Resources\MaterialPurchases\Pages\ListMaterialPurchases;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Company;
use App\Models\Debt;
use App\Models\JournalEntry;
use App\Models\Material;
use App\Models\Project;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\DebtService;
use App\Services\Accounting\MaterialPurchaseService;
use App\Services\Accounting\ProjectService;
use App\Services\Accounting\ProjectUnitLogService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\TestCase;

/** Bukti bayar di semua transaksi yang menggerakkan uang (audit 2026-11-23). */
class BuktiBayarTest extends TestCase
{
    private const BUKTI = 'bukti-tf/1/2026/11/tf.jpg';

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
        $this->bank = Account::create([
            'company_id' => $this->company->id, 'code' => '111100-01', 'parent_code' => '111100', 'name' => 'Bank BCA',
            'category' => 'aset', 'normal_balance' => 'debit', 'role' => 'cash', 'is_active' => true,
        ]);
    }

    public function test_bayar_cicilan_dan_pencairan_hutang(): void
    {
        $svc = app(DebtService::class);
        $debt = $svc->create($this->company, $this->owner, [
            'jenis' => 'bank', 'kreditur' => 'Bank BRI', 'payable_account_id' => $this->postableAccount($this->company, '222110')->id,
            'pokok' => 2_000_000, 'tenor_bulan' => 2, 'tanggal_mulai' => now()->toDateString(),
            'jatuh_tempo_pertama' => now()->addMonth()->toDateString(),
            'disbursement_account_id' => $this->bank->id, 'bukti_tf_path' => 'bukti-tf/pencairan.jpg',
        ]);
        $this->assertSame('bukti-tf/pencairan.jpg', $debt->fresh()->bukti_tf_path, 'bukti dana masuk di jurnal pencairan');

        $inst = $debt->installments->first();
        Livewire::test(InstallmentsRelationManager::class, ['ownerRecord' => $debt, 'pageClass' => ViewDebt::class])
            ->callAction(TestAction::make('pay')->table($inst), [
                'paid_date' => now()->toDateString(), 'cash_account_id' => $this->bank->id, 'bunga' => 0, 'denda' => 0,
            ])
            ->assertHasNoFormErrors();
        // Unggahan file di modal tidak bisa disimulasikan tanpa disk; uji jalur service.
        $svc->cancelPayment($inst->fresh(), $this->owner);
        $svc->pay($inst->fresh(), $this->owner, ['paid_date' => now()->toDateString(), 'cash_account_id' => $this->bank->id, 'bukti_tf_path' => self::BUKTI]);

        $inst->refresh();
        $this->assertSame(self::BUKTI, $inst->bukti_tf_path);
        Livewire::test(InstallmentsRelationManager::class, ['ownerRecord' => $debt, 'pageClass' => ViewDebt::class])
            ->assertActionVisible(TestAction::make('lihat_bukti')->table($inst))
            ->assertActionHidden(TestAction::make('lihat_bukti')->table($debt->installments()->where('status', 'belum')->first()));
    }

    public function test_jurnal_umum_pindah_dana_dengan_bukti(): void
    {
        $mandiri = Account::create([
            'company_id' => $this->company->id, 'code' => '111100-02', 'parent_code' => '111100', 'name' => 'Bank Mandiri',
            'category' => 'aset', 'normal_balance' => 'debit', 'role' => 'cash', 'is_active' => true,
        ]);
        $entry = $this->makeJournalEntry($this->company, [
            ['account_id' => $mandiri->id, 'debit' => 1_000_000, 'kredit' => 0],
            ['account_id' => $this->bank->id, 'debit' => 0, 'kredit' => 1_000_000],
        ], ['bukti_tf_path' => self::BUKTI]);

        $before = $entry->contentFingerprint();
        $entry->update(['bukti_tf_path' => 'bukti-tf/lain.jpg']);
        $this->assertNotSame($before, $entry->fresh()->contentFingerprint(), 'ganti bukti = isi berubah untuk persetujuan Owner');

        Livewire::test(ListJournalEntries::class)
            ->assertActionVisible(TestAction::make('lihat_bukti')->table($entry));
    }

    public function test_pemakaian_unit_harian_menyimpan_bukti_dan_edit_tidak_menghapusnya(): void
    {
        $project = Project::create([
            'company_id' => $this->company->id, 'project_number' => 'PR26-0001', 'name' => 'Urug',
            'client_id' => $this->createClient($this->company)->id, 'jenis_pekerjaan' => 'cut_and_fill',
            'nilai_kontrak' => 100_000_000, 'progress_pct' => 0, 'tertagih_pct' => 0, 'dp_diterima' => 0,
            'status' => 'berjalan', 'created_by' => $this->owner->id,
        ]);
        $truk = Asset::create(['company_id' => $this->company->id, 'asset_code' => 'DT-01', 'name' => 'Dump', 'type' => 'dump_truck',
            'purchase_date' => '2024-01-01', 'purchase_price' => 1, 'salvage_value' => 0, 'useful_life_months' => 96, 'status' => 'aktif']);
        $svc = app(ProjectUnitLogService::class);

        $log = $svc->create($project, ['log_date' => now()->toDateString(), 'asset_id' => $truk->id, 'rit_count' => 3,
            'gaji' => 150_000, 'cash_account_id' => $this->bank->id, 'bukti_tf_path' => self::BUKTI]);
        $this->assertSame(self::BUKTI, $log->bukti_tf_path);

        $log = $svc->update($log, ['log_date' => now()->toDateString(), 'asset_id' => $truk->id, 'rit_count' => 4,
            'gaji' => 150_000, 'cash_account_id' => $this->bank->id]);
        $this->assertSame(self::BUKTI, $log->fresh()->bukti_tf_path);

        // Terima DP dengan bukti → tombol Bukti DP di daftar proyek.
        app(ProjectService::class)->terimaDP($project, $this->bank, 5_000_000, buktiTfPath: self::BUKTI);
        Livewire::test(ListProjects::class)->assertActionVisible(TestAction::make('bukti_dp')->table($project));
    }

    public function test_pembelian_material_bisa_dilihat_buktinya(): void
    {
        $vendor = Vendor::create(['company_id' => $this->company->id, 'code' => 'V-01', 'name' => 'CV Batu', 'is_active' => true]);
        $material = Material::withoutGlobalScopes()->where('company_id', $this->company->id)->firstOrFail();
        $purchase = app(MaterialPurchaseService::class)->record([
            'material_id' => $material->id, 'vendor_id' => $vendor->id, 'purchase_date' => now()->toDateString(),
            'qty' => 2, 'unit_price' => 100_000, 'payment_method' => 'tunai', 'cash_account_id' => $this->bank->id,
            'bukti_tf_path' => self::BUKTI,
        ]);

        Livewire::test(ListMaterialPurchases::class)
            ->assertActionVisible(TestAction::make('lihat_bukti')->table($purchase));
    }
}
