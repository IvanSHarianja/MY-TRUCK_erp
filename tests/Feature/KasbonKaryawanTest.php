<?php

namespace Tests\Feature;

use App\Filament\Resources\EmployeeAdvances\Pages\ListEmployeeAdvances;
use App\Filament\Resources\OperationalCosts\Pages\ListOperationalCosts;
use App\Models\Account;
use App\Models\ArmadaContract;
use App\Models\Asset;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeAdvanceEntry;
use App\Models\JournalEntry;
use App\Models\OperationalCostRequest;
use App\Models\RitLog;
use App\Models\User;
use App\Services\Accounting\EmployeeAdvanceService;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\OperationalCostRequestService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** Kasbon karyawan: dicairkan keuangan, dipotong dari uang jalan / gaji (masukan 2026-11-26). */
class KasbonKaryawanTest extends TestCase
{
    private Company $company;
    private User $owner;
    private Employee $budi;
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
        $this->budi = Employee::create(['company_id' => $this->company->id, 'employee_id' => 'DRV-1', 'name' => 'Budi', 'position' => 'driver', 'is_active' => true]);
    }

    private function kasbon(int $amount): EmployeeAdvanceEntry
    {
        return app(EmployeeAdvanceService::class)->give($this->company, $this->owner, [
            'employee_id' => $this->budi->id, 'tanggal' => '2026-11-20', 'amount' => $amount, 'cash_account_id' => $this->bank->id, 'keterangan' => 'Berobat',
        ]);
    }

    private function biayaMenunggu(int $uangJalan): OperationalCostRequest
    {
        $truck = Asset::create(['company_id' => $this->company->id, 'asset_code' => 'DT-01', 'name' => 'Hino', 'type' => 'dump_truck',
            'purchase_date' => '2024-01-01', 'purchase_price' => 1, 'salvage_value' => 0, 'useful_life_months' => 96, 'status' => 'aktif']);
        $contract = ArmadaContract::create(['company_id' => $this->company->id, 'contract_number' => 'KA-1', 'client_id' => $this->createClient($this->company)->id,
            'tipe_kontrak' => 'all_in', 'route_description' => 'A → B', 'tarif_per_rit' => 300_000, 'status' => 'aktif', 'started_at' => '2026-01-01', 'created_by' => $this->owner->id]);
        $log = RitLog::create(['company_id' => $this->company->id, 'armada_contract_id' => $contract->id, 'asset_id' => $truck->id,
            'driver_id' => $this->budi->id, 'log_date' => '2026-11-21', 'rit_count' => 3, 'created_by' => $this->owner->id]);

        return app(OperationalCostRequestService::class)->syncFromLog($log, ['uang_jalan' => $uangJalan], $this->owner);
    }

    private function saldo(string $code): float
    {
        return (float) JournalEntry::query()->join('journal_entry_lines as l', 'l.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')->where('journal_entries.status', 'posted')
            ->where('journal_entries.document_type', '!=', 'pembalik')->where('a.code', $code)
            ->sum(\Illuminate\Support\Facades\DB::raw('l.debit - l.kredit'));
    }

    public function test_cairkan_kasbon_lewat_menu(): void
    {
        Livewire::test(ListEmployeeAdvances::class)
            ->callAction('give', ['employee_id' => $this->budi->id, 'tanggal' => '2026-11-20', 'amount' => '500000', 'cash_account_id' => $this->bank->id, 'keterangan' => 'Berobat'])
            ->assertHasNoActionErrors();

        $this->assertEquals(500_000, app(EmployeeAdvanceService::class)->balance($this->budi->id));
        $this->assertEquals(500_000, $this->saldo('111280'), 'Piutang Karyawan');
        $this->assertEquals(-500_000, $this->saldo('111100-01'));
        $this->assertSame('KSB-' . EmployeeAdvanceEntry::sole()->id, EmployeeAdvanceEntry::sole()->journalEntry->document_number);
        Livewire::test(ListEmployeeAdvances::class)->assertSee('Budi Rp 500.000');
    }

    /** Biaya admin transfer ditanggung perusahaan: tidak menambah kasbon, ikut batal bersama kasbon. */
    public function test_kasbon_dengan_biaya_admin_transfer(): void
    {
        Livewire::test(ListEmployeeAdvances::class)
            ->callAction('give', ['employee_id' => $this->budi->id, 'tanggal' => '2026-11-20', 'amount' => '500000', 'admin_fee' => '2500',
                'cash_account_id' => $this->bank->id, 'keterangan' => 'Berobat'])
            ->assertHasNoActionErrors();

        $this->assertEquals(500_000, app(EmployeeAdvanceService::class)->balance($this->budi->id), 'kasbon tetap sebesar nominal');
        $this->assertEquals(500_000, $this->saldo('111280'));
        $this->assertEquals(2_500, $this->saldo('552500'), 'Beban Administrasi');
        $this->assertEquals(-502_500, $this->saldo('111100-01'), 'kas keluar = kasbon + biaya admin');
        $this->assertEquals(502_500, (float) EmployeeAdvanceEntry::sole()->journalEntry->total_amount);

        app(EmployeeAdvanceService::class)->cancel(EmployeeAdvanceEntry::sole());
        $this->assertEquals(0, $this->saldo('552500'), 'biaya admin ikut dibalik');
        $this->assertEquals(0, $this->saldo('111100-01'));
    }

    /** Transaksi & Beban → Beban Gaji: Potong Kasbon terisi otomatis sisa kasbon, maks. nominal (masukan 2026-12-09). */
    public function test_potong_kasbon_terisi_otomatis_di_beban_gaji(): void
    {
        $this->kasbon(200_000);

        Livewire::test(\App\Filament\Pages\QuickTransaction::class)
            ->fillForm(['type' => \App\Enums\QuickTransactionType::BebanGaji->value, 'method' => 'bank'], 'form')
            ->fillForm(['employee_id' => $this->budi->id], 'form')
            ->assertFormSet(['potong_kasbon' => '200000'], 'form')
            ->fillForm(['amount' => '150000'], 'form')
            ->assertFormSet(['potong_kasbon' => '150000'], 'form');
    }

    public function test_bayar_massal_memotong_kasbon_secara_bawaan(): void
    {
        $this->kasbon(200_000);
        $req = $this->biayaMenunggu(500_000);

        Livewire::test(ListOperationalCosts::class)
            ->selectTableRecords([$req->id])
            ->callAction(TestAction::make('payBulk')->table()->bulk(), ['paid_date' => '2026-11-22', 'cash_account_id' => $this->bank->id])
            ->assertHasNoActionErrors();

        $this->assertSame('dibayar', $req->fresh()->status);
        $this->assertEquals(0, app(EmployeeAdvanceService::class)->balance($this->budi->id));
        $this->assertEquals(-200_000 - 300_000, $this->saldo('111100-01'), 'kasbon 200rb + uang jalan bersih 300rb');
    }

    public function test_potong_kasbon_saat_bayar_biaya_operasional_dan_batal_bayar(): void
    {
        $this->kasbon(200_000);
        $req = $this->biayaMenunggu(500_000);

        // Modal Bayar: usulan potongan = sisa kasbon.
        Livewire::test(ListOperationalCosts::class)
            ->mountAction(TestAction::make('pay')->table($req))
            ->assertSchemaStateSet(['potong_kasbon' => '200000'], 'mountedActionSchema0')
            ->setActionData(['paid_date' => '2026-11-22', 'cash_account_id' => $this->bank->id])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $req->refresh();
        $this->assertSame('dibayar', $req->status);
        $lines = $req->journalEntry->lines;
        $this->assertEquals(300_000, (float) $lines->firstWhere('account_id', $this->bank->id)->kredit, 'kas keluar = 500rb − 200rb');
        $this->assertEquals(0, app(EmployeeAdvanceService::class)->balance($this->budi->id));
        $this->assertEquals(0, $this->saldo('111280'));
        $this->assertEquals(500_000, $this->saldo('551200'), 'beban tetap penuh');

        // Batal bayar → potongan hilang, sisa kasbon kembali.
        app(OperationalCostRequestService::class)->cancel($req);
        $this->assertEquals(200_000, app(EmployeeAdvanceService::class)->balance($this->budi->id));
        $this->assertSame(0, EmployeeAdvanceEntry::where('jenis', 'potongan')->count());
    }

    public function test_aturan_potongan_dan_batal_kasbon(): void
    {
        $k = $this->kasbon(100_000);
        $req = $this->biayaMenunggu(500_000);

        try {
            app(OperationalCostRequestService::class)->pay($req, $this->owner,
                ['paid_date' => '2026-11-22', 'cash_account_id' => $this->bank->id, 'potong_kasbon' => 150_000]);
            $this->fail('potongan melebihi sisa kasbon');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('potong_kasbon', $e->errors());
        }

        app(OperationalCostRequestService::class)->pay($req->fresh(), $this->owner,
            ['paid_date' => '2026-11-22', 'cash_account_id' => $this->bank->id, 'potong_kasbon' => 60_000]);
        $this->assertEquals(40_000, app(EmployeeAdvanceService::class)->balance($this->budi->id));

        try {
            app(EmployeeAdvanceService::class)->cancel($k);
            $this->fail('kasbon yang sudah dipotong tidak bisa dibatalkan');
        } catch (ValidationException) {
        }
        try {
            app(JournalService::class)->void($k->journalEntry, 'x');
            $this->fail('jurnal kasbon tidak bisa di-void dari Jurnal Umum');
        } catch (ValidationException) {
        }
    }
}
