<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\Role;
use App\Filament\Pages\Tenancy\RegisterCompany;
use App\Models\Account;
use App\Models\BusinessUnit;
use App\Models\Client;
use App\Models\Company;
use App\Models\Material;
use App\Models\User;
use App\Models\Vendor;
use App\Services\CompanyCopyService;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** Daftarkan PT Baru → mode "Salin dari PT yang sudah ada". */
class CompanyCopyTest extends TestCase
{
    private Company $source;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = $this->createTenant(['name' => 'PT Sumber', 'harga_solar_default' => 7_500]);
        $this->owner = $this->createTenantUser($this->source);

        // COA yang sudah dirapikan di PT sumber: sub-akun bank ber-peran + akun custom.
        Account::withoutGlobalScopes()->create([
            'company_id' => $this->source->id, 'code' => '111100-01', 'parent_code' => '111100', 'name' => 'Bank BCA',
            'category' => 'aset', 'normal_balance' => 'debit', 'role' => AccountRole::Cash->value, 'is_active' => true,
        ]);
        Account::withoutGlobalScopes()->create([
            'company_id' => $this->source->id, 'code' => '552990', 'name' => 'Beban Lain Khusus',
            'category' => 'beban', 'normal_balance' => 'debit', 'is_active' => false,
        ]);
        BusinessUnit::withoutGlobalScopes()->create(['company_id' => $this->source->id, 'code' => 'SEWA2', 'name' => 'Sewa Tambahan', 'is_active' => true]);
        $this->createClient($this->source, ['code' => 'K-01', 'name' => 'PT Klien Setia']);
        Vendor::withoutGlobalScopes()->create(['company_id' => $this->source->id, 'code' => 'V-01', 'name' => 'Bengkel Jaya', 'is_active' => true]);
        Material::withoutGlobalScopes()->where('company_id', $this->source->id)->first()
            ->update(['current_stock' => 120, 'current_mac' => 95_000, 'harga_pokok' => 90_000]);
    }

    private function target(): Company
    {
        $c = Company::factory()->create(['name' => 'PT Baru']);
        $c->users()->attach($this->owner->id, ['role' => 'owner', 'is_active' => true]);

        return $c;
    }

    public function test_salin_coa_lini_bisnis_dan_master_pilihan(): void
    {
        $target = $this->target();
        app(CompanyCopyService::class)->copy($this->source, $target, $this->owner, ['materials', 'clients']);

        $src = Account::withoutGlobalScopes()->where('company_id', $this->source->id)->count();
        $this->assertSame($src, Account::withoutGlobalScopes()->where('company_id', $target->id)->count());

        $bca = Account::withoutGlobalScopes()->where('company_id', $target->id)->where('code', '111100-01')->first();
        $this->assertSame('111100', $bca->parent_code);
        $this->assertSame(AccountRole::Cash->value, $bca->role instanceof AccountRole ? $bca->role->value : $bca->role);
        $this->assertFalse((bool) Account::withoutGlobalScopes()->where('company_id', $target->id)->where('code', '552990')->value('is_active'));

        $this->assertTrue(BusinessUnit::withoutGlobalScopes()->where('company_id', $target->id)->where('code', 'SEWA2')->exists());
        $this->assertTrue(Client::withoutGlobalScopes()->where('company_id', $target->id)->where('code', 'K-01')->exists());
        $this->assertFalse(Vendor::withoutGlobalScopes()->where('company_id', $target->id)->exists(), 'Vendor tidak dicentang');

        $mats = Material::withoutGlobalScopes()->where('company_id', $target->id)->get();
        $this->assertNotEmpty($mats);
        $this->assertSame(0.0, (float) $mats->sum('current_stock'), 'Stok tidak ikut');
        $this->assertSame(0.0, (float) $mats->sum('current_mac'));

        $this->assertEquals(7_500, $target->fresh()->harga_solar_default);
        // Sumber tidak berubah.
        $this->assertEquals(120, (float) Material::withoutGlobalScopes()->where('company_id', $this->source->id)->sum('current_stock'));
    }

    public function test_sumber_harus_pt_tempat_user_owner(): void
    {
        $admin = $this->createTenantUser($this->source, [], Role::Admin->value);
        $target = $this->target();

        $this->expectException(ValidationException::class);
        app(CompanyCopyService::class)->copy($this->source, $target, $admin);
    }

    public function test_daftar_pt_lewat_form_mode_salin(): void
    {
        $this->actingAs($this->owner);
        Filament::setCurrentPanel('admin');

        Livewire::test(RegisterCompany::class)
            ->fillForm([
                'name' => 'PT Cabang Baru', 'slug' => 'pt-cabang-baru', 'fiscal_year' => (int) now()->year,
                'fiscal_start' => now()->startOfYear()->toDateString(), 'fiscal_end' => now()->endOfYear()->toDateString(),
                'seed_mode' => 'copy', 'copy_source_id' => $this->source->id, 'copy_include' => ['vendors'],
            ])
            ->call('register')
            ->assertHasNoFormErrors();

        $new = Company::where('slug', 'pt-cabang-baru')->firstOrFail();
        $this->assertTrue(Account::withoutGlobalScopes()->where('company_id', $new->id)->where('code', '111100-01')->exists());
        $this->assertTrue(Vendor::withoutGlobalScopes()->where('company_id', $new->id)->where('code', 'V-01')->exists());
        $this->assertFalse(Client::withoutGlobalScopes()->where('company_id', $new->id)->exists());
        $this->assertSame('owner', $new->users()->where('users.id', $this->owner->id)->first()->pivot->role);
    }

    public function test_pilihan_salin_disembunyikan_untuk_user_tanpa_pt(): void
    {
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel('admin');

        Livewire::test(RegisterCompany::class)
            ->fillForm(['seed_mode' => 'copy'])
            ->assertDontSee('Salin dari PT yang sudah ada');
    }
}
