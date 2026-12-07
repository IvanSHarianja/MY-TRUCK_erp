<?php

namespace Tests\Feature\Setup;

use App\Enums\Permission;
use App\Enums\Role;
use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Models\Account;
use App\Models\Asset;
use App\Support\RoleAccessManager;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\TestCase;

/** Regresi 2026-12-07: user keuangan (Accountant + izin master data) menambah aset → error. */
class AccountantCreatesAssetTest extends TestCase
{
    public function test_accountant_dengan_izin_master_data_bisa_menambah_aset(): void
    {
        $company = $this->createTenant();
        $owner = $this->createTenantUser($company);
        $keuangan = $this->createTenantUser($company, role: 'accountant');
        $this->actingAsTenant($owner, $company);
        app(RoleAccessManager::class)->set($company, Role::Accountant, Permission::MasterDataManage, true, $owner);

        $this->actingAsTenant($keuangan, $company);
        Filament::setCurrentPanel('admin');

        Livewire::test(CreateAsset::class)
            ->fillForm([
                'asset_code' => 'EXC-09', 'name' => 'Excavator Uji', 'type' => 'excavator',
                'purchase_date' => '2024-01-10', 'purchase_price' => '100000000', 'salvage_value' => '0', 'akumulasi_awal' => '0',
                'perolehan' => 'saldo_awal', 'useful_life_months' => 96,
                'account_id' => Account::where('company_id', $company->id)->where('code', '112100')->value('id'),
                'status' => 'aktif',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(Asset::where('asset_code', 'EXC-09')->exists());
    }
}
