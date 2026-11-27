<?php

namespace App\Filament\Resources\OperationalCosts;

use App\Enums\Permission;
use App\Filament\Resources\OperationalCosts\Pages\ListOperationalCosts;
use App\Models\Account;
use App\Models\Asset;
use App\Models\BusinessUnit;
use App\Models\Employee;
use App\Models\OperationalCostRequest;
use App\Services\Accounting\OperationalCostRequestService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Biaya operasional dari log harian (ritase / jam kerja) yang diajukan admin
 * dan dibayar keuangan. Lihat OperationalCostRequestService.
 */
class OperationalCostResource extends Resource
{
    protected static ?string $model = OperationalCostRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?string $navigationLabel = 'Biaya Operasional';

    protected static ?string $modelLabel = 'Biaya Operasional';

    protected static ?string $pluralModelLabel = 'Biaya Operasional';

    protected static ?string $slug = 'biaya-operasional';

    protected static ?int $navigationSort = 30;

    public static function getNavigationBadge(): ?string
    {
        if (! Filament::getTenant()) {
            return null;
        }
        $n = OperationalCostRequest::query()->where('status', 'menunggu')->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Biaya dari log harian yang menunggu dibayar keuangan';
    }

    private static function canPay(): bool
    {
        return ($t = Filament::getTenant()) && (auth()->user()?->canIn($t, Permission::QuickTransaction) ?? false);
    }

    private static function cashOptions(): array
    {
        return Account::cashAccounts(Filament::getTenant()->getKey())
            ->mapWithKeys(fn ($a) => [$a->id => "[{$a->code}] {$a->name}"])->all();
    }

    private static function notifyError(string $title, ValidationException $e): void
    {
        Notification::make()->danger()->title($title)
            ->body(collect($e->errors())->flatten()->implode(' '))->persistent()->send();
    }

