<?php

namespace App\Filament\Resources\Debts;

use App\Filament\Resources\Debts\Pages\CreateDebt;
use App\Filament\Resources\Debts\Pages\ListDebts;
use App\Filament\Resources\Debts\Pages\ViewDebt;
use App\Filament\Resources\Debts\RelationManagers\InstallmentsRelationManager;
use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Models\Employee;
use App\Models\Vendor;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/** Hutang & cicilan ke bank / leasing / vendor dengan jadwal jatuh tempo. */
class DebtResource extends Resource
{
    protected static ?string $model = Debt::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'Hutang & Cicilan';

    protected static ?string $modelLabel = 'Hutang';

    protected static ?string $pluralModelLabel = 'Hutang & Cicilan';

    protected static ?int $navigationSort = 31;

    /** Jumlah cicilan telat / jatuh tempo ≤ 7 hari. */
    public static function getNavigationBadge(): ?string
    {
        if (! Filament::getTenant()) {
            return null;
        }
        $n = DebtInstallment::query()->where('status', 'belum')
            ->whereDate('due_date', '<=', today()->addDays(DebtInstallment::SOON_DAYS))->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        $overdue = Filament::getTenant() && DebtInstallment::query()->where('status', 'belum')
            ->whereDate('due_date', '<', today())->exists();

        return $overdue ? 'danger' : 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Cicilan telat / jatuh tempo dalam ' . DebtInstallment::SOON_DAYS . ' hari';
    }

