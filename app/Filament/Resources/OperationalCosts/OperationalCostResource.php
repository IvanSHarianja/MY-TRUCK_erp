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
        $n = OperationalCostRequest::query()->whereIn('status', ['menunggu', 'sebagian'])->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Biaya dari log harian yang menunggu dibayar / masih ada sisa';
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

    /**
     * Biaya berstatus Dibayar yang totalnya di bawah standar kontrak × pemakaian log —
     * kemungkinan dulu dibayar sebagian dengan menurunkan nominal (sebelum 2026-12-07).
     *
     * @return list<int>
     */
    public static function suspectedShortfallIds(): array
    {
        $svc = app(OperationalCostRequestService::class);

        return OperationalCostRequest::query()->where('status', 'dibayar')->with('source')->get()
            ->filter(fn (OperationalCostRequest $r) => array_sum($svc->standardFor($r)) - (float) $r->total >= 1)
            ->pluck('id')->all();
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
                TextColumn::make('sisa')->label('Sisa')->alignEnd()
                    ->state(fn (OperationalCostRequest $r) => match ($r->status) {
                        'menunggu' => (float) $r->total,
                        'sebagian' => $r->sisa(),
                        default    => 0.0,
                    })
                    ->formatStateUsing(fn ($state) => (float) $state > 0 ? 'Rp ' . number_format((float) $state, 0, ',', '.') : '–')
                    ->color(fn ($state) => (float) $state > 0 ? 'danger' : null),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn ($state) => OperationalCostRequest::STATUS[$state] ?? $state)
                    ->color(fn ($state) => match ($state) { 'dibayar' => 'success', 'hutang' => 'info', 'sebagian' => 'danger', default => 'warning' })
                    ->description(fn (OperationalCostRequest $r) => match ($r->status) {
                        'dibayar' => $r->paid_date?->format('d/m/Y') . ' · ' . $r->cashAccount?->name,
                        'sebagian' => 'Dibayar Rp ' . number_format((float) $r->paid_amount, 0, ',', '.') . ' · ' . $r->paid_date?->format('d/m/Y'),
                        'hutang'  => $r->debt?->debt_number,
                        default   => null,
                    }),
                TextColumn::make('journalEntry.entry_number')->label('Jurnal')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(OperationalCostRequest::STATUS)->multiple()->default(['menunggu', 'sebagian']),
                SelectFilter::make('employee_id')->label('Supir / Operator')->searchable()
                    ->options(fn () => Employee::query()->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('asset_id')->label('Unit')->searchable()
                    ->options(fn () => Asset::query()->orderBy('asset_code')->get()->mapWithKeys(fn ($a) => [$a->id => "[{$a->asset_code}] {$a->name}"])->all()),
                SelectFilter::make('business_unit_id')->label('Lini Bisnis')
                    ->options(fn () => BusinessUnit::query()->whereIn('code', ['ARMD', 'RENT'])->pluck('name', 'id')->all()),
                Filter::make('kurang_bayar')->label('Kemungkinan kurang bayar (Dibayar tapi di bawah standar kontrak)')->toggle()
                    ->query(fn (Builder $query) => $query->whereIn('id', self::suspectedShortfallIds() ?: [0])),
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
                        \Filament\Schemas\Components\Section::make('Biaya (beban yang dicatat)')
                            ->description('Ubah hanya bila BIAYA-nya memang berbeda dari pengajuan. Untuk membayar sebagian, isi "Dibayar Sekarang" di bawah — jangan menurunkan biaya.')
                            ->columns(3)->compact()
                            ->schema(collect(OperationalCostRequest::COMPONENTS)->map(fn ($label, $k) => TextInput::make($k)->label($label)->rupiah()->live(onBlur: true))->values()->all()),
                        TextInput::make('potong_kasbon')->label('Potong Kasbon')->rupiah()
                            ->visible(fn (OperationalCostRequest $r) => $r->employee_id
                                && app(\App\Services\Accounting\EmployeeAdvanceService::class)->balance($r->employee_id) > 0)
                            ->helperText(fn (OperationalCostRequest $r) => $r->employee_id
                                ? 'Sisa kasbon ' . $r->employee?->name . ': Rp ' . number_format(app(\App\Services\Accounting\EmployeeAdvanceService::class)->balance($r->employee_id), 0, ',', '.')
                                    . '. Kas yang dibayarkan = total biaya − potongan. Kosongkan bila tidak dipotong.'
                                : null),
                        TextInput::make('dibayar')->label('Dibayar Sekarang')->rupiah()->live(onBlur: true)
                            ->helperText(function (\Filament\Schemas\Components\Utilities\Get $get, OperationalCostRequest $r) use ($money) {
                                $total = collect(array_keys(OperationalCostRequest::COMPONENTS))->sum(fn ($k) => $money($get($k)));
                                $harus = max(0, $total - $money($get('potong_kasbon')));
                                $bayar = filled($get('dibayar')) ? $money($get('dibayar')) : $harus;
                                $sisa = $harus - $bayar;
                                $fmt = fn ($n) => 'Rp ' . number_format($n, 0, ',', '.');

                                return 'Yang harus dibayar ' . $fmt($harus) . '. '
                                    . ($sisa > 0
                                        ? 'Sisa ' . $fmt($sisa) . ' tercatat sebagai hutang ke ' . ($r->employee?->name ?? 'karyawan') . ' dan dibayar lewat tombol "Bayar Sisa".'
                                        : 'Kosongkan bila dibayar penuh.');
                            }),
                        FileUpload::make('bukti_tf_path')->buktiTf()->columnSpanFull(),
                    ])
                    ->action(function (OperationalCostRequest $r, array $data) use ($service, $money) {
                        $amounts = collect(OperationalCostRequest::COMPONENTS)->mapWithKeys(fn ($l, $k) => [$k => $money($data[$k] ?? 0)])->all();
                        try {
                            $service()->pay($r, auth()->user(), [
                                'paid_date' => $data['paid_date'], 'cash_account_id' => $data['cash_account_id'], 'amounts' => $amounts,
                                'bukti_tf_path' => $data['bukti_tf_path'] ?? null,
                                'potong_kasbon' => $money($data['potong_kasbon'] ?? 0),
                                'dibayar' => filled($data['dibayar'] ?? null) ? $money($data['dibayar']) : null,
                            ]);
                        } catch (ValidationException $e) {
                            self::notifyError('Gagal membayar', $e);

                            return;
                        }
                        $r->refresh();
                        Notification::make()->success()
                            ->title($r->status === 'sebagian' ? 'Dibayar sebagian — sisa Rp ' . number_format($r->sisa(), 0, ',', '.') : 'Biaya dibayar & dijurnal')
                            ->send();
                    }),

                Action::make('paySisa')
                    ->label('Bayar Sisa')->icon(Heroicon::OutlinedBanknotes)->color('success')
                    ->authorize(fn () => self::canPay())
                    ->visible(fn (OperationalCostRequest $r) => $r->status === 'sebagian' && $r->sisa() > 0)
                    ->modalHeading(fn (OperationalCostRequest $r) => 'Bayar sisa ' . ($r->employee?->name ?? $r->keterangan))
                    ->modalDescription(fn (OperationalCostRequest $r) => 'Total biaya Rp ' . number_format((float) $r->total, 0, ',', '.')
                        . ' · sudah dibayar Rp ' . number_format((float) $r->paid_amount, 0, ',', '.')
                        . ' · sisa Rp ' . number_format($r->sisa(), 0, ',', '.'))
                    ->fillForm(fn (OperationalCostRequest $r) => ['paid_date' => now()->toDateString(), 'amount' => (int) $r->sisa()])
                    ->schema([
                        DatePicker::make('paid_date')->label('Tanggal Bayar')->required()->native(false),
                        Select::make('cash_account_id')->label('Dibayar dari Rekening')->required()->native(false)->options(fn () => self::cashOptions()),
                        TextInput::make('amount')->label('Nominal Dibayar')->rupiah()->required()
                            ->helperText('Boleh kurang dari sisa — sisanya tetap menunggu dibayar.'),
                        FileUpload::make('bukti_tf_path')->buktiTf()->columnSpanFull(),
                    ])
                    ->action(function (OperationalCostRequest $r, array $data) use ($service, $money) {
                        try {
                            $service()->paySisa($r, auth()->user(), [
                                'paid_date' => $data['paid_date'], 'cash_account_id' => $data['cash_account_id'],
                                'amount' => $money($data['amount'] ?? 0), 'bukti_tf_path' => $data['bukti_tf_path'] ?? null,
                            ]);
                        } catch (ValidationException $e) {
                            self::notifyError('Gagal membayar sisa', $e);

                            return;
                        }
                        $r->refresh();
                        Notification::make()->success()
                            ->title($r->status === 'dibayar' ? 'Lunas' : 'Sisa tinggal Rp ' . number_format($r->sisa(), 0, ',', '.'))
                            ->send();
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

                // Data lama: terlanjur "Dibayar" padahal baru dibayar sebagian (2026-12-07).
                Action::make('shortfall')
                    ->label('Catat Kekurangan')->icon(Heroicon::OutlinedExclamationTriangle)->color('warning')
                    ->authorize(fn () => self::canPay())
                    ->visible(fn (OperationalCostRequest $r) => $r->status === 'dibayar' && $r->employee_id)
                    ->modalHeading(fn (OperationalCostRequest $r) => 'Catat kekurangan bayar — ' . ($r->employee?->name ?? $r->keterangan))
                    ->modalDescription(function (OperationalCostRequest $r) use ($service) {
                        $std = array_sum($service()->standardFor($r));

                        return 'Sudah dibayar Rp ' . number_format((float) ($r->paid_amount ?: $r->total), 0, ',', '.')
                            . ($std > 0 ? ' · standar kontrak Rp ' . number_format($std, 0, ',', '.') : '')
                            . '. Isi nominal BIAYA yang sebenarnya; selisihnya dicatat sebagai beban & hutang ke karyawan, lalu dibayar lewat "Bayar Sisa".';
                    })
                    ->fillForm(function (OperationalCostRequest $r) use ($service) {
                        $std = $service()->standardFor($r);

                        return ['tanggal' => ($r->paid_date ?? now())->toDateString()]
                            + collect(OperationalCostRequest::COMPONENTS)->mapWithKeys(fn ($l, $k) => [$k => (int) max((float) $r->{$k}, (float) ($std[$k] ?? 0)) ?: null])->all();
                    })
                    ->schema([
                        DatePicker::make('tanggal')->label('Tanggal Pencatatan')->required()->native(false)
                            ->helperText('Biasanya tanggal pembayaran dulu. Bila periodenya sudah ditutup, pakai tanggal di periode yang masih terbuka.'),
                        \Filament\Schemas\Components\Section::make('Biaya sebenarnya')->columns(3)->compact()
                            ->description('Terisi standar kontrak bila lebih besar dari yang tercatat. Sesuaikan dengan nominal yang seharusnya diterima supir/operator.')
                            ->schema(collect(OperationalCostRequest::COMPONENTS)->map(fn ($label, $k) => TextInput::make($k)->label($label)->rupiah())->values()->all()),
                    ])
                    ->action(function (OperationalCostRequest $r, array $data) use ($service, $money) {
                        $amounts = collect(OperationalCostRequest::COMPONENTS)->mapWithKeys(fn ($l, $k) => [$k => $money($data[$k] ?? 0)])->all();
                        try {
                            $service()->recordShortfall($r, auth()->user(), $amounts, $data['tanggal'] ?? null);
                        } catch (ValidationException $e) {
                            self::notifyError('Gagal mencatat kekurangan', $e);

                            return;
                        }
                        Notification::make()->success()
                            ->title('Kekurangan tercatat — sisa Rp ' . number_format($r->fresh()->sisa(), 0, ',', '.'))
                            ->body('Lunasi lewat tombol "Bayar Sisa".')->send();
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
                            ->default(true)
                            ->helperText('Bila supir/operator punya sisa kasbon, dipotong dari pembayarannya sampai kasbon habis. Matikan bila kali ini tidak dipotong.'),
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
