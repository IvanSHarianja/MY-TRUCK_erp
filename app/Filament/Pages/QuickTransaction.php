<?php

namespace App\Filament\Pages;

use App\Enums\QuickTransactionType;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\BusinessUnit;
use App\Models\JournalEntry;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\QuickTransactionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Halaman "Transaksi & Beban Terpadu".
 *
 * UX: User pilih jenis transaksi (12 tipe) → form dinamis menyesuaikan metode &
 * akun lawan → submit → otomatis posted JournalEntry dengan document_type='quick_tx'.
 *
 * Tabel di bawah menampilkan riwayat quick_tx dengan filter periode & status,
 * action Void (call JournalService::void() → auto-reversing).
 *
 * Akses: hanya role owner/admin/accountant (viewer tidak boleh post jurnal).
 */
class QuickTransaction extends Page implements HasForms, HasTable
{
    use InteractsWithForms;
    use InteractsWithTable;

    protected string $view = 'filament.pages.quick-transaction';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'Transaksi & Beban';

    protected static string|\UnitEnum|null $navigationGroup = 'Operasional';

    protected static ?int $navigationSort = 90;

    protected static ?string $title = 'Transaksi & Beban Terpadu';

    public ?array $data = [];

    /**
     * Authorization: hanya role owner/admin/accountant yang boleh akses
     * (viewer tidak boleh post jurnal).
     */
    public static function canAccess(): bool
    {
        return auth()->user()?->canCurrent(\App\Enums\Permission::QuickTransaction) ?? false;
    }

    public function mount(): void
    {
        // Hanya isi default untuk field yang 99% benar (tanggal = hari ini).
        // type/method/business_unit_id sengaja dibiarkan kosong supaya user
        // sadar memilih — mencegah submit asal dan menghindari konflik dengan
        // validasi HPP (BebanSolar + UMUM akan selalu ditolak).
        $this->form->fill([
            'entry_date' => now()->toDateString(),
        ]);
    }

    /** Jenis induk dari pilihan dropdown (bawaan atau "akun:{id}" dari COA). */
    protected function typeOf(mixed $value): ?QuickTransactionType
    {
        return app(QuickTransactionService::class)->resolveType(Filament::getTenant(), $value === null ? null : (string) $value)[0] ?? null;
    }

