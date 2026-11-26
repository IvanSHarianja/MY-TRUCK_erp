<?php

namespace Tests\Feature\Accounts;

use App\Enums\AccountRole;
use App\Enums\QuickTransactionType;
use App\Filament\Resources\Accounts\Pages\ImportUpdateAccounts;
use App\Models\Account;
use App\Models\Company;
use App\Models\User;
use App\Services\Accounting\QuickTransactionService;
use App\Services\Import\CoaSyncService;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** Export COA ke Excel & update COA PT lain / PT yang sama dari file itu (masukan 2026-11-26). */
class CoaSyncTest extends TestCase
{
    private Company $a;
    private Company $b;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->createTenant(['name' => 'PT A']);
        $this->b = $this->createTenant(['name' => 'PT B']);
        $this->owner = $this->createTenantUser($this->a);
        $this->b->users()->attach($this->owner->id, ['role' => 'owner', 'is_active' => true]);
        $this->actingAsTenant($this->owner, $this->a);
        Filament::setCurrentPanel('admin');
    }

    private function exportTo(int $companyId): string
    {
        $path = tempnam(sys_get_temp_dir(), 'coa') . '.xlsx';
        (new Xlsx(app(CoaSyncService::class)->export($companyId)))->save($path);

        return $path;
    }

    public function test_export_berisi_semua_akun_dan_bisa_dibaca_ulang(): void
    {
        $path = $this->exportTo($this->a->id);
        $sheet = IOFactory::load($path)->getSheet(0);
        $this->assertSame(array_keys(CoaSyncService::COLUMNS), array_slice($sheet->toArray()[0], 0, 10));
        $this->assertSame(Account::withoutGlobalScopes()->where('company_id', $this->a->id)->count() + 1, $sheet->getHighestRow());

        // File export PT itu sendiri: semua akun "sama", tidak ada perubahan.
        $p = app(CoaSyncService::class)->preview($this->a->id, $path);
        $this->assertSame(0, $p['summary']['error']);
        $this->assertSame(0, $p['summary']['baru'] + $p['summary']['diubah']);
    }

    public function test_samakan_coa_pt_lain_dari_file_export(): void
    {
        // PT A dirapikan: rekening bank baru, nama & peran diubah, satu akun dinonaktifkan.
        Account::create(['company_id' => $this->a->id, 'code' => '111100-01', 'parent_code' => '111100', 'name' => 'Bank BCA 123',
            'category' => 'aset', 'normal_balance' => 'debit', 'role' => 'cash', 'is_active' => true]);
        Account::withoutGlobalScopes()->where('company_id', $this->a->id)->where('code', '552500')->update(['name' => 'Beban Admin & Umum Kantor']);
        Account::withoutGlobalScopes()->where('company_id', $this->a->id)->where('code', '553000')->update(['is_active' => false]);

        $path = $this->exportTo($this->a->id);
        $p = app(CoaSyncService::class)->preview($this->b->id, $path);
        $this->assertSame(1, $p['summary']['baru']);
        $this->assertSame(2, $p['summary']['diubah']);
        $ubah = collect($p['rows'])->firstWhere('code', '552500');
        $this->assertSame('Beban Admin & Umum Kantor', $ubah['changes']['name']['ke']);

        $r = app(CoaSyncService::class)->commit($this->b->id, $path);
        $this->assertSame(['baru' => 1, 'diubah' => 2], $r);
        $bca = Account::withoutGlobalScopes()->where('company_id', $this->b->id)->where('code', '111100-01')->first();
        $this->assertSame('Bank BCA 123', $bca->name);
        $this->assertSame(AccountRole::Cash, $bca->role);
        $this->assertSame('111100', $bca->parent_code);
        $this->assertFalse((bool) Account::withoutGlobalScopes()->where('company_id', $this->b->id)->where('code', '553000')->value('is_active'));
    }

    public function test_baris_bermasalah_ditolak_semua(): void
    {
        // Akun yang sudah punya jurnal tidak boleh ganti kategori; peran tak dikenal ditolak.
        $this->makeJournalEntry($this->a, [
            ['account_id' => $this->postableAccount($this->a, '441100')->id, 'debit' => 0, 'kredit' => 1000],
            ['account_id' => $this->postableAccount($this->a, '111100')->id, 'debit' => 1000, 'kredit' => 0],
        ]);
        $path = $this->exportTo($this->a->id);
        $book = IOFactory::load($path);
        $sheet = $book->getSheet(0);
        foreach ($sheet->getRowIterator(2) as $row) {
            $i = $row->getRowIndex();
            if ((string) $sheet->getCell("A{$i}")->getValue() === '441100') {
                $sheet->setCellValue("C{$i}", 'beban');
            }
            if ((string) $sheet->getCell("A{$i}")->getValue() === '552500') {
                $sheet->setCellValue("G{$i}", 'Peran Ngawur');
            }
        }
        (new Xlsx($book))->save($path);

        $p = app(CoaSyncService::class)->preview($this->a->id, $path);
        $this->assertSame(2, $p['summary']['error']);
        $this->assertStringContainsString('sudah punya jurnal', implode(' ', collect($p['rows'])->firstWhere('code', '441100')['errors']));

        $this->expectException(ValidationException::class);
        app(CoaSyncService::class)->commit($this->a->id, $path);
    }

    public function test_halaman_import_update_dan_tombol_export(): void
    {
        $this->get(route('export.coa', ['tenant' => $this->a->slug]))->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        Livewire::test(ImportUpdateAccounts::class)->assertOk()->assertSee('Baca');
    }

    public function test_biaya_admin_transfer_hanya_untuk_kas_bank(): void
    {
        try {
            app(QuickTransactionService::class)->post($this->a, QuickTransactionType::BebanSparepart,
                $this->postableAccount($this->a, '221100'), 100_000, now(),
                \App\Models\BusinessUnit::where('code', 'ARMD')->value('id'), method: 'utang', adminFee: 2_500);
            $this->fail('biaya admin untuk metode utang harus ditolak');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('admin_fee', $e->errors());
        }
    }
}