    public static function form(Schema $schema): Schema
    {
        $tenantId = fn () => Filament::getTenant()?->getKey() ?? 0;

        return $schema
            ->columns(1)
            ->components([
                Section::make('Kreditur')
                    ->columns(3)
                    ->schema([
                        Select::make('jenis')->label('Jenis')->required()->native(false)->options(Debt::JENIS)->default('bank')->live()
                            ->afterStateUpdated(function ($state, Set $set) use ($tenantId) {
                                if ($state === 'karyawan') {
                                    $acc = Account::findByRoleOrCode(AccountRole::PayableGaji, '221120', $tenantId());
                                    $set('payable_account_id', $acc?->id);
                                }
                            }),
                        TextInput::make('kreditur')->label(fn (Get $get) => $get('jenis') === 'karyawan' ? 'Nama Karyawan' : 'Nama Kreditur')
                            ->required()->maxLength(150)
                            ->placeholder('contoh: Bank BRI Cab. Medan / Mandiri Tunas Finance'),
                        Select::make('vendor_id')->label('Vendor (opsional)')->native(false)->searchable()
                            ->options(fn () => Vendor::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->visible(fn (Get $get) => $get('jenis') === 'vendor')
                            ->afterStateUpdated(fn ($state, Set $set) => $state ? $set('kreditur', Vendor::find($state)?->name) : null)
                            ->live(),
                        Select::make('employee_id')->label('Karyawan')->native(false)->searchable()
                            ->options(fn () => Employee::query()->orderBy('name')->get()
                                ->mapWithKeys(fn ($e) => [$e->id => $e->name . ($e->position ? " — {$e->position}" : '')])->all())
                            ->visible(fn (Get $get) => $get('jenis') === 'karyawan')
                            ->required(fn (Get $get) => $get('jenis') === 'karyawan')
                            ->afterStateUpdated(fn ($state, Set $set) => $state ? $set('kreditur', Employee::find($state)?->name) : null)
                            ->live(),
                        Select::make('payable_account_id')->label('Akun Hutang')->required()->native(false)->searchable()
                            ->options(fn () => Account::query()->where('company_id', $tenantId())->where('category', 'kewajiban')
                                ->where('is_active', true)->postable()->orderBy('code')->get()
                                ->mapWithKeys(fn ($a) => [$a->id => "[{$a->code}] {$a->name}"])->all())
                            ->helperText(fn (Get $get) => $get('jenis') === 'karyawan'
                                ? 'Biasanya Utang Gaji (221120). Untuk gaji/uang jalan yang belum dibayar, catat dari Transaksi & Beban (metode "Belum dibayar ke karyawan") supaya bebannya ikut tercatat.'
                                : 'Mis. Utang Bank, Utang Leasing, Utang Vendor.')
                            ->columnSpan(2),
                    ]),

                Section::make('Pokok, Bunga & Jadwal')
                    ->columns(3)
                    ->schema([
                        // Setiap perubahan pokok / bunga / tenor / jatuh tempo menyusun ulang
                        // daftar cicilan di bawah (bisa langsung diedit per baris).
                        TextInput::make('pokok')->label('Pokok Hutang')->required()->rupiah()->live(onBlur: true)
                            ->afterStateUpdated(fn (Get $get, Set $set, string $operation) => $operation === 'create' ? self::fillJadwal($get, $set) : null),
                        Select::make('bunga_mode')->label('Cara Hitung Bunga')->native(false)->default('persen')->live()
                            ->options(['persen' => Debt::BUNGA_MODE['persen'], 'anuitas' => Debt::BUNGA_MODE['anuitas'], 'nominal' => Debt::BUNGA_MODE['nominal']])
                            ->helperText(fn (Get $get) => match ($get('bunga_mode')) {
                                'anuitas' => 'Kredit bank umumnya (mis. "Kredit Anuitas"): angsuran sama tiap bulan, bunga dari sisa pokok sehingga makin kecil.',
                                'nominal' => 'Bunga Rp sama tiap bulan sesuai surat bank / leasing.',
                                default   => 'Bunga flat: % per tahun × pokok awal, sama tiap bulan.',
                            })
                            ->visible(fn (string $operation) => $operation === 'create')
                            ->afterStateUpdated(fn (Get $get, Set $set) => self::fillJadwal($get, $set)),
                        TextInput::make('bunga_pct')->label(fn (Get $get) => $get('bunga_mode') === 'anuitas' ? 'Bunga Efektif' : 'Bunga Flat')->numeric()->minValue(0)->maxValue(100)->step(0.01)
                            ->default(0)->suffix('% / tahun')->live(onBlur: true)
                            ->visible(fn (Get $get) => $get('bunga_mode') !== 'nominal')
                            ->afterStateUpdated(fn (Get $get, Set $set, string $operation) => $operation === 'create' ? self::fillJadwal($get, $set) : null),
                        Select::make('pembulatan_angsuran')->label('Pembulatan Angsuran')->native(false)
                            ->options([1 => 'Tanpa pembulatan', 100 => 'Ke atas Rp 100', 1000 => 'Ke atas Rp 1.000'])
                            ->default(\App\Services\Accounting\DebtService::ANUITAS_BULAT_ANGSURAN)->live()
                            ->helperText('Samakan dengan jadwal angsuran dari bank.')
                            ->visible(fn (Get $get, string $operation) => $operation === 'create' && $get('bunga_mode') === 'anuitas')
                            ->afterStateUpdated(fn (Get $get, Set $set) => self::fillJadwal($get, $set)),
                        Select::make('pembulatan_bunga')->label('Pembulatan Bunga')->native(false)
                            ->options([1 => 'Tanpa pembulatan', 100 => 'Ke atas Rp 100', 1000 => 'Ke atas Rp 1.000'])
                            ->default(\App\Services\Accounting\DebtService::ANUITAS_BULAT_BUNGA)->live()
                            ->visible(fn (Get $get, string $operation) => $operation === 'create' && $get('bunga_mode') === 'anuitas')
                            ->afterStateUpdated(fn (Get $get, Set $set) => self::fillJadwal($get, $set)),
                        TextInput::make('bunga_nominal')->label('Bunga per Bulan')->rupiah()->live(onBlur: true)
                            ->helperText('Nominal bunga yang ditagih tiap bulan (sesuai surat bank / leasing).')
                            ->visible(fn (Get $get, string $operation) => $operation === 'create' && $get('bunga_mode') === 'nominal')
                            ->afterStateUpdated(fn (Get $get, Set $set) => self::fillJadwal($get, $set)),
                        TextInput::make('tenor_bulan')->label('Tenor')->required()->integer()->minValue(1)->maxValue(360)
                            ->default(12)->suffix('bulan')->live(onBlur: true)
                            ->helperText('Hutang vendor / karyawan sekali bayar: 1.')
                            ->afterStateUpdated(fn (Get $get, Set $set, string $operation) => $operation === 'create' ? self::fillJadwal($get, $set) : null),
                        DatePicker::make('tanggal_mulai')->label('Tanggal Mulai / Pencairan')->required()->native(false)->default(now()),
                        DatePicker::make('jatuh_tempo_pertama')->label('Jatuh Tempo Cicilan Pertama')->required()->native(false)
                            ->default(now()->addMonthNoOverflow())->live()
                            ->afterStateUpdated(fn (Get $get, Set $set, string $operation) => $operation === 'create' ? self::fillJadwal($get, $set) : null),
                        Select::make('asal')->label('Asal Hutang')->native(false)->required()->live()
                            ->options(Debt::ASAL)->default('rekening')
                            ->helperText(fn (Get $get) => match ($get('asal')) {
                                'saldo_awal' => 'Masuk Neraca lewat jurnal saldo awal: Dr Ekuitas Saldo Awal / Cr Akun Hutang sebesar pokok. Isi pokok = sisa pokok saat mulai memakai MY-TRUCK.',
                                'tercatat'   => 'Tanpa jurnal baru — hutangnya sudah ada di Buku Besar (mis. aset dibeli kredit di menu Armada & Alat Berat).',
                                default      => 'Jurnal Dr Kas/Bank / Cr Akun Hutang.',
                            })
                            ->visibleOn('create'),
                        Select::make('disbursement_account_id')->label('Dana Diterima di')->native(false)
                            ->options(fn () => Account::cashAccounts($tenantId())->mapWithKeys(fn ($a) => [$a->id => "[{$a->code}] {$a->name}"])->all())
                            ->visible(fn (Get $get, string $operation) => $operation === 'create' && $get('asal') === 'rekening')
                            ->required(fn (Get $get, string $operation) => $operation === 'create' && $get('asal') === 'rekening')
                            ->live(),
                        FileUpload::make('bukti_tf_path')->buktiTf()
                            ->label('Bukti Dana Masuk (opsional)')
                            ->visible(fn (Get $get, string $operation) => $operation === 'create' && filled($get('disbursement_account_id')))
                            ->columnSpanFull(),

                        Repeater::make('jadwal')->label('Jadwal Cicilan')
                            ->helperText('Terisi otomatis dari pokok, bunga & tenor. Ubah pokok atau bunga per baris sesuai surat perjanjian — '
                                . 'selisih pokok otomatis dipindah ke cicilan terakhir, jadi total pokok tetap sama dengan Pokok Hutang.')
                            ->columnSpanFull()->columns(4)
                            ->reorderable(false)->addable(false)->deletable(false)
                            ->defaultItems(0)
                            ->itemLabel(fn (array $state): ?string => isset($state['ke']) ? "Cicilan ke-{$state['ke']}" : null)
                            ->visible(fn (Get $get, string $operation) => $operation === 'create' && ! empty($get('jadwal')))
                            ->hintAction(\Filament\Actions\Action::make('isiUlang')->label('Hitung ulang')
                                ->icon(Heroicon::OutlinedArrowPath)
                                ->action(fn (Get $get, Set $set) => self::fillJadwal($get, $set)))
                            ->schema([
                                Hidden::make('ke'),
                                DatePicker::make('due_date')->label('Jatuh Tempo')->required()->native(false),
                                TextInput::make('pokok')->label('Pokok')->rupiah()->required()->live(onBlur: true)
                                    ->afterStateUpdated(fn ($component, Get $get, Set $set) => self::rebalanceJadwal($component, $get, $set)),
                                TextInput::make('bunga')->label('Bunga')->rupiah()->live(onBlur: true),
                                Placeholder::make('jumlah')->label('Jumlah Bayar')
                                    ->content(fn (Get $get) => 'Rp ' . number_format(self::money($get('pokok')) + self::money($get('bunga')), 0, ',', '.')),
                            ]),

                        Placeholder::make('preview')
                            ->label('Ringkasan')
                            ->columnSpanFull()
                            ->visible(fn (Get $get, string $operation) => $operation === 'create' && ! empty($get('jadwal')))
                            ->content(function (Get $get): HtmlString {
                                $pokok = self::money($get('pokok'));
                                $rp = fn ($n) => number_format((float) $n, 0, ',', '.');
                                $rows = collect($get('jadwal') ?? []);
                                $tp = $rows->sum(fn ($r) => self::money($r['pokok'] ?? 0));
                                $tb = $rows->sum(fn ($r) => self::money($r['bunga'] ?? 0));
                                $ok = abs($tp - $pokok) < 1;

                                return new HtmlString(sprintf(
                                    '%d cicilan · total pokok <strong>Rp %s</strong> %s · total bunga <strong>Rp %s</strong> · total dibayar <strong>Rp %s</strong>',
                                    $rows->count(), $rp($tp),
                                    $ok ? '<span style="color:rgb(22 163 74)">✓ sama dengan pokok hutang</span>'
                                        : '<span style="color:rgb(220 38 38)">≠ pokok hutang Rp ' . $rp($pokok) . ' (selisih Rp ' . $rp($pokok - $tp) . ')</span>',
                                    $rp($tb), $rp($tp + $tb),
                                ));
                            }),
                        Textarea::make('notes')->label('Catatan')->rows(2)->columnSpanFull()
                            ->placeholder('No. perjanjian kredit, unit yang dijaminkan, dsb.'),
                    ]),
            ]);
    }

    /** "7.000.000" / 7000000 / null → float. */
    private static function money(mixed $v): float
    {
        return (float) (app(\App\Services\Import\AssetImportService::class)->money($v) ?? 0);
    }

    private static function rupiahText(float $n): string
    {
        return number_format(round($n), 0, ',', '.');
    }

    /** Susun daftar cicilan dari pokok, bunga, tenor & jatuh tempo pertama (lalu bisa diedit per baris). */
    private static function fillJadwal(Get $get, Set $set): void
    {
        $pokok = self::money($get('pokok'));
        $tenor = (int) $get('tenor_bulan');
        if ($pokok <= 0 || $tenor < 1 || $tenor > 360) {
            $set('jadwal', []);

            return;
        }
        $rows = app(\App\Services\Accounting\DebtService::class)->scheduleFromInput(
            $pokok, (string) ($get('bunga_mode') ?: 'persen'), (float) $get('bunga_pct'), self::money($get('bunga_nominal')), $tenor,
            Carbon::parse($get('jatuh_tempo_pertama') ?: now()->addMonthNoOverflow()),
            $get('pembulatan_angsuran') ? (int) $get('pembulatan_angsuran') : null,
            $get('pembulatan_bunga') ? (int) $get('pembulatan_bunga') : null,
        );
        $set('jadwal', collect($rows)->mapWithKeys(fn ($r) => [(string) \Illuminate\Support\Str::uuid() => [
            'ke'       => $r['ke'],
            'due_date' => $r['due_date'],
            'pokok'    => self::rupiahText($r['pokok']),
            'bunga'    => self::rupiahText($r['bunga']),
        ]])->all());
    }

    /**
     * Pokok satu cicilan diubah → selisihnya diserap cicilan TERAKHIR (atau cicilan
     * sebelumnya bila yang diubah adalah cicilan terakhir), supaya total pokok
     * tetap sama dengan Pokok Hutang. Bila penyerap jadi minus, dibiarkan dan
     * ringkasan menandai selisihnya.
     */
    private static function rebalanceJadwal($component, Get $get, Set $set): void
    {
        $rows = $get('../../jadwal') ?? [];
        if (count($rows) < 2) {
            return;
        }
        $parts = explode('.', $component->getStatePath());
        $editedKey = $parts[count($parts) - 2] ?? null;
        $keys = array_keys($rows);
        $target = end($keys) === $editedKey ? ($keys[count($keys) - 2] ?? null) : end($keys);
        if ($target === null) {
            return;
        }

        $total = self::money($get('../../pokok'));
        $others = collect($rows)->except([$target])->sum(fn ($r) => self::money($r['pokok'] ?? 0));
        $sisa = $total - $others;
        if ($sisa < 0) {
            return;
        }
        $rows[$target]['pokok'] = self::rupiahText($sisa);
        $set('../../jadwal', $rows);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['nextInstallment', 'payableAccount', 'disbursementJournal'])
                ->withSum(['installments as sisa_pokok' => fn ($i) => $i->where('status', 'belum')], 'pokok')
                ->withCount(['installments', 'installments as lunas_count' => fn ($i) => $i->where('status', 'lunas')]))
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('Belum ada hutang tercatat')
            ->emptyStateDescription('Catat pinjaman bank, leasing unit, atau hutang vendor beserta jadwal cicilannya. Pembelian material kredit otomatis masuk ke sini.')
            ->columns([
                TextColumn::make('debt_number')->label('No.')->searchable()->weight('bold'),
                TextColumn::make('kreditur')->label('Kreditur')->searchable()
                    ->description(fn (Debt $r) => Debt::JENIS[$r->jenis] ?? $r->jenis),
                TextColumn::make('pokok')->label('Pokok')->money('IDR', 0)->alignEnd()->toggleable(),
                TextColumn::make('sisa_pokok')->label('Sisa Pokok')->money('IDR', 0)->alignEnd()->weight('bold')
                    ->state(fn (Debt $r) => (float) ($r->sisa_pokok ?? 0)),
                TextColumn::make('progress')->label('Cicilan')
                    ->state(fn (Debt $r) => "{$r->lunas_count}/{$r->installments_count} lunas"),
                TextColumn::make('nextInstallment.due_date')->label('Jatuh Tempo Berikutnya')->date('d M Y')->placeholder('—')
                    ->description(fn (Debt $r) => $r->nextInstallment
                        ? $r->nextInstallment->dueLabel() . ' · Rp ' . number_format($r->nextInstallment->total(), 0, ',', '.')
                        : null)
                    ->color(fn (Debt $r) => match ($r->nextInstallment?->urgency()) {
                        'overdue' => 'danger', 'soon' => 'warning', default => null,
                    }),
                TextColumn::make('asal')->label('Di Neraca')->badge()
                    ->state(fn (Debt $r) => app(\App\Services\Accounting\DebtService::class)->canRecordOpening($r) ? 'Belum' : 'Tercatat')
                    ->color(fn ($state) => $state === 'Belum' ? 'danger' : 'success')
                    ->tooltip(fn ($state) => $state === 'Belum' ? 'Hutang ini belum punya jurnal. Buka hutang → "Catat ke Neraca (saldo awal)".' : null)
                    ->toggleable(),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn ($state) => Debt::STATUS[$state] ?? $state)
                    ->color(fn ($state) => $state === 'lunas' ? 'success' : 'info'),
            ])
            ->filters([
                SelectFilter::make('jenis')->options(Debt::JENIS),
                SelectFilter::make('status')->options(Debt::STATUS)->default('aktif'),
                Filter::make('perlu_dibayar')->label('Telat / jatuh tempo ≤ 7 hari')
                    ->query(fn (Builder $query) => $query->whereHas('installments', fn ($i) => $i->where('status', 'belum')
                        ->whereDate('due_date', '<=', Carbon::today()->addDays(DebtInstallment::SOON_DAYS)))),
            ])
            ->recordActions([
                ViewAction::make()->label('Jadwal & Bayar'),
                \Filament\Actions\Action::make('lihat_bukti')->liatBukti()->label('Bukti Pencairan'),
            ]);
    }

    public static function getRelations(): array
    {
        return [InstallmentsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListDebts::route('/'),
            'create' => CreateDebt::route('/create'),
            'karyawan' => Pages\EmployeeDebtReport::route('/karyawan'),
            'view'   => ViewDebt::route('/{record}'),
        ];
    }
}
