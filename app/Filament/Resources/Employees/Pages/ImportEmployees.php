<?php

namespace App\Filament\Resources\Employees\Pages;

use App\Filament\Concerns\PreviewsExcelImport;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Services\Import\EmployeeImportService;
use Filament\Facades\Filament;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Validation\ValidationException;

/**
 * Import Karyawan dengan PRATINJAU (unggah → cek → konfirmasi). Lihat EmployeeImportService.
 */
class ImportEmployees extends Page implements HasForms
{
    use InteractsWithForms;
    use PreviewsExcelImport {
        PreviewsExcelImport::form insteadof InteractsWithForms;
    }

    protected static string $resource = EmployeeResource::class;

    protected string $view = 'filament.resources.employees.import-employees';

    protected static ?string $title = 'Import Karyawan';

    public ?array $data = [];

    public static function canAccess(array $parameters = []): bool
    {
        return EmployeeResource::canCreate();
    }

    protected function importDirectory(): string
    {
        return 'employee-imports';
    }

    protected function uploadHelperText(): string
    {
        return 'Kolom dikenali dari judulnya: NAMA (wajib), JABATAN / POSISI, TUGAS / UNIT, NIK, TELEPON / HP, TANGGAL MASUK. Kolom NO boleh ada.';
    }

    protected function buildPreview(string $absolutePath): array
    {
        return app(EmployeeImportService::class)->preview(Filament::getTenant()->getKey(), $absolutePath);
    }

    public function import(): void
    {
        $path = $this->storedPath();
        if ($path === null) {
            Notification::make()->warning()->title('Unggah file dulu')->send();

            return;
        }

        try {
            $r = app(EmployeeImportService::class)->commit(Filament::getTenant()->getKey(), $path);
        } catch (ValidationException $e) {
            $this->notifyErrors('Import gagal', $e);

            return;
        }

        $this->discardFile();

        Notification::make()->success()->title("{$r['imported']} karyawan diimpor")
            ->body(implode(' ', array_filter([
                $r['skipped'] ? "{$r['skipped']} baris dilewati karena sudah ada." : null,
                $r['unmatched'] ? "{$r['unmatched']} karyawan belum terhubung ke unit — pilih Aset yang Ditugaskan lewat Edit." : null,
            ])))
            ->persistent()->send();

        $this->redirect(EmployeeResource::getUrl('index'));
    }

    protected function getViewData(): array
    {
        return ['preview' => $this->safePreview(), 'positions' => EmployeeImportService::POSITIONS];
    }
}
