<?php

namespace App\Filament\Resources\EmployeeAdvances;

use App\Filament\Resources\EmployeeAdvances\Pages\ListEmployeeAdvances;
use App\Models\Account;
use App\Models\Employee;
use App\Models\EmployeeAdvanceEntry;
use App\Services\Accounting\EmployeeAdvanceService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

/** Kasbon karyawan: pencairan & potongan (dari gaji / uang jalan). Lihat EmployeeAdvanceService. */
class EmployeeAdvanceResource extends Resource
{
    protected static ?string $model = EmployeeAdvanceEntry::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHandRaised;

    protected static ?string $navigationLabel = 'Kasbon Karyawan';

    protected static ?string $modelLabel = 'Kasbon';

    protected static ?string $pluralModelLabel = 'Kasbon Karyawan';

    protected static ?string $slug = 'kasbon-karyawan';

    protected static ?int $navigationSort = 32;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['employee', 'cashAccount', 'journalEntry']))
            ->defaultSort('tanggal', 'desc')
            ->emptyStateHeading('Belum ada kasbon')
            ->emptyStateDescription('Catat kasbon karyawan di sini. Kasbon dipotong saat keuangan membayar gaji / uang jalan karyawan itu.')
            ->columns([
                TextColumn::make('tanggal')->label('Tanggal')->date('d M Y')->sortable(),
                TextColumn::make('employee.name')->label('Karyawan')->searchable()
                    ->description(fn (EmployeeAdvanceEntry $r) => $r->employee?->position),
                TextColumn::make('jenis')->label('Jenis')->badge()
                    ->formatStateUsing(fn ($state) => EmployeeAdvanceEntry::JENIS[$state] ?? $state)
                    ->color(fn ($state) => $state === 'kasbon' ? 'warning' : 'success'),
                TextColumn::make('amount')->label('Nominal')->alignEnd()->weight('bold')
                    ->state(fn (EmployeeAdvanceEntry $r) => ($r->isKasbon() ? '' : '− ') . 'Rp ' . number_format($r->amount, 0, ',', '.')),
                TextColumn::make('keterangan')->label('Keterangan')->wrap()
                    ->description(fn (EmployeeAdvanceEntry $r) => $r->isKasbon()
                        ? ($r->cashAccount ? 'Dicairkan dari ' . $r->cashAccount->name : null)
                        : ($r->journalEntry ? 'Jurnal ' . $r->journalEntry->entry_number : null)),
            ])
            ->filters([
                SelectFilter::make('employee_id')->label('Karyawan')->searchable()
                    ->options(fn () => Employee::query()->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('jenis')->options(EmployeeAdvanceEntry::JENIS),
            ])
            ->recordActions([
                Action::make('lihat_bukti')->liatBukti(),
                Action::make('batal')
                    ->label('Batalkan')->icon(Heroicon::OutlinedXMark)->color('danger')
                    ->authorize(fn (EmployeeAdvanceEntry $r) => auth()->user()?->can('delete', $r) ?? false)
                    ->visible(fn (EmployeeAdvanceEntry $r) => $r->isKasbon())
                    ->requiresConfirmation()
                    ->modalDescription('Jurnal pencairan kasbon di-void. Hanya bisa bila kasbon ini belum dipotong dari pembayaran.')
                    ->action(function (EmployeeAdvanceEntry $r) {
                        try {
                            app(EmployeeAdvanceService::class)->cancel($r);
                        } catch (ValidationException $e) {
                            Notification::make()->danger()->title('Gagal membatalkan')
                                ->body(collect($e->errors())->flatten()->implode(' '))->persistent()->send();

                            return;
                        }
                        Notification::make()->success()->title('Kasbon dibatalkan')->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListEmployeeAdvances::route('/')];
    }

    /** Opsi rekening kas / bank untuk pencairan. */
    public static function cashOptions(): array
    {
        return Account::cashAccounts(Filament::getTenant()->getKey())
            ->mapWithKeys(fn ($a) => [$a->id => "[{$a->code}] {$a->name}"])->all();
    }
}
