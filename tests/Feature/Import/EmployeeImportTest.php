<?php

namespace Tests\Feature\Import;

use App\Filament\Resources\Employees\Pages\ImportEmployees;
use App\Models\Asset;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\Import\EmployeeImportService;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** Import Karyawan dari Excel (masukan 2026-12-02, format "Daftar Karyawan Teravia"). */
class EmployeeImportTest extends TestCase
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

    private function file(array $rows): string
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $sheet->fromArray(array_merge([
            ['DAFTAR KARYAWAN PT.TERAVIA', null, null, null],
            ['NO', 'NAMA', 'JABATAN', 'TUGAS'],
        ], $rows));
        $path = tempnam(sys_get_temp_dir(), 'emp') . '.xlsx';
        (new Xlsx($ss))->save($path);

        return $path;
    }

    private function asset(string $code, string $name, ?string $plate): Asset
    {
        return Asset::create(['company_id' => $this->company->id, 'asset_code' => $code, 'name' => $name, 'type' => 'dump_truck',
            'plate_number' => $plate, 'purchase_date' => '2024-01-01', 'purchase_price' => 0, 'salvage_value' => 0,
            'useful_life_months' => 96, 'status' => 'aktif']);
    }

    public function test_pratinjau_dan_import_format_teravia(): void
    {
        $dt = $this->asset('DT 002', 'Toyota Rino Dump', 'R 1855 BS');
        $exc = $this->asset('EXC-001', 'Excavator Hyunday XG-60', null);
        Employee::create(['company_id' => $this->company->id, 'employee_id' => 'DRV-001', 'name' => 'Budi', 'position' => 'driver', 'is_active' => true]);

        $path = $this->file([
            [1, 'ROSYID BASALAMAH', null, null],
            [2, 'MP.HANDOYO', 'KEUANGAN', null],
            [3, 'KARSONO', 'Opt', 'Excavator Hyunday XG-60'],
            [4, 'ANGGA', 'Opt', 'Vibro SV 512 D'],
            [5, 'SITUN', 'Driver', 'DT 002 R 1855 BS'],
            [6, 'budi', 'Driver', null],
        ]);

        $p = app(EmployeeImportService::class)->preview($this->company->id, $path);
        $rows = collect($p['rows'])->keyBy('name');
        $this->assertSame(['total' => 6, 'import' => 5, 'skip' => 1, 'unmatched' => 1], $p['summary']);
        $this->assertSame('lainnya', $rows['ROSYID BASALAMAH']['position']);
        $this->assertSame('admin', $rows['MP.HANDOYO']['position']);
        $this->assertSame(['operator', 'OPR-001', $exc->id], [$rows['KARSONO']['position'], $rows['KARSONO']['nik'], $rows['KARSONO']['asset_id']]);
        $this->assertNull($rows['ANGGA']['asset_id']);
        $this->assertSame(['DRV-002', $dt->id], [$rows['SITUN']['nik'], $rows['SITUN']['asset_id']], 'nomor NIK melanjutkan DRV-001');
        $this->assertSame('nama sudah ada', $rows['budi']['skip']);

        $r = app(EmployeeImportService::class)->commit($this->company->id, $path);
        $this->assertSame(5, $r['imported']);
        $this->assertSame($dt->id, Employee::where('name', 'SITUN')->value('assigned_asset_id'));
        $this->assertSame(6, Employee::count());

        // Import ulang file yang sama → semua dilewati.
        $this->assertSame(0, app(EmployeeImportService::class)->preview($this->company->id, $path)['summary']['import']);
    }

    public function test_halaman_import_karyawan(): void
    {
        $path = $this->file([[1, 'KUATNO', 'Driver', 'SL 001 R 1975 FS']]);
        $upload = UploadedFile::fake()->createWithContent('karyawan.xlsx', file_get_contents($path));

        Livewire::test(ImportEmployees::class)
            ->set('data.file', $upload)
            ->call('readFile')
            ->assertSee('KUATNO')
            ->assertSee('DRV-001')
            ->call('import')
            ->assertRedirect();

        $this->assertSame('driver', Employee::where('name', 'KUATNO')->value('position'));
    }
}
