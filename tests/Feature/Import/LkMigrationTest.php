<?php

namespace Tests\Feature\Import;

use App\Models\Account;
use App\Models\Asset;
use App\Models\BusinessUnit;
use App\Models\Client;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\LedgerImport;
use App\Models\User;
use App\Services\Accounting\DepreciationService;
use App\Services\Migration\LkLedgerReader;
use App\Services\Migration\LkMigrationService;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** Migrasi histori pembukuan Excel format "LK EXPEDISI & ALBER" (PT Teravia, 2026-12-08). */
class LkMigrationTest extends TestCase
{
    private Company $company;
    private User $owner;
    private LkLedgerReader $reader;
    private LkMigrationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createTenant();
        $this->owner = $this->createTenantUser($this->company);
        $this->actingAsTenant($this->owner, $this->company);
        $this->reader = app(LkLedgerReader::class);
        $this->service = app(LkMigrationService::class);
    }

    /** Workbook mini: sheet COA (B–D) & JURNAL (mulai baris 8, transaksi dipisah baris kosong). */
    private function file(bool $withProblems = true): string
    {
        $ss = new Spreadsheet();
        $coa = $ss->getActiveSheet()->setTitle('COA');
        $coa->fromArray([
            [null, 'Kode', 'Nama Akun', 'Type'],
            [null, 112001, 'Bank Mandiri 6639', 'Bank'],
            [null, 113001, 'Piutang Usaha', 'Akun Piutang'],
            [null, 121004, 'KENDARAAN TRUCK HINO B-1234-ABC', 'Aktiva Tetap'],
            [null, 121005, 'Akum. Penyusutan Kendaraan Truck B-1234-ABC', 'Akun Akumulasi Penyusutan'],
            [null, 321000, 'Modal Disetor', 'Modal'],
            [null, 400002, 'Pendapatan Sewa Expedisi', 'Pendapatan'],
            [null, 500008, 'BPP Pemeliharaan Kendaraan Expedisi', 'HPP'],
            [null, 630002, 'Biaya Penyusutan Kendaraan', 'Biaya'],
        ]);

        $j = $ss->createSheet()->setTitle('JURNAL');
        $rows = [
            8  => ['2026-04-01', 'Setoran modal', '', '', 112001, 'Bank Mandiri 6639', 500_000_000, null],
            9  => ['2026-04-01', 'Setoran modal', '', '', 321000, 'Modal Disetor', null, 500_000_000],
            11 => ['2026-04-02', 'Beli truck', '', '', 121004, 'KENDARAAN TRUCK HINO B-1234-ABC', 300_000_000, null],
            12 => ['2026-04-02', 'Beli truck', '', '', 112001, 'Bank Mandiri 6639', null, 300_000_000],
            14 => ['2026-04-05', 'Pendapatan atas sewa truck proyek Alpha', '113-001', 'Proyek Alpha', 113001, 'Piutang Usaha', 10_000_000, null],
            15 => ['2026-04-05', 'Pendapatan atas sewa truck proyek Alpha', '', '', 400002, 'Pendapatan Sewa Expedisi', null, 10_000_000],
            17 => ['2026-04-10', 'Ganti oli', 'BP-001', 'Biaya Pemeliharaan Truck B-1234-ABC', 500008, 'BPP Pemeliharaan Kendaraan Expedisi', '3,375,000', null],
            18 => ['2026-04-10', 'Ganti oli', '', '', 112001, 'Bank Mandiri 6639', null, 3_375_000],
            20 => ['2026-05-31', 'Akumulasi depresiasi', '', '', 630002, 'Biaya Penyusutan Kendaraan', 3_125_000, null],
            21 => ['2026-05-31', 'Akumulasi depresiasi', '', '', 121005, 'Akum. Penyusutan Kendaraan Truck B-1234-ABC', null, 3_125_000],
            29 => ['2026-04-20', 'Pendapatan atas sewa truck proyek Alpha', '113-001', 'Proyek Alpha', 113001, 'Piutang Usaha', 8_000_000, null],
            30 => ['2026-04-20', 'Pendapatan atas sewa truck proyek Alpha', '', '', 400002, 'Pendapatan Sewa Expedisi', null, 8_000_000],
        ];
        if ($withProblems) {
            $rows += [
                23 => ['2026-04-30', 'Tidak seimbang', '', '', 500008, 'BPP Pemeliharaan Kendaraan Expedisi', 100_000, null],
                24 => ['2026-04-30', 'Tidak seimbang', '', '', 112001, 'Bank Mandiri 6639', null, 90_000],
                26 => ['2026-04-30', 'Akun kosong', '', '', null, null, 50_000, null],
                27 => ['2026-04-30', 'Akun kosong', '', '', 112001, 'Bank Mandiri 6639', null, 50_000],
                // Akun dikosongkan di Excel tapi polanya sama dengan baris 14/15 & 29/30 → ditebak.
                32 => ['2026-04-25', 'Pendapatan atas sewa truck proyek Beta', '', 'Proyek Beta', null, null, 7_000_000, null],
                33 => ['2026-04-25', 'Pendapatan atas sewa truck proyek Beta', '', '', null, null, null, 7_000_000],
            ];
        }
        foreach ($rows as $r => $vals) {
            array_splice($vals, 1, 0, ['']);   // kolom C = Ref (kosong)
            $j->fromArray([$vals], null, "B{$r}");
        }
        $path = tempnam(sys_get_temp_dir(), 'lk') . '.xlsx';
        (new Xlsx($ss))->save($path);

        return $path;
    }

    private function migrate(string $path, bool $skip = true): LedgerImport
    {
        $data = $this->reader->read($path);
        $this->service->syncCoa($this->company, $data['coa'], collect($data['lines'])->pluck('code')->filter()->unique()->flip());
        $this->service->syncMaster($this->company, $data);
        $plan = $this->service->plan($this->company, $data, $skip);

        return $this->service->importJournal($this->company, $this->owner, $plan, 'lk.xlsx', $data['hash']);
    }

    private function saldo(string $code): float
    {
        return (float) DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')->where('j.company_id', $this->company->id)
            ->where('j.status', 'posted')->where('a.code', $code)->sum(DB::raw('l.debit - l.kredit'));
    }

    public function test_pratinjau_menebak_akun_atau_penampung_dan_mode_lewati(): void
    {
        $data = $this->reader->read($this->file());
        $this->assertContains('nominal debet tersimpan sebagai teks "3,375,000"', collect($data['lines'])->firstWhere('row', 17)['issues']);

        // Default: semua diimpor — tidak ada error, baris bermasalah diberi tanda.
        $plan = $this->service->plan($this->company, $data);
        $this->assertSame([], $plan['errors']);
        $this->assertSame(9, $plan['summary']['importable_entries']);
        $this->assertSame(2, $plan['summary']['review_tebakan']);
        $this->assertSame(2, $plan['summary']['review_penampung']);

        $beta = collect($plan['entries'])->first(fn ($e) => $e['first_row'] === 32);
        $this->assertSame(['113001', '400002'], array_column($beta['lines'], 'code'));
        $this->assertSame(['tebakan', 'tebakan'], array_column($beta['lines'], 'review'));
        $this->assertStringContainsString('2 dari 2 baris', $beta['lines'][1]['review_note']);

        $tidakSeimbang = collect($plan['entries'])->first(fn ($e) => $e['first_row'] === 23);
        $selisih = collect($tidakSeimbang['lines'])->last();
        $this->assertSame(LkMigrationService::SUSPENSE, $selisih['code']);
        $this->assertEquals(10_000, $selisih['credit']);
        $kosong = collect($plan['entries'])->first(fn ($e) => $e['first_row'] === 26);
        $this->assertSame(LkMigrationService::SUSPENSE, $kosong['lines'][0]['code']);

        // --lewati-tanpa-akun: transaksi bermasalah dilewati.
        $skip = $this->service->plan($this->company, $data, true);
        $this->assertSame([], $skip['errors']);
        $this->assertSame(6, $skip['summary']['importable_entries']);
        $this->assertSame(3, $skip['summary']['unclassified_entries']);
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count(), 'pratinjau tidak menulis');
    }

    public function test_migrasi_lengkap_coa_master_jurnal_seimbang(): void
    {
        $batch = $this->migrate($this->file());

        $this->assertSame(6, $batch->entries);
        $bank = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', '112001')->first();
        $this->assertSame('aset', $bank->category);
        $this->assertSame(\App\Enums\AccountRole::Cash, $bank->role);
        $this->assertSame('pendapatan', Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', '400002')->value('category'));

        // Saldo sama dengan Excel (baris bermasalah dilewati).
        $this->assertEquals(500_000_000 - 300_000_000 - 3_375_000, $this->saldo('112001'));
        $this->assertEquals(300_000_000, $this->saldo('121004'));
        $this->assertEquals(-3_125_000, $this->saldo('121005'));
        $this->assertEquals(0, DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('j.company_id', $this->company->id)->sum(DB::raw('l.debit - l.kredit')));

        // Klien dari kode bantu 113, unit dari akun aset tetap.
        $this->assertTrue(Client::withoutGlobalScopes()->where('company_id', $this->company->id)->where('name', 'like', '%Alpha%')->exists());
        $asset = Asset::withoutGlobalScopes()->where('company_id', $this->company->id)->sole();
        $this->assertSame('tercatat', $asset->perolehan);
        $this->assertSame('dump_truck', $asset->type);
        $this->assertEquals(300_000_000, (float) $asset->purchase_price);
        $this->assertSame(96, (int) $asset->useful_life_months);
        $this->assertSame('121005', $asset->akumulasiAccount()->code);
        $this->assertNull($asset->perolehan_journal_id, 'tercatat = tanpa jurnal AST ganda');

        // Lini dari akun pendapatan/HPP; unit dari kode bantu BP & akun aset.
        $sewa = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->where('document_number', 'LK-14')->sole();
        $armd = BusinessUnit::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'ARMD')->value('id');
        $this->assertSame($armd, $sewa->business_unit_id);
        $oli = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->where('document_number', 'LK-17')->sole();
        $this->assertSame($asset->id, $oli->lines()->where('debit', '>', 0)->value('asset_id'));
    }

    public function test_file_sama_tidak_bisa_diimpor_dua_kali_dan_batch_bisa_dibatalkan(): void
    {
        $path = $this->file();
        $batch = $this->migrate($path);

        $again = $this->service->plan($this->company, $this->reader->read($path), true);
        $this->assertStringContainsString('sudah diimpor', implode(' ', $again['errors']));

        $this->assertSame(6, $this->service->rollback($batch));
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->where('document_number', 'like', 'LK-%')->count());
        $this->assertFalse(LedgerImport::withoutGlobalScopes()->whereKey($batch->id)->exists());

        // Impor ulang setelah batal → idempoten (COA & unit tidak dobel).
        $this->migrate($path);
        $this->assertSame(1, Asset::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }

    public function test_penyusutan_tidak_dobel_di_periode_impor(): void
    {
        $this->migrate($this->file(false));
        $svc = app(DepreciationService::class);

        // Batch mencakup Apr–Mei (penyusutan Mei sudah ada di file) → Mei tidak disusutkan lagi.
        $mei = collect($svc->preview($this->company, 2026, 5))->sole();
        $this->assertFalse($mei['eligible']);
        $this->assertStringContainsString('impor histori', $mei['reason']);

        $juni = collect($svc->preview($this->company, 2026, 6))->sole();
        $this->assertTrue($juni['eligible']);
        $this->assertEquals(3_125_000, round($juni['monthly']));
    }

    public function test_umur_dibulatkan_ke_kelompok_fiskal(): void
    {
        $this->assertSame(96, $this->service->standardLife(102));
        $this->assertSame(96, $this->service->standardLife(124));
        $this->assertSame(48, $this->service->standardLife(50));
        $this->assertSame(192, $this->service->standardLife(180));
    }
}
