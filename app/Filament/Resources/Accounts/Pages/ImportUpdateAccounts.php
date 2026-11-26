<?php

namespace App\Filament\Resources\Accounts\Pages;

use App\Filament\Concerns\PreviewsExcelImport;
use App\Filament\Resources\Accounts\AccountResource;
use App\Services\Import\CoaSyncService;
use Filament\Facades\Filament;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Validation\ValidationException;

/**
 * Update COA PT ini dari file Excel hasil "Export COA" (PT ini atau PT lain):
 * unggah → pratinjau baru / diubah / sama / bermasalah → Simpan.
 * Lihat CoaSyncService untuk aturannya.
 */
class ImportUpdateAccounts extends Page implements HasForms
{
    use InteractsWithForms;
    use PreviewsExcelImport {
        PreviewsExcelImport::form insteadof InteractsWithForms;
    }

    protected static string $resource = AccountResource::class;

    protected string $view = 'filament.resources.accounts.import-update';

    protected static ?string $title = 'Import Update COA';

    public ?array $data = [];

    public static function canAccess(array $parameters = []): bool
    {
        return AccountResource::canCreate();
    }

    protected function importDirectory(): string
    {
        return 'coa-updates';
    }

    protected function uploadHelperText(): string
    {
        return 'Pakai file dari tombol "Export COA" (PT ini atau PT lain). Akun dicocokkan per Kode: kode baru = akun baru, '
            . 'kolom yang berbeda diperbarui, sel kosong dibiarkan, akun yang tidak ada di file tidak dihapus.';
    }

    protected function buildPreview(string $absolutePath): array
    {
        return app(CoaSyncService::class)->preview(Filament::getTenant()->getKey(), $absolutePath);
    }

    public function import(): void
    {
        $path = $this->storedPath();
        if ($path === null) {
            Notification::make()->warning()->title('Unggah file dulu')->send();

            return;
        }

        try {
            $r = app(CoaSyncService::class)->commit(Filament::getTenant()->getKey(), $path);
        } catch (ValidationException $e) {
            $this->notifyErrors('Update COA gagal', $e);

            return;
        }

        $this->discardFile();
        Notification::make()->success()
            ->title('COA diperbarui')
            ->body("{$r['baru']} akun baru, {$r['diubah']} akun diubah.")
            ->persistent()->send();

        $this->redirect(AccountResource::getUrl('index'));
    }

    protected function getViewData(): array
    {
        return ['preview' => $this->safePreview()];
    }
}
