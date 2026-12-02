<?php

namespace Tests\Feature\Setup;

use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Filament\Resources\AssetTypes\Pages\CreateAssetType;
use App\Filament\Resources\AssetTypes\Pages\ListAssetTypes;
use App\Models\Asset;
use App\Models\AssetType;
use App\Models\Company;
use App\Models\User;
use App\Services\Import\AssetImportService;
use App\Support\AssetTypeCatalog;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** Master Data → Jenis Aset (masukan 2026-12-02): jenis tambahan per PT, perilaku menurut kelompok. */
class AssetTypeTest extends TestCase
{
    private Company $company;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createTenant();
        $this->owner = $this->createTenantUser($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        Filament::setCurrentPanel('admin');
    }

    private function saldo(string $code): float
    {
        return (float) DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')->where('j.company_id', $this->company->id)
            ->where('j.status', 'posted')->where('j.document_type', '!=', 'pembalik')->where('a.code', $code)
            ->sum(DB::raw('l.debit - l.kredit'));
    }

    public function test_pt_baru_punya_jenis_bawaan_dan_bisa_menambah_jenis(): void
    {
        $this->assertSame(7, AssetType::count());
        $this->assertSame('armada', AssetTypeCatalog::kelompok($this->company->id, 'dump_truck'));

        Livewire::test(CreateAssetType::class)
            ->fillForm(['name' => 'Vibro Roller', 'kelompok' => 'alat_berat', 'prefix' => 'vbr', 'keywords' => 'vibro, roller'])
            ->call('create')
            ->assertHasNoFormErrors();

        $vibro = AssetType::where('name', 'Vibro Roller')->sole();
        $this->assertSame(['vibro_roller', 'VBR'], [$vibro->code, $vibro->prefix]);
        $this->assertArrayHasKey('vibro_roller', AssetTypeCatalog::options($this->company->id));
        $this->assertSame('RENT', AssetTypeCatalog::businessUnitCode($this->company->id, 'vibro_roller'));
        $this->assertSame('jam', AssetTypeCatalog::usageUnit($this->company->id, 'vibro_roller'));

        // Aset jenis baru → akun Armada & Alat Berat + lini RENT (bukan Peralatan Kantor / UMUM).
        $asset = Asset::create(['company_id' => $this->company->id, 'asset_code' => 'VBR-01', 'name' => 'Vibro SV 512 D', 'type' => 'vibro_roller',
            'purchase_date' => '2024-01-01', 'purchase_price' => 300_000_000, 'salvage_value' => 0, 'useful_life_months' => 96,
            'status' => 'aktif', 'perolehan' => 'saldo_awal']);
        $this->assertEquals(300_000_000, $this->saldo('112100'));
        $this->assertSame('112105', $asset->defaultAkumulasiCode());
        $this->assertSame('RENT', $asset->defaultBusinessUnitCode());

        // Dipakai aset → tidak bisa dihapus.
        $this->expectException(ValidationException::class);
        $vibro->delete();
    }

    public function test_jenis_dinonaktifkan_hilang_dari_pilihan_tapi_aset_lama_tetap(): void
    {
        $genset = AssetType::create(['company_id' => $this->company->id, 'code' => 'genset', 'name' => 'Genset', 'kelompok' => 'peralatan']);
        $asset = Asset::create(['company_id' => $this->company->id, 'asset_code' => 'GNS-01', 'name' => 'Genset 50 kVA', 'type' => 'genset',
            'purchase_date' => '2024-01-01', 'purchase_price' => 0, 'salvage_value' => 0, 'useful_life_months' => 96, 'status' => 'aktif']);
        $genset->update(['is_active' => false]);

        $this->assertArrayNotHasKey('genset', AssetTypeCatalog::options($this->company->id));
        $this->assertArrayHasKey('genset', AssetTypeCatalog::options($this->company->id, keep: 'genset'), 'form edit aset lama tetap menampilkan jenisnya');
        $this->assertSame('Genset', AssetTypeCatalog::label($this->company->id, $asset->type));

        Livewire::test(ListAssetTypes::class)->assertSee('Genset')->assertSee('1 aset');
    }

    public function test_import_excel_mengenali_jenis_tambahan(): void
    {
        AssetType::create(['company_id' => $this->company->id, 'code' => 'vibro_roller', 'name' => 'Vibro Roller', 'kelompok' => 'alat_berat',
            'prefix' => 'VBR', 'keywords' => 'vibro', 'default_life_months' => 120]);

        $ss = new Spreadsheet();
        $ss->getActiveSheet()->fromArray([
            ['NAMA', 'NOPOL', 'TAHUN', 'HARGA'],
            ['Vibro SV 512 D', null, 2020, 450000000],
            ['Dump Truck Hino', 'B 1 X', 2021, 500000000],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'ast') . '.xlsx';
        (new Xlsx($ss))->save($path);

        $rows = collect(app(AssetImportService::class)->preview($this->company->id, $path)['rows'])->keyBy('name');
        $this->assertSame(['vibro_roller', 'Vibro Roller', 'VBR-001', 'RENT', 120],
            [$rows['Vibro SV 512 D']['type'], $rows['Vibro SV 512 D']['type_label'], $rows['Vibro SV 512 D']['code'], $rows['Vibro SV 512 D']['bu'], $rows['Vibro SV 512 D']['life_months']]);
        $this->assertSame('dump_truck', $rows['Dump Truck Hino']['type']);
    }

    /** Regresi 2026-12-02: tombol + di form EDIT aset → TypeError ($record = Asset, bukan AssetType). */
    public function test_tambah_jenis_dari_form_edit_aset(): void
    {
        $asset = Asset::create(['company_id' => $this->company->id, 'asset_code' => 'VBR-01', 'name' => 'Vibro SV 512 D', 'type' => 'lainnya',
            'purchase_date' => '2024-01-01', 'purchase_price' => 0, 'salvage_value' => 0, 'useful_life_months' => 96, 'status' => 'aktif']);

        Livewire::test(\App\Filament\Resources\Assets\Pages\EditAsset::class, ['record' => $asset->getRouteKey()])
            ->mountAction(\Filament\Actions\Testing\TestAction::make('createOption')->schemaComponent('type', 'form'))
            ->setActionData(['name' => 'Vibro Roller', 'kelompok' => 'alat_berat'])
            ->assertActionDataSet(['prefix' => 'VR'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSchemaStateSet(['type' => 'vibro_roller'], 'form');

        $this->assertSame('alat_berat', AssetType::where('code', 'vibro_roller')->value('kelompok'));
    }

    public function test_form_aset_menampilkan_jenis_dari_master(): void
    {
        AssetType::create(['company_id' => $this->company->id, 'code' => 'self_loader', 'name' => 'Self Loader', 'kelompok' => 'armada']);

        Livewire::test(CreateAsset::class)
            ->assertFormFieldExists('type', fn ($field) => array_key_exists('self_loader', $field->getOptions()));
    }
}
