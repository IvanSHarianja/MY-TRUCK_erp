<?php

namespace App\Filament\Pages\Tenancy;

use App\Models\Company;
use App\Services\CoaImportService;
use App\Services\CompanyCopyService;
use App\Services\CompanyTemplateService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Pages\Tenancy\RegisterTenant;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RegisterCompany extends RegisterTenant
{
    public static function getLabel(): string
    {
        return 'Daftarkan PT Baru';
    }

    /**
     * Otorisasi akses halaman + tombol "Daftarkan PT Baru" di tenant menu.
     *
     * Aturan:
     *   - User yang belum punya PT sama sekali → HARUS bisa akses (first-time
     *     onboarding — kalau di-block, dia tidak bisa berbuat apa-apa).
     *   - User yang sudah punya PT → HANYA boleh register PT baru kalau dia
     *     owner minimal di salah satu PT yang dia punya akses.
     *
     * Filament respect canView() untuk sembunyikan tombol di tenant menu
     * sekaligus 403 halaman kalau diakses langsung via URL.
     */
    public static function canView(): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        $activeCompanies = $user->companies()
            ->wherePivot('is_active', true)
            ->get();

        // First-time onboarding — belum ada PT apapun.
        if ($activeCompanies->isEmpty()) {
            return true;
        }

        // Existing user — cek apakah owner di minimal 1 PT.
        return $activeCompanies->contains(fn ($c) => $c->pivot->role === 'owner');
    }

    /**
     * Heading dinamis: user baru (0 tenant) dapat sapaan welcome,
     * user existing (mau tambah company) dapat label singkat.
     */
    public function getHeading(): string
    {
        if ($this->isFirstTimeUser()) {
            return '👋 Selamat Datang di MY-TRUCK';
        }
        return 'Daftarkan Perusahaan Baru';
    }

    public function getSubheading(): ?string
    {
        if ($this->isFirstTimeUser()) {
            return 'Anda belum terdaftar di perusahaan mana pun. Silakan daftarkan perusahaan pertama Anda.';
        }
        return 'Perusahaan baru akan otomatis mendapat COA standar dan lini bisnis default.';
    }

    /**
     * Cek apakah user login belum punya company sama sekali.
     * Dipakai untuk conditional welcome message.
     */
    protected function isFirstTimeUser(): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }
        return $user->getTenants(Filament::getPanel('admin'))->isEmpty();
    }

    public function form(Schema $schema): Schema
    {
        $coaCount = app(CompanyTemplateService::class)->accountCount();

        return $schema
            ->components([
                Section::make('Identitas Perusahaan')
                    ->description("Sistem akan otomatis menyediakan COA standar ({$coaCount} akun) & 5 lini bisnis untuk PT baru.")
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Nama Perusahaan')
                            ->placeholder('PT Maju Terus')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function ($state, callable $set) {
                                if ($state) {
                                    $set('slug', Str::slug($state));
                                }
                            }),

                        TextInput::make('slug')
                            ->label('Slug (URL)')
                            ->placeholder('maju-terus')
                            ->required()
                            ->maxLength(255)
                            ->helperText('Otomatis dibuat dari nama. URL: /admin/{slug}')
                            ->unique('companies', 'slug'),

                        TextInput::make('owner_name')
                            ->label('Nama Pimpinan')
                            ->placeholder('Bapak / Ibu ...')
                            ->maxLength(255),

                        Select::make('fiscal_year')
                            ->label('Tahun Buku')
                            ->options(collect(range(now()->year - 2, now()->year + 1))
                                ->mapWithKeys(fn ($y) => [$y => (string) $y]))
                            ->default(now()->year)
                            ->required()
                            ->native(false),

                        DatePicker::make('fiscal_start')
                            ->label('Awal Periode Buku')
                            ->default(now()->startOfYear())
                            ->required()
                            ->native(false),

                        DatePicker::make('fiscal_end')
                            ->label('Akhir Periode Buku')
                            ->default(now()->endOfYear())
                            ->required()
                            ->native(false),
                    ]),

                Section::make('Mode Setup Data Awal')
                    ->description('Pilih apakah sistem menyiapkan data master otomatis, menyalin dari PT yang sudah ada, Anda import COA dari Excel, atau setup manual dari nol.')
                    ->schema([
                        Radio::make('seed_mode')
                            ->label('Cara Setup')
                            ->required()
                            ->live()
                            ->default('template')
                            ->options(fn (): array => array_filter([
                                'template' => "Standar (Rekomendasi) — Auto-setup COA {$coaCount} akun + 5 lini bisnis + 7 material default",
                                'copy'     => $this->copySources() !== [] ? 'Salin dari PT yang sudah ada — COA, lini bisnis, dan master data pilihan' : null,
                                'import'   => 'Import COA dari Excel — Pakai COA milik PT Anda dari file .xlsx',
                                'empty'    => 'Kosongan — Saya akan buat COA dan master data manual',
                            ]))
                            ->descriptions([
                                'copy'     => 'COA disalin persis (kode, induk/sub-akun, Peran, sub-kategori, arus kas) beserta lini bisnis. Transaksi, saldo, invoice, kontrak, aset, hutang, dan user TIDAK disalin — PT baru mulai dari nol; catat saldo awal lewat jurnal Saldo Awal.',
                                'template' => 'Cocok untuk perusahaan alat berat / dump truck / kontraktor pengurugan. Struktur akun mengikuti standar akuntansi Indonesia. Langsung bisa pakai fitur transaksi.',
                                'import'   => 'Cocok kalau perusahaan Anda sudah punya COA sendiri (mis. dari MYOB / Accurate / Zahir / Excel manual). Download template dulu, isi sesuai COA Anda, lalu upload.',
                                'empty'    => 'Cocok kalau perusahaan Anda punya struktur COA khusus. Perhatian: fitur transaksi (invoice, jurnal, penyusutan) BARU bisa dipakai setelah Anda buat minimal akun-akun ini di menu Master Data: 111100 Kas, 111200 Piutang, 221100 Utang, 441xxx Pendapatan, 551xxx Beban HPP, 552xxx Beban Operasional.',
                            ]),

                        Select::make('copy_source_id')
                            ->label('Salin dari PT')
                            ->native(false)
                            ->options(fn (): array => $this->copySources())
                            ->visible(fn (Get $get): bool => $get('seed_mode') === 'copy')
                            ->required(fn (Get $get): bool => $get('seed_mode') === 'copy')
                            ->helperText('Hanya PT tempat Anda menjadi Owner.'),

                        CheckboxList::make('copy_include')
                            ->label('Ikut disalin')
                            ->options(CompanyCopyService::OPTIONAL)
                            ->default(array_keys(CompanyCopyService::OPTIONAL))
                            ->columns(2)
                            ->helperText('COA dan lini bisnis selalu disalin. Material disalin tanpa stok dan harga pokok; karyawan tanpa unit yang dipegang.')
                            ->visible(fn (Get $get): bool => $get('seed_mode') === 'copy'),

                        Actions::make([
                            Action::make('downloadCoaTemplate')
                                ->label('Download Template Excel')
                                ->icon('heroicon-o-arrow-down-tray')
                                ->color('primary')
                                ->url('/coa-template.xlsx', shouldOpenInNewTab: true),
                        ])
                            ->visible(fn (Get $get): bool => $get('seed_mode') === 'import'),

                        FileUpload::make('coa_excel_path')
                            ->label('File Excel COA (.xlsx)')
                            ->helperText('Dua format diterima: (1) template MY-TRUCK — kolom Kode, Nama Akun, Kategori, Kode Parent (hapus baris contoh); atau (2) file COA Anda sendiri dengan judul kolom KODE, NAMA AKUN, TYPE (Header/Child), boleh plus Kategori, Sub-Kategori, Saldo Normal, Arus Kas, Peran. Maksimal 5 MB.')
                            ->acceptedFileTypes([
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            ])
                            ->maxSize(5120)
                            ->disk('local')
                            ->directory('coa-imports')
                            ->visibility('private')
                            ->visible(fn (Get $get): bool => $get('seed_mode') === 'import')
                            ->required(fn (Get $get): bool => $get('seed_mode') === 'import'),
                    ]),

                Section::make('Kontak (Opsional)')
                    ->columns(2)
                    ->schema([
                        TextInput::make('phone')->label('Telepon')->tel()->maxLength(30),
                        TextInput::make('email')->label('Email')->email()->maxLength(255),
                        Textarea::make('address')->label('Alamat')->rows(2)->columnSpanFull(),
                    ])
                    ->collapsed(),
            ]);
    }

    protected function handleRegistration(array $data): Company
    {
        $seedMode     = $data['seed_mode'] ?? 'template';
        $relativePath = $data['coa_excel_path'] ?? null;
        $importCount  = 0;

        try {
            // Atomic: kalau seed apapun gagal (parse Excel, constraint, dll),
            // Company::create + attach user OTOMATIS rollback. Tidak butuh
            // compensating $company->delete() lagi — DB transaction yang urus.
            $company = DB::transaction(function () use ($data, $seedMode, $relativePath, &$importCount) {
                $company = Company::create([
                    'name'         => $data['name'],
                    'slug'         => $data['slug'],
                    'owner_name'   => $data['owner_name'] ?? null,
                    'fiscal_year'  => $data['fiscal_year'],
                    'fiscal_start' => $data['fiscal_start'],
                    'fiscal_end'   => $data['fiscal_end'],
                    'phone'        => $data['phone']   ?? null,
                    'email'        => $data['email']   ?? null,
                    'address'      => $data['address'] ?? null,
                    'is_active'    => true,
                ]);

                $company->users()->attach(auth()->id(), [
                    'role'      => 'owner',
                    'is_active' => true,
                ]);

                if ($seedMode === 'template') {
                    app(CompanyTemplateService::class)->seedDefaults($company);
                } elseif ($seedMode === 'copy') {
                    $source = Company::query()->find($data['copy_source_id'] ?? null);
                    if (! $source) {
                        throw ValidationException::withMessages(['copy_source_id' => 'Pilih PT yang akan disalin.']);
                    }
                    $copier = app(CompanyCopyService::class);
                    $copier->copy($source, $company, auth()->user(), (array) ($data['copy_include'] ?? []));
                    $this->copyReport = $copier->report + ['source' => $source->name];
                } elseif ($seedMode === 'import') {
                    if (! $relativePath) {
                        throw ValidationException::withMessages([
                            'coa_excel_path' => 'File Excel wajib di-upload untuk mode Import.',
                        ]);
                    }

                    $absolutePath = Storage::disk('local')->path($relativePath);

                    $importer    = app(CoaImportService::class);
                    $importCount = $importer->seedFromExcel($company, $absolutePath);
                    $this->importReport = $importer->report;

                    // BU + Material default tetap di-seed (fitur operasional langsung jalan).
                    // Dalam outer transaction: kalau ini fail, COA + Company juga rollback.
                    app(CompanyTemplateService::class)->seedBusinessUnits($company);
                    app(CompanyTemplateService::class)->seedMaterials($company);
                }
                // 'empty' → no-op

                return $company;
            });
        } finally {
            // Cleanup file upload dalam semua kondisi (sukses / gagal / exception apapun).
            // Diletakkan di luar transaction karena filesystem tidak transactional —
            // kalau delete gagal, minimal transaction DB tidak terganggu.
            if ($relativePath) {
                Storage::disk('local')->delete($relativePath);
            }
        }

        // Notification HANYA dikirim setelah transaction commit — supaya "sukses"
        // tidak salah kirim kalau transaction rollback.
        $this->sendPostRegistrationNotification($seedMode, $importCount, $company);

        return $company;
    }

    /** Ringkasan CoaImportService untuk notifikasi (slot dilewati, peran ditebak). */
    private array $importReport = [];

    /** Ringkasan CompanyCopyService untuk notifikasi. */
    private array $copyReport = [];

    /** @return array<int, string> PT yang boleh disalin user ini (Owner aktif). */
    protected function copySources(): array
    {
        $user = auth()->user();

        return $user ? CompanyCopyService::sourceOptions($user)->pluck('name', 'id')->all() : [];
    }

    private function sendPostRegistrationNotification(string $seedMode, int $importCount, ?Company $company = null): void
    {
        if ($seedMode === 'template') {
            Notification::make()
                ->title('PT tersedia dengan template lengkap')
                ->body('COA ' . app(CompanyTemplateService::class)->accountCount() . ' akun, 5 lini bisnis, dan 7 material default telah di-set. Anda bisa langsung input transaksi.')
                ->success()
                ->duration(8000)
                ->send();
        } elseif ($seedMode === 'copy') {
            $r = $this->copyReport;
            $labels = ['accounts' => 'akun', 'business_units' => 'lini bisnis', 'materials' => 'material',
                'clients' => 'klien', 'vendors' => 'vendor', 'employees' => 'karyawan'];
            $parts = collect($labels)->filter(fn ($l, $k) => isset($r[$k]))->map(fn ($l, $k) => "{$r[$k]} {$l}")->implode(', ');

            Notification::make()
                ->title('PT tersedia dengan data salinan')
                ->body("Disalin dari {$r['source']}: {$parts}. Transaksi dan saldo tidak ikut — catat saldo awal rekening, piutang, dan aset lewat jurnal Saldo Awal.")
                ->success()
                ->persistent()
                ->send();
        } elseif ($seedMode === 'import') {
            $r = $this->importReport;
            $lines = array_filter([
                "Berhasil import {$importCount} akun dari file Excel Anda. 5 lini bisnis + 7 material default juga sudah di-set.",
                ! empty($r['skipped_slots']) ? "{$r['skipped_slots']} baris tanpa TYPE (slot cadangan) dilewati." : null,
                ! empty($r['roles_guessed']) ? "{$r['roles_guessed']} peran akun diisi dari tebakan nama — periksa di Master Data → Daftar Akun." : null,
                $company ? \App\Support\AccountRoleReadiness::summary($company->id) : null,
            ]);
            $incomplete = $company && \App\Support\AccountRoleReadiness::missing($company->id) !== [];

            Notification::make()
                ->title('PT tersedia dengan COA hasil import')
                ->body(implode("\n\n", $lines))
                ->{$incomplete ? 'warning' : 'success'}()
                ->persistent()
                ->send();
        } else {
            Notification::make()
                ->title('PT terbuat dalam mode kosongan')
                ->body('Silakan setup Chart of Accounts di Master Data → Daftar Akun sebelum mulai input transaksi. Minimal akun yang wajib ada: Kas, Piutang, Utang, Pendapatan, Beban HPP, Beban Operasional.')
                ->warning()
                ->duration(15000)
                ->persistent()
                ->send();
        }
    }
}
