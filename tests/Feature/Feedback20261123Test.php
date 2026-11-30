<?php

namespace Tests\Feature;

use App\Enums\QuickTransactionType;
use App\Models\Account;
use App\Models\ArmadaMobilization;
use App\Models\Asset;
use App\Models\BusinessUnit;
use App\Models\Client;
use App\Models\Company;
use App\Models\Debt;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\RentalContract;
use App\Models\RentalLog;
use App\Models\User;
use App\Services\Accounting\DebtService;
use App\Services\Accounting\EmployeeDebtReportService;
use App\Services\Accounting\InvoiceService;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\QuickTransactionService;
use App\Services\Accounting\ReceivableReportService;
use App\Services\Accounting\RentalContractService;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Masukan atasan 2026-11-23 (7 poin). */
class Feedback20261123Test extends TestCase
{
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
        $this->bank = $this->postableAccount($this->company, '111100');
    }

    private function debtData(array $extra = []): array
    {
        return array_merge([
            'jenis' => 'bank', 'kreditur' => 'Bank BRI',
            'payable_account_id' => $this->postableAccount($this->company, '222110')->id,
            'pokok' => 12_000_000, 'tenor_bulan' => 3,
            'tanggal_mulai' => '2026-11-01', 'jatuh_tempo_pertama' => '2026-12-01',
        ], $extra);
    }

    // ── Hutang: bunga nominal & jadwal tidak sama ───────────────────────

    public function test_bunga_nominal_per_bulan(): void
    {
        $debt = app(DebtService::class)->create($this->company, $this->owner,
            $this->debtData(['bunga_mode' => 'nominal', 'bunga_nominal' => 175_000]));

        $this->assertSame('nominal', $debt->bunga_mode);
        $this->assertEquals([175_000, 175_000, 175_000], $debt->installments->pluck('bunga')->map(fn ($b) => (float) $b)->all());
        $this->assertEquals(12_000_000, $debt->installments->sum('pokok'));
    }

    public function test_jadwal_manual_tiap_cicilan_beda(): void
    {
        $debt = app(DebtService::class)->create($this->company, $this->owner, $this->debtData([
            'jadwal' => [
                ['due_date' => '2027-01-15', 'pokok' => 2_000_000, 'bunga' => 80_000],
                ['due_date' => '2026-12-15', 'pokok' => 6_000_000, 'bunga' => 150_000],
                ['due_date' => '2027-02-15', 'pokok' => 4_000_000, 'bunga' => 0],
            ],
        ]));

        $this->assertSame('manual', $debt->bunga_mode);
        $this->assertSame(3, $debt->tenor_bulan);
        $rows = $debt->installments;
        $this->assertSame('2026-12-15', $rows[0]->due_date->toDateString(), 'diurutkan menurut jatuh tempo');
        $this->assertEquals([6_000_000, 2_000_000, 4_000_000], $rows->pluck('pokok')->map(fn ($v) => (float) $v)->all());
        $this->assertEquals([150_000, 80_000, 0], $rows->pluck('bunga')->map(fn ($v) => (float) $v)->all());

        $this->expectException(ValidationException::class);
        app(DebtService::class)->create($this->company, $this->owner, $this->debtData([
            'jadwal' => [['due_date' => '2026-12-15', 'pokok' => 5_000_000]],   // ≠ pokok 12 jt
        ]));
    }

    public function test_form_catat_hutang_jadwal_manual_dan_halaman_hutang_karyawan(): void
    {
        $lw = \Livewire\Livewire::test(\App\Filament\Resources\Debts\Pages\CreateDebt::class)
            ->fillForm([
                'jenis' => 'leasing', 'kreditur' => 'Mandiri Tunas Finance',
                'payable_account_id' => $this->postableAccount($this->company, '222100')->id,
                'tanggal_mulai' => '2026-11-01', 'jatuh_tempo_pertama' => '2026-12-01', 'asal' => 'tercatat',
                'bunga_mode' => 'nominal', 'bunga_nominal' => '150.000',
            ])
            // Daftar cicilan langsung muncul begitu pokok & tenor diisi — tanpa simpan dulu.
            ->set('data.tenor_bulan', 3)
            ->set('data.pokok', '10.000.000');

        $jadwal = $lw->get('data.jadwal');
        $this->assertCount(3, $jadwal);
        $this->assertSame(['3.333.333', '3.333.333', '3.333.334'], array_column(array_values($jadwal), 'pokok'));
        $this->assertSame(['150.000', '150.000', '150.000'], array_column(array_values($jadwal), 'bunga'));
        [$k1, $k2, $k3] = array_keys($jadwal);

        // Cicilan 1 diubah → selisih pokok diserap cicilan terakhir, total tetap 10 jt.
        $lw->set("data.jadwal.{$k1}.pokok", '5.000.000')
            ->set("data.jadwal.{$k2}.bunga", '90.000');
        $this->assertSame('1.666.667', $lw->get("data.jadwal.{$k3}.pokok"));
        // Cicilan terakhir diubah → selisihnya diserap cicilan sebelumnya.
        $lw->set("data.jadwal.{$k3}.pokok", '2.000.000');
        $this->assertSame('3.000.000', $lw->get("data.jadwal.{$k2}.pokok"));

        $lw->call('create')->assertHasNoFormErrors();

        $debt = Debt::sole();
        $this->assertSame('manual', $debt->bunga_mode);
        $this->assertEquals([5_000_000, 3_000_000, 2_000_000], $debt->installments->pluck('pokok')->map(fn ($v) => (float) $v)->all());
        $this->assertEquals([150_000, 90_000, 150_000], $debt->installments->pluck('bunga')->map(fn ($v) => (float) $v)->all());

        // Jadwal tidak diubah → tetap tercatat dengan cara hitung bunga aslinya.
        \Livewire\Livewire::test(\App\Filament\Resources\Debts\Pages\CreateDebt::class)
            ->fillForm([
                'jenis' => 'bank', 'kreditur' => 'Bank BRI',
                'payable_account_id' => $this->postableAccount($this->company, '222110')->id,
                'tanggal_mulai' => '2026-11-01', 'jatuh_tempo_pertama' => '2026-12-01', 'bunga_pct' => 6, 'asal' => 'tercatat',
            ])
            ->set('data.tenor_bulan', 2)
            ->set('data.pokok', '6.000.000')
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame('persen', Debt::where('kreditur', 'Bank BRI')->value('bunga_mode'));

        \Livewire\Livewire::test(\App\Filament\Resources\Debts\Pages\EmployeeDebtReport::class)
            ->assertOk()
            ->assertSee('Tidak ada hutang ke karyawan');
    }

    public function test_ubah_cicilan_selisih_pokok_ke_cicilan_terakhir(): void
    {
        $svc = app(DebtService::class);
        $debt = $svc->create($this->company, $this->owner, $this->debtData());
        [$first, , $last] = $debt->installments->all();

        $svc->updateInstallment($first, ['due_date' => '2026-12-05', 'pokok' => 5_000_000, 'bunga' => 99_000]);

        $this->assertEquals(5_000_000, (float) $first->fresh()->pokok);
        $this->assertEquals(99_000, (float) $first->fresh()->bunga);
        $this->assertEquals(3_000_000, (float) $last->fresh()->pokok, '4 jt − 1 jt selisih');
        $this->assertEquals(12_000_000, (float) $debt->installments()->sum('pokok'));

        // Cicilan yang sudah dibayar tidak bisa diubah.
        $svc->pay($first->fresh(), $this->owner, ['paid_date' => '2026-12-05', 'cash_account_id' => $this->bank->id]);
        $this->expectException(ValidationException::class);
        $svc->updateInstallment($first->fresh(), ['pokok' => 1]);
    }

    // ── Hutang ke karyawan ──────────────────────────────────────────────

    public function test_laporan_hutang_ke_karyawan(): void
    {
        $budi = Employee::create(['company_id' => $this->company->id, 'employee_id' => 'DRV-1', 'name' => 'Budi', 'position' => 'driver', 'is_active' => true]);
        $gaji = $this->postableAccount($this->company, '221120');
        $svc = app(DebtService::class);
        foreach ([[500_000, '2026-11-10'], [300_000, '2099-01-01']] as [$amt, $due]) {
            $svc->create($this->company, $this->owner, [
                'jenis' => 'karyawan', 'kreditur' => 'Budi', 'employee_id' => $budi->id, 'payable_account_id' => $gaji->id,
                'pokok' => $amt, 'tenor_bulan' => 1, 'tanggal_mulai' => '2026-11-01', 'jatuh_tempo_pertama' => $due,
            ]);
        }
        $svc->create($this->company, $this->owner, $this->debtData());   // hutang bank tidak ikut

        $r = app(EmployeeDebtReportService::class)->build($this->company->id);

        $this->assertCount(1, $r['rows']);
        $this->assertSame('Budi', $r['rows'][0]['name']);
        $this->assertEquals(800_000, $r['total_sisa']);
        $this->assertEquals(500_000, $r['total_telat']);
        $this->assertTrue(Debt::where('jenis', 'karyawan')->first()->employee->is($budi));
    }

    public function test_transaksi_belum_dibayar_ke_karyawan_wajib_pilih_karyawan(): void
    {
        $armd = BusinessUnit::where('code', 'ARMD')->value('id');
        $this->assertContains('karyawan', QuickTransactionType::BebanUangJalan->allowedMethods());
        $this->assertContains('karyawan', QuickTransactionType::BebanGaji->allowedMethods());

        try {
            app(QuickTransactionService::class)->post($this->company, QuickTransactionType::BebanUangJalan,
                $this->postableAccount($this->company, '221120'), 250_000, now(), $armd, method: 'karyawan');
            $this->fail('Karyawan wajib dipilih');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('employee_id', $e->errors());
        }
    }

    public function test_rincian_per_unit_harus_sama_dengan_nominal(): void
    {
        $a = Asset::create(['company_id' => $this->company->id, 'asset_code' => 'DT-1', 'name' => 'DT 1', 'type' => 'dump_truck',
            'purchase_date' => '2024-01-01', 'purchase_price' => 1, 'salvage_value' => 0, 'useful_life_months' => 12, 'status' => 'aktif']);
        $armd = BusinessUnit::where('code', 'ARMD')->value('id');

        try {
            app(QuickTransactionService::class)->post($this->company, QuickTransactionType::BebanSparepart, $this->bank, 1_000_000,
                now(), $armd, method: 'bank', allocations: [['asset_id' => $a->id, 'amount' => 600_000]]);
            $this->fail('Total rincian harus sama dengan nominal');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('allocations', $e->errors());
        }
    }

    // ── Termin bayar per customer ───────────────────────────────────────

    public function test_jatuh_tempo_mengikuti_termin_klien_dan_tampil_di_laporan(): void
    {
        $client = $this->createClient($this->company, ['termin_bayar_hari' => 14]);
        $this->assertSame('2026-11-15', Client::dueDateFor($client->id, '2026-11-01')->toDateString());
        $this->assertSame('2026-12-01', Client::dueDateFor(null, '2026-11-01')->toDateString(), 'default 30 hari');

        [$contract] = $this->rental($client);
        $invoice = app(RentalContractService::class)->tagih($contract, Carbon::parse('2026-11-01'));
        $this->assertSame('2026-11-15', $invoice->due_date->toDateString());

        $aging = app(ReceivableReportService::class)->agingByClient($this->company->id, Carbon::parse('2026-11-20'));
        $row = $aging->firstWhere('client_id', $client->id);
        $this->assertSame(14, $row['termin']);
        $this->assertSame('2026-11-15', $row['next_due']->toDateString());
    }

    // ── Mobilisasi di Kontrak Rental → pendapatan ARMD ──────────────────

    /** @return array{0: RentalContract, 1: Asset} */
    private function rental(?Client $client = null, bool $withLog = true): array
    {
        $exca = Asset::create(['company_id' => $this->company->id, 'asset_code' => 'EX-1', 'name' => 'Excavator', 'type' => 'excavator',
            'purchase_date' => '2024-01-01', 'purchase_price' => 1, 'salvage_value' => 0, 'useful_life_months' => 12, 'status' => 'aktif']);
        $contract = RentalContract::create([
            'company_id' => $this->company->id, 'contract_number' => 'RN-' . random_int(100, 999),
            'client_id' => ($client ?? $this->createClient($this->company))->id, 'asset_id' => $exca->id,
            'tipe_rental' => 'alat_saja', 'tarif_per_jam' => 400_000, 'billed_jam' => 0, 'status' => 'aktif',
            'started_at' => '2026-10-01', 'created_by' => $this->owner->id,
        ]);
        if ($withLog) {
            RentalLog::create(['company_id' => $this->company->id, 'rental_contract_id' => $contract->id, 'asset_id' => $exca->id,
                'log_date' => '2026-10-20', 'hm_awal' => 100, 'hm_akhir' => 110, 'jam_kerja' => 10, 'created_by' => $this->owner->id]);
        }

        return [$contract->fresh(), $exca];
    }

    private function revenueBy(string $buCode, string $accountCode): float
    {
        return (float) JournalEntry::query()
            ->join('journal_entry_lines as jl', 'jl.journal_entry_id', '=', 'journal_entries.id')
            ->join('business_units as bu', 'bu.id', '=', 'journal_entries.business_unit_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->where('journal_entries.status', 'posted')
            ->where('bu.code', $buCode)->where('a.code', $accountCode)
            ->sum('jl.kredit');
    }

    public function test_mobilisasi_kontrak_rental_satu_invoice_pendapatan_armada(): void
    {
        [$contract] = $this->rental();
        $truck = Asset::create(['company_id' => $this->company->id, 'asset_code' => 'SL-1', 'name' => 'Self Loader', 'type' => 'dump_truck',
            'purchase_date' => '2024-01-01', 'purchase_price' => 1, 'salvage_value' => 0, 'useful_life_months' => 12, 'status' => 'aktif']);
        ArmadaMobilization::create(['company_id' => $this->company->id, 'rental_contract_id' => $contract->id, 'tanggal' => '2026-10-19',
            'jenis' => 'mobilisasi', 'alat_diangkut' => 'Excavator PC 75', 'asset_id' => $truck->id, 'amount' => 2_500_000, 'created_by' => $this->owner->id]);

        $invoice = app(RentalContractService::class)->tagih($contract, Carbon::parse('2026-10-31'));

        $this->assertEquals(6_500_000, (float) $invoice->amount, '10 jam × 400rb + mobilisasi 2,5 jt');
        $this->assertStringContainsString('Mobilisasi', $invoice->description);
        $this->assertEquals(4_000_000, $this->revenueBy('RENT', '441100'));
        $this->assertEquals(2_500_000, $this->revenueBy('ARMD', '441200'), 'Mobilisasi = pendapatan Armada');
        $mobLine = JournalEntry::where('document_number', $invoice->invoice_number . '-MOB')->firstOrFail()->lines->firstWhere('kredit', '>', 0);
        $this->assertSame($truck->id, $mobLine->asset_id, 'Laba Rugi per Unit truk');

        // Jurnal bagian mobilisasi tidak bisa di-void sendiri.
        try {
            app(JournalService::class)->void(JournalEntry::where('document_number', $invoice->invoice_number . '-MOB')->first(), 'x');
            $this->fail('Harus ditolak');
        } catch (ValidationException) {
        }

        // Void invoice → kedua jurnal batal, mobilisasi bisa ditagih ulang.
        app(InvoiceService::class)->void($invoice, 'salah');
        $this->assertEquals(0, $this->revenueBy('ARMD', '441200'), 'jurnal mobilisasi ikut void');
        $this->assertSame('void', JournalEntry::where('document_number', $invoice->invoice_number . '-MOB')->value('status'));
        $this->assertNull(ArmadaMobilization::first()->invoice_id);
        $this->assertTrue($contract->fresh()->hasUnbilledMobilization());
    }

    public function test_kontrak_rental_hanya_mobilisasi_tetap_bisa_ditagih(): void
    {
        [$contract] = $this->rental(null, withLog: false);
        ArmadaMobilization::create(['company_id' => $this->company->id, 'rental_contract_id' => $contract->id, 'tanggal' => '2026-10-19',
            'jenis' => 'demobilisasi', 'alat_diangkut' => 'Excavator', 'amount' => 1_800_000, 'created_by' => $this->owner->id]);

        $invoice = app(RentalContractService::class)->tagih($contract, Carbon::parse('2026-10-31'));

        $this->assertSame('terbit', $invoice->status);
        $this->assertEquals(1_800_000, $this->revenueBy('ARMD', '441200'));
        $this->assertEquals(0, $this->revenueBy('RENT', '441100'));
        $this->assertSame(Invoice::find($invoice->id)->journal_entry_id, JournalEntry::where('document_number', $invoice->invoice_number)->value('id'));
    }

    // ── Kredit anuitas (jadwal angsuran BPR, masukan 2026-11-26) ────────

    public function test_kredit_anuitas_sama_dengan_jadwal_bank(): void
    {
        // Jadwal BPR: pinjaman 1 M, 10%/th, 48 bln, realisasi 24/09/2026.
        $lw = \Livewire\Livewire::test(\App\Filament\Resources\Debts\Pages\CreateDebt::class)
            ->fillForm([
                'jenis' => 'bank', 'kreditur' => 'BPR Bank Gunung Slamet',
                'payable_account_id' => $this->postableAccount($this->company, '222110')->id,
                'tanggal_mulai' => '2026-09-24', 'jatuh_tempo_pertama' => '2026-10-24', 'asal' => 'tercatat',
                'bunga_mode' => 'anuitas', 'bunga_pct' => 10,
            ])
            ->set('data.tenor_bulan', 48)
            ->set('data.pokok', '1.000.000.000');

        $rows = array_values($lw->get('data.jadwal'));
        $this->assertCount(48, $rows);
        $this->assertSame(['17.029.600', '8.333.400'], [$rows[0]['pokok'], $rows[0]['bunga']]);
        $this->assertSame(['17.171.500', '8.191.500'], [$rows[1]['pokok'], $rows[1]['bunga']]);
        $this->assertSame(['21.306.700', '4.056.300'], [$rows[27]['pokok'], $rows[27]['bunga']], 'angsuran ke-28 sesuai halaman 1 jadwal bank');
        $this->assertSame('2029-01-24', $rows[27]['due_date']);

        $lw->call('create')->assertHasNoFormErrors();

        $debt = Debt::sole();
        $this->assertSame('anuitas', $debt->bunga_mode, 'jadwal tidak diubah → tetap tercatat anuitas');
        $this->assertEquals(10, $debt->bunga_pct);
        $this->assertEquals(1_000_000_000, $debt->installments->sum('pokok'));
        $first = $debt->installments->first();
        $this->assertSame(25_363_000, $first->total(), 'angsuran tetap Rp 25.363.000');
        $this->assertSame(25_363_000, $debt->installments[26]->total());
    }
}
