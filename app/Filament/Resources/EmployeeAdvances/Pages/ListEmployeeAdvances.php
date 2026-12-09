<?php

namespace App\Filament\Resources\EmployeeAdvances\Pages;

use App\Filament\Resources\EmployeeAdvances\EmployeeAdvanceResource;
use App\Models\Employee;
use App\Services\Accounting\EmployeeAdvanceService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Validation\ValidationException;

class ListEmployeeAdvances extends ListRecords
{
    protected static string $resource = EmployeeAdvanceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('give')
                ->label('Catat Kasbon')
                ->icon('heroicon-o-plus')
                ->authorize(fn () => EmployeeAdvanceResource::canCreate())
                ->modalHeading('Cairkan kasbon karyawan')
                ->modalDescription('Jurnal: Piutang Karyawan (Kasbon) / Kas. Kasbon dipotong saat keuangan membayar gaji / uang jalan karyawan ini. Biaya admin transfer ditanggung perusahaan (Beban Administrasi), tidak menambah kasbon.')
                ->schema([
                    Select::make('employee_id')->label('Karyawan')->required()->native(false)->searchable()
                        ->options(fn () => Employee::query()->where('is_active', true)->orderBy('name')->get()
                            ->mapWithKeys(fn ($e) => [$e->id => $e->name . ($e->position ? " — {$e->position}" : '')])->all())
                        ->live()
                        ->helperText(fn ($get) => $get('employee_id')
                            ? 'Sisa kasbon saat ini: Rp ' . number_format(app(EmployeeAdvanceService::class)->balance((int) $get('employee_id')), 0, ',', '.')
                            : null),
                    DatePicker::make('tanggal')->label('Tanggal')->required()->native(false)->default(now()),
                    TextInput::make('amount')->label('Nominal')->required()->rupiah(),
                    Select::make('cash_account_id')->label('Dicairkan dari Rekening')->required()->native(false)
                        ->options(fn () => EmployeeAdvanceResource::cashOptions()),
                    TextInput::make('admin_fee')->label('Biaya Admin Transfer (opsional)')->rupiah()
                        ->helperText('Mis. biaya transfer antar bank Rp 2.500. Dicatat sebagai Beban Administrasi; kas keluar = Nominal + biaya admin. Bila biaya ditanggung karyawan, masukkan ke Nominal saja.'),
                    Textarea::make('keterangan')->label('Keperluan')->rows(2)->maxLength(255),
                    FileUpload::make('bukti_tf_path')->buktiTf(),
                ])
                ->action(function (array $data) {
                    try {
                        app(EmployeeAdvanceService::class)->give(Filament::getTenant(), auth()->user(), $data);
                    } catch (ValidationException $e) {
                        Notification::make()->danger()->title('Gagal mencatat kasbon')
                            ->body(collect($e->errors())->flatten()->implode(' '))->persistent()->send();

                        return;
                    }
                    Notification::make()->success()->title('Kasbon dicairkan & dijurnal')->send();
                }),
        ];
    }

    /** Ringkasan sisa kasbon per karyawan di atas tabel. */
    public function getSubheading(): ?string
    {
        $rows = app(EmployeeAdvanceService::class)->balances(Filament::getTenant()->getKey())->where('sisa', '>', 0);
        if ($rows->isEmpty()) {
            return 'Tidak ada sisa kasbon.';
        }

        return 'Sisa kasbon: ' . $rows->map(fn ($r) => $r->name . ' Rp ' . number_format($r->sisa, 0, ',', '.'))->implode(' · ')
            . ' — total Rp ' . number_format($rows->sum('sisa'), 0, ',', '.');
    }
}
