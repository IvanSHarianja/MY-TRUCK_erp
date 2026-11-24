<?php

namespace Tests\Feature;

use App\Enums\MaintenanceType;
use App\Enums\MaterialJenis;
use App\Filament\Resources\Materials\MaterialResource;
use App\Filament\Resources\Materials\Pages\EditMaterial;
use App\Filament\Resources\Materials\Pages\ListMaterials;
use App\Filament\Resources\Materials\RelationManagers\StockMovementsRelationManager;
use App\Models\Asset;
use App\Models\Company;
use App\Models\Material;
use App\Models\MaterialStockMovement;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\MaintenanceService;
use App\Services\Accounting\MaterialPurchaseService;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\TestCase;

/** Kartu Stok sparepart + penanda stok habis / menipis (masukan 2026-11-24). */
class StockCardTest extends TestCase
{
    private Company $company;
    private User $owner;
    private Material $filter;
    private Asset $dt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createTenant();
        $this->owner = $this->createTenantUser($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        Filament::setCurrentPanel('admin');

        $this->filter = Material::create([
            'company_id' => $this->company->id, 'code' => 'SP-FO', 'name' => 'Filter Oli', 'jenis' => MaterialJenis::Sparepart->value,
            'harga_per_satuan' => 0, 'harga_pokok' => 0, 'satuan' => 'pcs', 'stok_minimum' => 5, 'is_active' => true,
        ]);
        $this->dt = Asset::create(['company_id' => $this->company->id, 'asset_code' => 'DT-01', 'name' => 'Hino', 'type' => 'dump_truck',
            'purchase_date' => '2024-01-01', 'purchase_price' => 1, 'salvage_value' => 0, 'useful_life_months' => 96, 'status' => 'aktif']);
    }

    private function beli(float $qty): void
    {
        $vendor = Vendor::firstOrCreate(['company_id' => $this->company->id, 'code' => 'V-01'], ['name' => 'Toko Jaya', 'is_active' => true]);
        app(MaterialPurchaseService::class)->record([
            'material_id' => $this->filter->id, 'vendor_id' => $vendor->id, 'purchase_date' => now()->toDateString(),
            'qty' => $qty, 'unit_price' => 100_000, 'payment_method' => 'tunai',
        ]);
    }

    private function servis(float $qty): void
    {
        app(MaintenanceService::class)->log([
            'asset_id' => $this->dt->id, 'maintenance_date' => now()->toDateString(), 'type' => MaintenanceType::ServiceRutin->value,
            'description' => 'Ganti filter', 'cost' => 0, 'items' => [['material_id' => $this->filter->id, 'qty' => $qty]],
        ]);
    }

    public function test_kartu_stok_masuk_keluar_dan_sisa(): void
    {
        $this->beli(10);
        $this->servis(3);

        $moves = MaterialStockMovement::where('material_id', $this->filter->id)->orderBy('id')->get();
        $this->assertStringContainsString('Pembelian', StockMovementsRelationManager::sourceLabel($moves[0]));
        $this->assertStringContainsString('Toko Jaya', StockMovementsRelationManager::sourceLabel($moves[0]));
        $this->assertStringContainsString('[DT-01]', StockMovementsRelationManager::sourceLabel($moves[1]), 'unit yang memakai');

        Livewire::test(StockMovementsRelationManager::class, ['ownerRecord' => $this->filter->fresh(), 'pageClass' => EditMaterial::class])
            ->assertCanSeeTableRecords($moves)
            ->assertSee('Dipakai servis [DT-01] Hino')
            ->assertSee('Stok sekarang: 7 pcs')
            ->assertTableColumnStateSet('stock_after', '7 pcs', $moves[1])
            ->assertTableColumnStateSet('masuk', '10 pcs', $moves[0])
            ->assertTableColumnStateSet('keluar', '3 pcs', $moves[1]);
    }

    public function test_penanda_stok_menipis_dan_habis(): void
    {
        $this->beli(6);
        $this->assertNull($this->filter->fresh()->stockStatus());

        $this->servis(2);   // sisa 4 ≤ minimum 5
        $this->assertSame('menipis', $this->filter->fresh()->stockStatus());
        $this->assertSame('1', MaterialResource::getNavigationBadge());

        Livewire::test(ListMaterials::class)
            ->filterTable('stok_menipis', true)
            ->assertCanSeeTableRecords([$this->filter])
            ->assertSee('Menipis');

        $this->servis(4);
        $this->assertSame('habis', $this->filter->fresh()->stockStatus());
    }
}
