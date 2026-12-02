<?php

namespace Tests\Feature\Accounting;

use App\Enums\QuickTransactionType;
use App\Filament\Pages\QuickTransaction;
use App\Models\Account;
use App\Models\Company;
use App\Models\User;
use App\Services\Accounting\QuickTransactionService;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Dropdown Jenis Transaksi mengikuti COA tiap PT (masukan 2026-12-02).
 * Posting quick_tx sendiri diverifikasi di MySQL (enum document_type SQLite).
 */
class QuickTransactionCoaTypeTest extends TestCase
{
    private Company $company;
    private User $owner;
    private QuickTransactionService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createTenant();
        $this->owner = $this->createTenantUser($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        Filament::setCurrentPanel('admin');
        $this->svc = app(QuickTransactionService::class);
    }

    private function account(string $code, string $name, string $category, string $sub, ?string $parent = null): Account
    {
        return Account::create(['company_id' => $this->company->id, 'code' => $code, 'parent_code' => $parent, 'name' => $name,
            'category' => $category, 'sub_category' => $sub, 'normal_balance' => $category === 'pendapatan' ? 'kredit' : 'debit', 'is_active' => true]);
    }

    public function test_akun_coa_otomatis_masuk_dropdown(): void
    {
        $sumbangan = $this->account('553100', 'Biaya Sumbangan', 'beban', 'beban_operasional');
        $sewaTruk = $this->account('551700', 'BPP Sewa Truk Luar', 'beban', 'beban_hpp');
        $bunga = $this->account('442100', 'Pendapatan Bunga Bank', 'pendapatan', 'pendapatan_lain');

        $opts = $this->svc->typeOptions($this->company);
        $flat = collect($opts)->collapse();

        $this->assertArrayHasKey(QuickTransactionType::BebanSolar->value, $opts['Jenis bawaan']);
        $this->assertSame('[553100] Biaya Sumbangan', $flat['akun:' . $sumbangan->id]);
        $this->assertArrayHasKey('akun:' . $sewaTruk->id, $opts['Beban Pokok / HPP (dari COA)']);
        $this->assertArrayHasKey('akun:' . $bunga->id, $opts['Pendapatan Lain-lain (dari COA)']);

        // Akun yang sudah punya jenis bawaan & akun penyusutan tidak diulang.
        $solar = Account::where('company_id', $this->company->id)->where('code', '551100')->first();
        $penyusutan = Account::where('company_id', $this->company->id)->where('code', '552100')->first();
        $this->assertFalse($flat->has('akun:' . $solar->id));
        $this->assertFalse($flat->has('akun:' . $penyusutan->id));

        // Jenis induk: beban → Beban Administrasi, pendapatan → Pendapatan Lain.
        $this->assertSame(QuickTransactionType::BebanKantor, $this->svc->resolveType($this->company, 'akun:' . $sumbangan->id)[0]);
        $this->assertSame(QuickTransactionType::PendapatanLain, $this->svc->resolveType($this->company, 'akun:' . $bunga->id)[0]);

        // Akun dinonaktifkan / dijadikan induk → hilang.
        $sumbangan->update(['is_active' => false]);
        $this->assertNull($this->svc->resolveType($this->company, 'akun:' . $sumbangan->id));
        $this->account('551700-01', 'Sewa Truk A', 'beban', 'beban_hpp', '551700');
        $this->assertNull($this->svc->resolveType($this->company, 'akun:' . $sewaTruk->id));
    }

    public function test_aturan_akun_coa_saat_posting(): void
    {
        $bank = Account::create(['company_id' => $this->company->id, 'code' => '111100-01', 'parent_code' => '111100', 'name' => 'Bank BCA',
            'category' => 'aset', 'normal_balance' => 'debit', 'role' => 'cash', 'is_active' => true]);
        $hpp = $this->account('551700', 'BPP Sewa Truk Luar', 'beban', 'beban_hpp');
        $umum = $this->businessUnit($this->company, 'UMUM');

        try {
            $this->svc->post($this->company, QuickTransactionType::BebanKantor, $bank, 100_000, now(), $umum->id, method: 'bank', account: $hpp);
            $this->fail('HPP tidak boleh ke UMUM');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('BPP Sewa Truk Luar adalah HPP', collect($e->errors())->flatten()->first());
        }

        // Akun di luar daftar (mis. akun kas) ditolak walau dikirim langsung.
        try {
            $this->svc->post($this->company, QuickTransactionType::BebanKantor, $bank, 100_000, now(), $umum->id, method: 'bank', account: $bank);
            $this->fail('akun kas bukan jenis transaksi');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('type', $e->errors());
        }

        // Halaman: pilihan akun HPP memunculkan isian Unit.
        Livewire::test(QuickTransaction::class)
            ->fillForm(['type' => 'akun:' . $hpp->id], 'form')
            ->assertFormFieldIsVisible('asset_id', 'form')
            ->assertFormSet(['method' => 'kas'], 'form');
    }
}
