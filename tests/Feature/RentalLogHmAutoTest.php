<?php

namespace Tests\Feature;

use App\Filament\Resources\RentalContracts\Pages\EditRentalContract;
use App\Filament\Resources\RentalContracts\RelationManagers\RentalLogsRelationManager;
use App\Models\Asset;
use App\Models\Company;
use App\Models\RentalContract;
use App\Models\RentalLog;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\TestCase;

/** HM Awal log jam kerja otomatis = HM Akhir terakhir alat (masukan 2026-11-23). */
class RentalLogHmAutoTest extends TestCase
{
    private Company $company;
    private User $owner;
    private Asset $exca;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createTenant();
        $this->owner = $this->createTenantUser($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        Filament::setCurrentPanel('admin');
        $this->exca = Asset::create(['company_id' => $this->company->id, 'asset_code' => 'EX-1', 'name' => 'Excavator', 'type' => 'excavator',
            'purchase_date' => '2024-01-01', 'purchase_price' => 1, 'salvage_value' => 0, 'useful_life_months' => 12, 'status' => 'aktif']);
    }

    private function contract(string $no): RentalContract
    {
        return RentalContract::create([
            'company_id' => $this->company->id, 'contract_number' => $no, 'client_id' => $this->createClient($this->company)->id,
            'asset_id' => $this->exca->id, 'tipe_rental' => 'alat_saja', 'tarif_per_jam' => 400_000, 'billed_jam' => 0,
            'status' => 'aktif', 'started_at' => '2026-01-01', 'created_by' => $this->owner->id,
        ]);
    }

    private function log(RentalContract $c, string $date, float $awal, float $akhir): void
    {
        RentalLog::create(['company_id' => $this->company->id, 'rental_contract_id' => $c->id, 'asset_id' => $this->exca->id,
            'log_date' => $date, 'hm_awal' => $awal, 'hm_akhir' => $akhir, 'jam_kerja' => $akhir - $awal, 'created_by' => $this->owner->id]);
    }

    public function test_hm_terakhir_lintas_kontrak_dan_menurut_tanggal(): void
    {
        $this->assertNull(RentalLog::lastHmAkhir($this->exca->id), 'belum ada log');
        $this->log($this->contract('RN-1'), '2026-11-10', 4800, 4864);
        $this->log($this->contract('RN-2'), '2026-11-20', 4864, 4872.5);

        $this->assertSame(4872.5, RentalLog::lastHmAkhir($this->exca->id, '2026-11-23'), 'kontrak lain tetap dihitung');
        $this->assertSame(4864.0, RentalLog::lastHmAkhir($this->exca->id, '2026-11-15'), 'log setelah tanggal itu tidak dihitung');
    }

    public function test_form_log_baru_terisi_hm_awal_otomatis(): void
    {
        $old = $this->contract('RN-1');
        $this->log($old, now()->subDays(2)->toDateString(), 4800, 4872);
        $contract = $this->contract('RN-2');

        $rm = Livewire::test(RentalLogsRelationManager::class, ['ownerRecord' => $contract, 'pageClass' => EditRentalContract::class])
            ->mountAction(TestAction::make('create')->table())
            ->assertSchemaStateSet(['hm_awal' => 4872.0], 'mountedActionSchema0');

        $rm->setActionData(['hm_akhir' => 4880])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $new = RentalLog::where('rental_contract_id', $contract->id)->sole();
        $this->assertEquals(4872, (float) $new->hm_awal);
        $this->assertEquals(8, (float) $new->jam_kerja);
    }
}