    /** Boleh ditandai unit: jenis bawaan tertentu, atau akun HPP dari COA. */
    protected function allowsAssetFor(mixed $value): bool
    {
        $resolved = app(QuickTransactionService::class)->resolveType(Filament::getTenant(), $value === null ? null : (string) $value);
        if (! $resolved) {
            return false;
        }

        return $resolved[1] ? $resolved[1]->sub_category === 'beban_hpp' : $resolved[0]->allowsAsset();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Input Transaksi')
                    ->description('Jurnal akan otomatis dibuat & langsung POSTED setelah disimpan.')
                    ->columns(2)
                    ->schema([
                        DatePicker::make('entry_date')
                            ->label('Tanggal')
                            ->required()
                            ->default(now())
                            ->native(false)
                            ->maxDate(now()->endOfYear())
                            ->disabledDates(fn (): array => $this->closedPeriodSampleDates())
                            ->helperText(fn (): ?string => $this->closedPeriodHint()),

                        Select::make('type')
                            ->label('Jenis Transaksi')
                            ->native(false)
                            // Jenis bawaan + semua akun beban/pendapatan lain di COA PT ini
                            // (masukan 2026-12-02) — akun baru di Daftar Akun langsung muncul.
                            ->options(fn (): array => app(QuickTransactionService::class)->typeOptions(Filament::getTenant()))
                            ->searchable()
                            ->helperText('Tidak ada di daftar? Tambahkan akunnya di Daftar Akun (COA) — otomatis muncul di sini.')
                            ->required()
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set) {
                                $type = $this->typeOf($state);
                                if (! $type) return;
                                $allowed = $type->allowedMethods();
                                $set('method', $allowed[0] ?? null);
                                $set('counter_account_id', null);
                                if (! $this->allowsAssetFor($state)) {
                                    $set('asset_id', null);
                                    $set('split_units', false);
                                }
                            }),

                        Select::make('method')
                            ->label('Metode / Sumber Dana')
                            ->native(false)
                            ->options(function (callable $get): array {
                                $type = $this->typeOf($get('type'));
                                if (! $type) return [];
                                $labels = [
                                    'kas'    => 'Tunai (Kas)',
                                    'bank'   => 'Transfer (Bank)',
                                    'utang'  => 'Utang vendor (belum dibayar)',
                                    'karyawan' => 'Belum dibayar ke karyawan / ditalangi karyawan',
                                    'nonkas' => 'Non-kas (penyesuaian)',
                                ];
                                return collect($type->allowedMethods())
                                    ->mapWithKeys(fn ($m) => [$m => $labels[$m] ?? $m])
                                    ->all();
                            })
                            ->required()
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set) {
                                // Utang ke karyawan: default Utang Gaji (221120).
                                $set('counter_account_id', $state === 'karyawan'
                                    ? Account::findByRoleOrCode(\App\Enums\AccountRole::PayableGaji, '221120', Filament::getTenant()->id)?->id
                                    : null);
                            }),

                        Select::make('counter_account_id')
                            ->label(function (callable $get): string {
                                $type = $this->typeOf($get('type'));
                                if ($type?->isPenyusutan()) return 'Kategori Akumulasi Penyusutan';
                                return match ($get('method')) {
                                    'kas', 'bank' => 'Akun Kas / Bank',
                                    'utang'       => 'Akun Utang Vendor',
                                    'karyawan'    => 'Akun Utang ke Karyawan',
                                    default       => 'Akun Lawan',
                                };
                            })
                            ->options(function (callable $get): array {
                                $type = $this->typeOf($get('type'));
                                $method = (string) $get('method');
                                if (! $type || ! $method) return [];

                                return app(QuickTransactionService::class)
                                    ->counterAccountOptions(Filament::getTenant(), $type, $method)
                                    ->mapWithKeys(fn (Account $a) => [
                                        $a->id => "[{$a->code}] {$a->name}",
                                    ])
                                    ->all();
                            })
                            ->required()
                            ->searchable()
                            ->live()
                            ->helperText(function (callable $get): ?string {
                                $type = $this->typeOf($get('type'));
                                if ($type?->isPenyusutan()) {
                                    return 'Pilih kategori aset yang disusutkan. Jurnal nonkas: Beban Penyusutan → Akumulasi.';
                                }
                                if (($get('method') === 'kas' || $get('method') === 'bank')
                                    && empty(app(QuickTransactionService::class)
                                        ->counterAccountOptions(Filament::getTenant(), $type ?? QuickTransactionType::BebanSolar, $get('method'))
                                        ->toArray())) {
                                    return '⚠️ Belum ada akun Kas/Bank di COA. Tambahkan sub-akun di Master Data → COA.';
                                }
                                return null;
                            }),

                        Select::make('business_unit_id')
                            ->label('Lini Bisnis (alokasi)')
                            ->native(false)
                            ->options(fn (): array => BusinessUnit::query()
                                ->where('company_id', Filament::getTenant()->id)
                                ->orderBy('code')
                                ->get()
                                ->mapWithKeys(fn (BusinessUnit $bu) => [$bu->id => "[{$bu->code}] {$bu->name}"])
                                ->all())
                            ->required(),

                        Select::make('employee_id')
                            ->label('Karyawan')
                            ->native(false)
                            ->searchable()
                            ->options(fn (): array => \App\Models\Employee::query()
                                ->where('company_id', Filament::getTenant()->id)
                                ->orderBy('name')
                                ->get()
                                ->mapWithKeys(fn ($e) => [$e->id => $e->name . ($e->position ? " — {$e->position}" : '')])
                                ->all())
                            ->live()
                            // Isi otomatis Potong Kasbon = sisa kasbon (maks. nominal), sama seperti Bayar Biaya Operasional.
                            ->afterStateUpdated(fn (callable $get, callable $set) => $this->fillPotongKasbon($get, $set))
                            // Juga untuk bayar Gaji / Uang Jalan tunai / transfer → bisa potong kasbon.
                            ->visible(fn (callable $get): bool => $get('method') === 'karyawan'
                                || (in_array($get('type'), [QuickTransactionType::BebanGaji->value, QuickTransactionType::BebanUangJalan->value], true)
                                    && in_array($get('method'), ['kas', 'bank'], true)))
                            ->required(fn (callable $get): bool => $get('method') === 'karyawan')
                            ->helperText(fn (callable $get): string => $get('method') === 'karyawan'
                                ? 'Beban tetap tercatat di tanggal ini; perusahaan berhutang ke karyawan ini dan membayarnya dari menu Hutang & Cicilan.'
                                : 'Opsional — pilih karyawan yang dibayar bila ingin memotong kasbonnya.'),

                        TextInput::make('potong_kasbon')
                            ->label('Potong Kasbon')
                            ->rupiah()
                            ->visible(fn (callable $get): bool => in_array($get('method'), ['kas', 'bank'], true)
                                && in_array($get('type'), [QuickTransactionType::BebanGaji->value, QuickTransactionType::BebanUangJalan->value], true)
                                && $get('employee_id')
                                && app(\App\Services\Accounting\EmployeeAdvanceService::class)->balance((int) $get('employee_id')) > 0)
                            ->helperText(fn (callable $get): ?string => $get('employee_id')
                                ? 'Sisa kasbon: Rp ' . number_format(app(\App\Services\Accounting\EmployeeAdvanceService::class)->balance((int) $get('employee_id')), 0, ',', '.')
                                    . '. Terisi otomatis sebesar sisa kasbon (maks. nominal) — ubah atau kosongkan bila tidak dipotong. Kas yang dibayarkan = Nominal − potongan.'
                                : null),

                        DatePicker::make('due_date')
                            ->label('Rencana Dibayar')
                            ->native(false)
                            ->visible(fn (callable $get): bool => $get('method') === 'karyawan')
                            ->helperText('Kosongkan bila belum ditentukan (dianggap jatuh tempo hari ini).'),

                        Select::make('asset_id')
                            ->label('Unit (Armada / Alat Berat)')
                            ->native(false)
                            ->searchable()
                            ->options(fn (): array => \App\Models\Asset::query()
                                ->where('company_id', Filament::getTenant()->id)
                                ->where(fn ($query) => $query->whereNull('type')->orWhereNotIn('type', \App\Support\AssetTypeCatalog::codesIn(Filament::getTenant()->id, ['peralatan'])))
                                ->orderBy('asset_code')
                                ->get()
                                ->mapWithKeys(fn (\App\Models\Asset $a) => [$a->id => "[{$a->asset_code}] {$a->name}"
                                    . ($a->plate_number ? " — {$a->plate_number}" : '')])
                                ->all())
                            ->visible(fn (callable $get): bool => (bool) $this->allowsAssetFor($get('type'))
                                && ! $get('split_units'))
                            ->helperText('Isi bila biaya ini untuk satu unit tertentu (solar, gaji/uang jalan supir, servis) — '
                                . 'masuk ke Laba Rugi per Unit dan laporan Biaya Standar vs Aktual.'),

                        \Filament\Forms\Components\Toggle::make('split_units')
                            ->label('Satu nota untuk beberapa unit')
                            ->helperText('Mis. 1 invoice sparepart untuk beberapa armada / alat berat: isi nominal per unit, totalnya menjadi Nominal transaksi.')
                            ->live()
                            ->columnSpanFull()
                            ->visible(fn (callable $get): bool => (bool) $this->allowsAssetFor($get('type')))
                            ->afterStateUpdated(fn ($state, callable $set) => $state ? $set('asset_id', null) : $set('allocations', [])),

                        \Filament\Forms\Components\Repeater::make('allocations')
                            ->label('Rincian per Unit')
                            ->columnSpanFull()
                            ->columns(3)
                            ->minItems(1)
                            ->defaultItems(2)
                            ->addActionLabel('Tambah unit')
                            ->reorderable(false)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function ($state, callable $set) {
                                $total = collect($state ?? [])->sum(fn ($row) => (float) str_replace('.', '', (string) ($row['amount'] ?? 0)));
                                $set('amount', $total > 0 ? (int) $total : null);
                            })
                            ->visible(fn (callable $get): bool => (bool) $get('split_units')
                                && (bool) $this->allowsAssetFor($get('type')))
                            ->schema([
                                Select::make('asset_id')
                                    ->label('Unit')
                                    ->native(false)
                                    ->searchable()
                                    ->required()
                                    ->options(fn (): array => \App\Models\Asset::query()
                                        ->where('company_id', Filament::getTenant()->id)
                                        ->where(fn ($query) => $query->whereNull('type')->orWhereNotIn('type', \App\Support\AssetTypeCatalog::codesIn(Filament::getTenant()->id, ['peralatan'])))
                                        ->orderBy('asset_code')
                                        ->get()
                                        ->mapWithKeys(fn (\App\Models\Asset $a) => [$a->id => "[{$a->asset_code}] {$a->name}"])
                                        ->all()),
                                TextInput::make('note')
                                    ->label('Rincian (opsional)')
                                    ->placeholder('mis. filter oli 2 pcs'),
                                TextInput::make('amount')
                                    ->label('Nominal')
                                    ->rupiah()
                                    ->required(),
                            ]),

                        // Beban pemeliharaan → juga tercatat di riwayat pemeliharaan unit.
                        Select::make('maintenance_type')
                            ->label('Jenis Pemeliharaan')
                            ->native(false)
                            ->options(collect(\App\Enums\MaintenanceType::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all())
                            ->default(\App\Enums\MaintenanceType::GantiSparepart->value)
                            ->visible(fn (callable $get): bool => $get('type') === QuickTransactionType::BebanSparepart->value)
                            ->helperText('Bila Unit dipilih, transaksi ini otomatis masuk riwayat pemeliharaan unit tersebut.'),

                        Select::make('vendor_id')
                            ->label('Bengkel / Vendor (opsional)')
                            ->native(false)
                            ->searchable()
                            ->options(fn (): array => \App\Models\Vendor::query()
                                ->where('company_id', Filament::getTenant()->id)
                                ->orderBy('name')->pluck('name', 'id')->all())
                            ->visible(fn (callable $get): bool => $get('type') === QuickTransactionType::BebanSparepart->value),

                        TextInput::make('amount')
                            ->label('Nominal (Rp)')
                            ->required()
                            ->rupiah()
                            ->live(onBlur: true)
                            // Potongan kasbon tidak boleh melebihi nominal yang dibayar.
                            ->afterStateUpdated(function (callable $get, callable $set) {
                                $amount = self::rupiahValue($get('amount'));
                                $potong = self::rupiahValue($get('potong_kasbon'));
                                if ($potong > 0 && $amount > 0 && $potong > $amount) {
                                    $set('potong_kasbon', (string) (int) $amount);
                                }
                            })
                            ->readOnly(fn (callable $get): bool => (bool) $get('split_units'))
                            ->helperText(fn (callable $get): ?string => $get('split_units') ? 'Otomatis = total rincian per unit.' : null),

                        TextInput::make('admin_fee')
                            ->label('Biaya Admin Transfer (opsional)')
                            ->rupiah()
                            ->visible(fn (callable $get): bool => in_array($get('method'), ['kas', 'bank'], true))
                            ->helperText(fn (callable $get): string => $this->typeOf($get('type'))?->fixedSide() === 'kredit'
                                ? 'Potongan bank atas dana masuk. Dicatat sebagai Beban Administrasi; kas yang diterima = Nominal − biaya admin.'
                                : 'Mis. biaya transfer antar bank Rp 2.500. Dicatat sebagai Beban Administrasi; kas keluar = Nominal + biaya admin.'),

                        Textarea::make('description')
                            ->label('Keterangan')
                            ->rows(2)
                            ->columnSpanFull()
                            ->maxLength(500)
                            ->placeholder('Opsional — kosongkan untuk pakai label default jenis transaksi'),

                        FileUpload::make('bukti_tf_path')
                            ->buktiTf()
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Submit handler dipanggil dari blade button via wire:click="submit".
     */
    public function submit(): void
    {
        $state = $this->form->getState();

        $resolved = app(QuickTransactionService::class)->resolveType(Filament::getTenant(), (string) ($state['type'] ?? ''));
        [$type, $coaAccount] = $resolved ?? [null, null];
        if (! $type) {
            $this->addError('data.type', 'Jenis transaksi tidak valid.');
            return;
        }

        // Counter account dengan tenant-scoped query
        $counterAccount = Account::query()
            ->where('company_id', Filament::getTenant()->id)
            ->find($state['counter_account_id'] ?? null);

        if (! $counterAccount) {
            $this->addError('data.counter_account_id', 'Akun lawan wajib dipilih.');
            return;
        }

        try {
            $journal = app(QuickTransactionService::class)->post(
                company:        Filament::getTenant(),
                type:           $type,
                counterAccount: $counterAccount,
                amount:         (float) $state['amount'],
                date:           Carbon::parse($state['entry_date']),
                businessUnitId: $state['business_unit_id'] ?? null,
                description:    $state['description'] ?? null,
                method:         $state['method'] ?? null,
                buktiTfPath:    $state['bukti_tf_path'] ?? null,
                assetId:        ! empty($state['asset_id']) && empty($state['split_units']) ? (int) $state['asset_id'] : null,
                employeeId:     ($state['method'] ?? null) === 'karyawan' && ! empty($state['employee_id']) ? (int) $state['employee_id'] : null,
                paidEmployeeId: ($state['method'] ?? null) !== 'karyawan' && ! empty($state['employee_id']) ? (int) $state['employee_id'] : null,
                potongKasbon:   ($state['method'] ?? null) !== 'karyawan' ? (float) ($state['potong_kasbon'] ?? 0) : 0,
                dueDate:        ($state['method'] ?? null) === 'karyawan' && ! empty($state['due_date']) ? Carbon::parse($state['due_date']) : null,
                allocations:    ! empty($state['split_units']) ? array_values($state['allocations'] ?? []) : null,
                maintenanceType: $state['maintenance_type'] ?? null,
                vendorId:       ! empty($state['vendor_id']) ? (int) $state['vendor_id'] : null,
                adminFee:       in_array($state['method'] ?? null, ['kas', 'bank'], true) ? (float) ($state['admin_fee'] ?? 0) : 0,
                account:        $coaAccount,
            );

            Notification::make()
                ->title('✅ Transaksi tersimpan')
                ->body("Jurnal {$journal->entry_number} berhasil di-post: Rp " . number_format((float) $journal->total_amount, 0, ',', '.')
                    . (($state['method'] ?? null) === 'karyawan' ? '. Hutang ke karyawan tercatat di menu Hutang & Cicilan.' : ''))
                ->success()
                ->send();

            // Reset bersih — sisakan hanya context yang masih relevan
            $this->form->fill([
                'entry_date'       => $state['entry_date'],
                'type'             => $state['type'],
                'method'           => $state['method'],
                'business_unit_id' => $state['business_unit_id'] ?? null,
                'counter_account_id' => null,
                'amount'           => null,
                'description'      => null,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Attach error ke field spesifik supaya user tahu field mana yang bermasalah
            foreach ($e->errors() as $field => $messages) {
                $this->addError("data.{$field}", is_array($messages) ? $messages[0] : (string) $messages);
            }
            Notification::make()
                ->title('❌ Gagal posting')
                ->body(collect($e->errors())->flatten()->first() ?? 'Validasi gagal.')
                ->danger()
                ->send();
        } catch (\Throwable $e) {
            report($e);
            Notification::make()
                ->title('❌ Error tak terduga')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => JournalEntry::query()
                ->where('company_id', Filament::getTenant()->id)
                ->where('document_type', 'quick_tx')
                ->with(['lines.account', 'lines.asset', 'businessUnit'])
                ->latest('entry_date')
                ->latest('id'))
            ->columns([
                TextColumn::make('entry_date')
                    ->label('Tanggal')
                    ->date('d/m/Y')
                    ->sortable(),
                TextColumn::make('document_number')
                    ->label('No. Dokumen')
                    ->searchable()
                    ->copyable(),
                TextColumn::make('entry_number')
                    ->label('No. Jurnal')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('description')
                    ->label('Keterangan')
                    ->limit(60)
                    ->tooltip(fn (JournalEntry $record) => $record->description)
                    ->searchable(),
                TextColumn::make('businessUnit.code')
                    ->label('Lini')
                    ->badge()
                    ->color(fn ($state): string => match ($state) {
                        'RENT' => 'warning',
                        'ARMD' => 'success',
                        'MATL' => 'info',
                        'BONG' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('unit')
                    ->label('Unit')
                    ->state(fn (JournalEntry $record): ?string => $record->lines->firstWhere('asset_id', '!=', null)?->asset?->asset_code)
                    ->placeholder('—')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('total_amount')
                    ->label('Nominal')
                    ->money('IDR', locale: 'id')
                    ->alignRight()
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn ($state): string => match ($state) {
                        'posted' => 'success',
                        'void'   => 'gray',
                        default  => 'warning',
                    }),
            ])
            ->filters([
                Filter::make('period')
                    ->schema([
                        Select::make('year')
                            ->label('Tahun')
                            ->options(collect(range(2020, (int) now()->year + 1))
                                ->mapWithKeys(fn ($y) => [$y => (string) $y]))
                            ->default((int) now()->year),
                        Select::make('month')
                            ->label('Bulan')
                            ->options([
                                1=>'Januari',2=>'Februari',3=>'Maret',4=>'April',5=>'Mei',6=>'Juni',
                                7=>'Juli',8=>'Agustus',9=>'September',10=>'Oktober',11=>'November',12=>'Desember',
                            ])
                            ->default((int) now()->month),
                    ])
                    // Nama parameter HARUS $query: Filament menyuntikkan argumen closure
                    // berdasarkan nama. Dulu `$q` → Builder kosong → filter tak berefek.
                    ->query(function (Builder $query, array $data): Builder {
                        if (! empty($data['year']))  $query->where('period_year', $data['year']);
                        if (! empty($data['month'])) $query->where('period_month', $data['month']);
                        return $query;
                    }),
                SelectFilter::make('status')
                    ->options([
                        'posted' => 'Posted',
                        'void'   => 'Void',
                    ]),
                SelectFilter::make('business_unit_id')
                    ->label('Lini Bisnis')
                    ->options(fn (): array => BusinessUnit::query()
                        ->where('company_id', Filament::getTenant()->id)
                        ->orderBy('code')
                        ->get()
                        ->mapWithKeys(fn (BusinessUnit $bu) => [$bu->id => "[{$bu->code}] {$bu->name}"])
                        ->all()),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('Detail')
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading(fn (JournalEntry $record) => "Detail Jurnal {$record->entry_number}")
                    ->modalContent(fn (JournalEntry $record) => view('filament.pages.partials.quick-tx-detail', ['journal' => $record]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),

                Action::make('lihat_bukti')->liatBukti(),

                Action::make('void')
                    ->label('Void')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Void transaksi ini?')
                    ->modalDescription('Akan dibuat jurnal pembalik otomatis. Aksi ini tidak bisa di-undo.')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Alasan void')
                            ->rows(2)
                            ->required()
                            ->minLength(5)
                            ->maxLength(500),
                    ])
                    ->visible(fn (JournalEntry $record) => $record->isPosted())
                    ->action(function (JournalEntry $record, array $data) {
                        try {
                            app(JournalService::class)->void($record, $data['reason'] ?? null);
                            Notification::make()
                                ->title('✅ Transaksi di-void')
                                ->body("Jurnal pembalik telah dibuat untuk {$record->entry_number}.")
                                ->success()
                                ->send();
                        } catch (\Illuminate\Validation\ValidationException $e) {
                            Notification::make()
                                ->title('❌ Gagal void')
                                ->body(collect($e->errors())->flatten()->first() ?? 'Validasi gagal.')
                                ->danger()
                                ->send();
                        } catch (\Throwable $e) {
                            report($e);
                            Notification::make()
                                ->title('❌ Error')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
            ])
            ->defaultSort('entry_date', 'desc')
            ->paginated([10, 25, 50, 100]);
    }

    // ============================================================
    // Helper untuk DatePicker disabledDates (closed period guard)
    // ============================================================

    /**
     * Return array tanggal yang ada di periode tertutup (untuk current year only,
     * supaya tidak loop seluruh history). DatePicker disabledDates expects array of date strings.
     *
     * Implementasi sederhana: ambil semua tanggal di bulan-bulan yang status = closed.
     */
    /** Nilai isian ->rupiah() di state form ("3.000.000" → 3000000). */
    protected static function rupiahValue(mixed $v): float
    {
        return (float) str_replace(['.', ' '], '', (string) ($v ?? ''));
    }

    /**
     * Beban Gaji / Uang Jalan tunai-transfer: Potong Kasbon terisi sisa kasbon
     * karyawan (maks. nominal bila sudah diisi). Masukan 2026-12-09.
     */
    protected function fillPotongKasbon(callable $get, callable $set): void
    {
        $eligible = in_array($get('type'), [QuickTransactionType::BebanGaji->value, QuickTransactionType::BebanUangJalan->value], true)
            && in_array($get('method'), ['kas', 'bank'], true) && $get('employee_id');
        if (! $eligible) {
            $set('potong_kasbon', null);

            return;
        }
        $sisa = app(\App\Services\Accounting\EmployeeAdvanceService::class)->balance((int) $get('employee_id'));
        $amount = self::rupiahValue($get('amount'));
        $potong = $amount > 0 ? min($sisa, $amount) : $sisa;
        $set('potong_kasbon', $potong > 0 ? (string) (int) $potong : null);
    }

    protected function closedPeriodSampleDates(): array
    {
        $tenant = Filament::getTenant();
        $year = (int) now()->year;

        $closedMonths = AccountingPeriod::query()
            ->where('company_id', $tenant->id)
            ->where('period_year', $year)
            ->where('status', 'closed')
            ->pluck('period_month')
            ->all();

        if (empty($closedMonths)) return [];

        $dates = [];
        foreach ($closedMonths as $m) {
            $start = Carbon::create($year, $m, 1);
            $end = $start->copy()->endOfMonth();
            for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
                $dates[] = $d->toDateString();
            }
        }
        return $dates;
    }

    protected function closedPeriodHint(): ?string
    {
        $tenant = Filament::getTenant();
        $year = (int) now()->year;

        $count = AccountingPeriod::query()
            ->where('company_id', $tenant->id)
            ->where('period_year', $year)
            ->where('status', 'closed')
            ->count();

        return $count > 0
            ? "⚠️ {$count} periode tahun {$year} telah ditutup — tanggalnya tidak bisa dipilih."
            : null;
    }
}