    public static function table(Table $table): Table
    {
        $service = fn () => app(OperationalCostRequestService::class);
        $money = fn ($v) => (float) (app(\App\Services\Import\AssetImportService::class)->money($v) ?? 0);

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['asset', 'employee', 'businessUnit', 'cashAccount', 'journalEntry', 'debt']))
            ->defaultSort('log_date', 'asc')
            ->emptyStateHeading('Tidak ada biaya yang menunggu')
            ->emptyStateDescription('Biaya muncul di sini saat admin menginput ritase / jam kerja dengan nominal biaya (gaji, uang makan, uang jalan, premi, solar).')
            ->columns([
                TextColumn::make('log_date')->label('Tanggal Kerja')->date('d M Y')->sortable(),
                TextColumn::make('employee.name')->label('Supir / Operator')->placeholder('—')->searchable(),
                TextColumn::make('asset.asset_code')->label('Unit')->badge()->color('gray')->placeholder('—'),
                TextColumn::make('keterangan')->label('Pekerjaan')->wrap()
                    ->description(fn (OperationalCostRequest $r) => $r->businessUnit?->code),
                TextColumn::make('rincian')->label('Rincian')->state(fn (OperationalCostRequest $r) => $r->rincian())->wrap(),
                TextColumn::make('total')->label('Total')->money('IDR', 0)->alignEnd()->weight('bold')->sortable(),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn ($state) => OperationalCostRequest::STATUS[$state] ?? $state)
                    ->color(fn ($state) => match ($state) { 'dibayar' => 'success', 'hutang' => 'info', default => 'warning' })
                    ->description(fn (OperationalCostRequest $r) => match ($r->status) {
                        'dibayar' => $r->paid_date?->format('d/m/Y') . ' · ' . $r->cashAccount?->name,
                        'hutang'  => $r->debt?->debt_number,
                        default   => null,
                    }),
                TextColumn::make('journalEntry.entry_number')->label('Jurnal')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(OperationalCostRequest::STATUS)->default('menunggu'),
                SelectFilter::make('employee_id')->label('Supir / Operator')->searchable()
                    ->options(fn () => Employee::query()->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('asset_id')->label('Unit')->searchable()
                    ->options(fn () => Asset::query()->orderBy('asset_code')->get()->mapWithKeys(fn ($a) => [$a->id => "[{$a->asset_code}] {$a->name}"])->all()),
                SelectFilter::make('business_unit_id')->label('Lini Bisnis')
                    ->options(fn () => BusinessUnit::query()->whereIn('code', ['ARMD', 'RENT'])->pluck('name', 'id')->all()),
                Filter::make('tanggal')
                    ->schema([
                        DatePicker::make('dari')->label('Dari')->native(false),
                        DatePicker::make('sampai')->label('Sampai')->native(false),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['dari'] ?? null, fn ($q, $d) => $q->whereDate('log_date', '>=', $d))
                        ->when($data['sampai'] ?? null, fn ($q, $d) => $q->whereDate('log_date', '<=', $d))),
            ])
            ->recordActions([
                Action::make('pay')
                    ->label('Bayar')->icon(Heroicon::OutlinedBanknotes)->color('success')
                    ->authorize(fn () => self::canPay())
                    ->visible(fn (OperationalCostRequest $r) => $r->isPending())
                    ->modalHeading(fn (OperationalCostRequest $r) => 'Bayar biaya ' . ($r->employee?->name ?? $r->keterangan))
                    ->modalDescription(fn (OperationalCostRequest $r) => $r->keterangan . ' · ' . $r->log_date->format('d M Y')
                        . ($r->asset ? ' · ' . $r->asset->asset_code : ''))
                    ->fillForm(fn (OperationalCostRequest $r) => ['paid_date' => now()->toDateString(),
                        // Usulan potong kasbon: sebanyak sisa kasbon, maksimal sebesar yang dibayar.
                        'potong_kasbon' => $r->employee_id ? (int) min(app(\App\Services\Accounting\EmployeeAdvanceService::class)->balance($r->employee_id), (float) $r->total) ?: null : null]
                        + collect(OperationalCostRequest::COMPONENTS)->mapWithKeys(fn ($l, $k) => [$k => $r->{$k} > 0 ? (int) $r->{$k} : null])->all())
                    ->schema([
                        DatePicker::make('paid_date')->label('Tanggal Bayar')->required()->native(false),
                        Select::make('cash_account_id')->label('Dibayar dari Rekening')->required()->native(false)->options(fn () => self::cashOptions()),
                        ...collect(OperationalCostRequest::COMPONENTS)->map(fn ($label, $k) => TextInput::make($k)->label($label)->rupiah())->values()->all(),
                        TextInput::make('potong_kasbon')->label('Potong Kasbon')->rupiah()
                            ->visible(fn (OperationalCostRequest $r) => $r->employee_id
                                && app(\App\Services\Accounting\EmployeeAdvanceService::class)->balance($r->employee_id) > 0)
                            ->helperText(fn (OperationalCostRequest $r) => $r->employee_id
                                ? 'Sisa kasbon ' . $r->employee?->name . ': Rp ' . number_format(app(\App\Services\Accounting\EmployeeAdvanceService::class)->balance($r->employee_id), 0, ',', '.')
                                    . '. Kas yang dibayarkan = total biaya − potongan. Kosongkan bila tidak dipotong.'
                                : null),
                        FileUpload::make('bukti_tf_path')->buktiTf()->columnSpanFull(),
                    ])
                    ->action(function (OperationalCostRequest $r, array $data) use ($service, $money) {
                        $amounts = collect(OperationalCostRequest::COMPONENTS)->mapWithKeys(fn ($l, $k) => [$k => $money($data[$k] ?? 0)])->all();
                        try {
                            $service()->pay($r, auth()->user(), [
                                'paid_date' => $data['paid_date'], 'cash_account_id' => $data['cash_account_id'], 'amounts' => $amounts,
                                'bukti_tf_path' => $data['bukti_tf_path'] ?? null,
                                'potong_kasbon' => $money($data['potong_kasbon'] ?? 0),
                            ]);
                        } catch (ValidationException $e) {
                            self::notifyError('Gagal membayar', $e);

                            return;
                        }
                        Notification::make()->success()->title('Biaya dibayar & dijurnal')->send();
                    }),

                Action::make('toDebt')
                    ->label('Jadikan Hutang')->icon(Heroicon::OutlinedClock)->color('gray')
                    ->authorize(fn () => self::canPay())
                    ->visible(fn (OperationalCostRequest $r) => $r->isPending() && $r->employee_id)
                    ->modalHeading('Belum dibayar — jadikan hutang ke karyawan')
                    ->modalDescription('Beban dicatat di tanggal kerja; hutangnya muncul di Hutang & Cicilan (jenis Hutang ke Karyawan) dan dibayar dari sana.')
                    ->schema([DatePicker::make('due_date')->label('Rencana Dibayar')->native(false)->default(now())])
                    ->action(function (OperationalCostRequest $r, array $data) use ($service) {
                        try {
                            $service()->toDebt($r, auth()->user(), $data['due_date'] ?? null);
                        } catch (ValidationException $e) {
                            self::notifyError('Gagal', $e);

                            return;
                        }
                        Notification::make()->success()->title('Tercatat sebagai hutang ke karyawan')->send();
                    }),

                Action::make('lihat_bukti')->liatBukti(),

                Action::make('cancel')
                    ->label('Batal Bayar')->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
                    ->authorize(fn () => self::canPay())
                    ->visible(fn (OperationalCostRequest $r) => ! $r->isPending())
                    ->requiresConfirmation()
                    ->modalDescription('Jurnal pembayarannya di-void (dan hutang ke karyawannya dihapus bila belum dibayar); biaya kembali menunggu dibayar.')
                    ->action(function (OperationalCostRequest $r) use ($service) {
                        try {
                            $service()->cancel($r);
                        } catch (ValidationException $e) {
                            self::notifyError('Gagal membatalkan', $e);
                        }
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('payBulk')
                    ->label('Bayar yang dipilih')->icon(Heroicon::OutlinedBanknotes)->color('success')
                    ->authorize(fn () => self::canPay())
                    ->modalDescription('Setiap biaya dibayar sebesar nominal pengajuannya, satu jurnal per biaya.')
                    ->schema([
                        DatePicker::make('paid_date')->label('Tanggal Bayar')->required()->native(false)->default(now()),
                        Select::make('cash_account_id')->label('Dibayar dari Rekening')->required()->native(false)->options(fn () => self::cashOptions()),
                        FileUpload::make('bukti_tf_path')->buktiTf()
                            ->helperText('Satu bukti transfer untuk semua biaya yang dipilih (mis. satu transfer ke supir untuk seminggu).'),
                        \Filament\Forms\Components\Toggle::make('potong_kasbon_otomatis')->label('Potong kasbon karyawan otomatis')
                            ->helperText('Bila supir/operator punya sisa kasbon, dipotong dari pembayarannya sampai kasbon habis.'),
                    ])
                    ->action(function (Collection $records, array $data) use ($service) {
                        $ok = 0;
                        $skipped = [];
                        foreach ($records as $r) {
                            if (! $r->isPending()) {
                                continue;
                            }
                            try {
                                $potong = ! empty($data['potong_kasbon_otomatis']) && $r->employee_id
                                    ? min(app(\App\Services\Accounting\EmployeeAdvanceService::class)->balance($r->employee_id), (float) $r->total)
                                    : 0;
                                $service()->pay($r, auth()->user(), $data + ['potong_kasbon' => $potong]);
                                $ok++;
                            } catch (ValidationException $e) {
                                $skipped[] = $r->keterangan . ': ' . collect($e->errors())->flatten()->first();
                            }
                        }
                        Notification::make()->{$skipped ? 'warning' : 'success'}()
                            ->title("{$ok} biaya dibayar")
                            ->body($skipped ? 'Gagal: ' . implode('; ', $skipped) : null)
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListOperationalCosts::route('/')];
    }
}
