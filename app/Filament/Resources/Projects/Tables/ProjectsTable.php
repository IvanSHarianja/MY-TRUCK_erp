<?php

namespace App\Filament\Resources\Projects\Tables;

use App\Enums\Permission;
use App\Models\Account;
use App\Models\Project;
use App\Services\Accounting\ProjectService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ProjectsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('project_number', 'desc')
            ->columns([
                TextColumn::make('project_number')
                    ->label('No. Proyek')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('name')
                    ->label('Nama Proyek')
                    ->searchable()
                    ->limit(30)
                    ->tooltip(fn ($record) => $record->name),

                TextColumn::make('client.name')
                    ->label('Pelanggan')
                    ->limit(20)
                    ->searchable(),

                TextColumn::make('jenis_pekerjaan')
                    ->label('Jenis')
                    ->badge()
                    ->color('info')
                    ->toggleable(),

                TextColumn::make('nilai_kontrak')
                    ->label('Nilai Kontrak')
                    ->money('IDR')
                    ->sortable(),

                TextColumn::make('progress_pct')
                    ->label('Progress Fisik')
                    ->getStateUsing(fn ($record) => number_format($record->progress_pct, 1) . '%')
                    ->badge()
                    ->color(fn ($record) => match (true) {
                        (float) $record->progress_pct >= 100 => 'success',
                        (float) $record->progress_pct >= 50  => 'info',
                        (float) $record->progress_pct >= 25  => 'warning',
                        default                              => 'gray',
                    }),

                TextColumn::make('tertagih_pct')
                    ->label('Tertagih %')
                    ->getStateUsing(fn ($record) => number_format($record->tertagih_pct, 1) . '%')
                    ->alignEnd(),

                TextColumn::make('tertagih_nilai')
                    ->label('Sudah Ditagih')
                    ->money('IDR')
                    ->getStateUsing(fn ($record) => $record->tertagih_nilai),

                TextColumn::make('sisa_nilai')
                    ->label('Sisa Nilai')
                    ->money('IDR')
                    ->getStateUsing(fn ($record) => $record->sisa_nilai)
                    ->weight('bold'),

                TextColumn::make('dp_diterima')
                    ->label('DP Diterima')
                    ->money('IDR')
                    ->toggleable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn ($state) => match ($state) {
                        'berjalan' => 'success',
                        'selesai'  => 'gray',
                        'batal'    => 'danger',
                    }),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'berjalan' => 'Berjalan',
                        'selesai'  => 'Selesai',
                        'batal'    => 'Batal',
                    ]),
            ])
            ->recordActions([
                ActionGroup::make([
                    // Bukti transfer DP — tersimpan di jurnal DP (bisa lebih dari satu DP).
                    Action::make('bukti_dp')
                        ->label('Bukti DP')
                        ->icon(Heroicon::OutlinedPhoto)
                        ->color('info')
                        ->visible(fn (Project $r): bool => self::dpJournalsWithBukti($r)->isNotEmpty())
                        ->modalHeading(fn (Project $r) => "Bukti transfer DP — {$r->project_number}")
                        ->modalContent(fn (Project $r) => new \Illuminate\Support\HtmlString(
                            '<ul style="display:grid;gap:.5rem">' . self::dpJournalsWithBukti($r)->map(fn ($j) => sprintf(
                                '<li>%s · Rp %s · <a href="%s" target="_blank" class="text-primary-600 underline">Lihat bukti</a>%s</li>',
                                e($j->entry_date->format('d/m/Y')),
                                number_format((float) $j->total_amount, 0, ',', '.'),
                                e($j->bukti_tf_url),
                                $j->status === 'void' ? ' <em>(void)</em>' : '',
                            ))->implode('') . '</ul>'))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Tutup'),

                    // Terima DP
                    Action::make('terima_dp')
                        ->label('Terima DP')
                        ->icon(Heroicon::OutlinedArrowDownTray)
                        ->color('success')
                        // authorize(): sembunyikan DAN tolak eksekusi di server.
                        ->authorize(fn (): bool => auth()->user()?->canCurrent(Permission::PaymentManage) ?? false)
                        ->visible(fn (Project $p): bool => $p->isBerjalan())
                        ->schema([
                            DatePicker::make('dp_date')
                                ->label('Tanggal Terima')
                                ->required()
                                ->default(now())
                                ->native(false),

                            Select::make('cash_account_id')
                                ->label('Diterima ke Akun')
                                ->required()
                                ->options(fn (Project $record) => Account::cashAccounts($record->company_id)
                                    ->mapWithKeys(fn ($a) => [$a->id => "[{$a->code}] {$a->name}"])
                                    ->toArray())
                                ->searchable()
                                ->helperText(fn (Project $record): string => Account::cashAccounts($record->company_id)->isEmpty()
                                    ? '⚠️ Belum ada sub-akun kas/bank. Buat akun parent kas (mis. [111100] Kas dan Bank) di Master Data → Daftar Akun, lalu tambah sub-akun spesifik di bawahnya.'
                                    : 'Pilih sub-akun spesifik bank/kas. Akun HEADER dan akun tanpa parent tidak muncul.'),

                            TextInput::make('amount')
                                ->label('Nominal DP (Rp)')
                                ->required()
                                ->rupiah()
                                ->maxValue(function (Project $r): float {
                                    $tertagihNilai = round((float) $r->nilai_kontrak * (float) $r->tertagih_pct / 100, 2);
                                    $sisa = (float) $r->nilai_kontrak - $tertagihNilai - (float) $r->dp_diterima;
                                    return max(0, round($sisa, 2));
                                })
                                ->helperText(function (Project $r): string {
                                    $tertagihNilai = round((float) $r->nilai_kontrak * (float) $r->tertagih_pct / 100, 2);
                                    $sisa = max(0, round((float) $r->nilai_kontrak - $tertagihNilai - (float) $r->dp_diterima, 2));
                                    return sprintf(
                                        'Nilai kontrak: Rp %s | Tertagih: Rp %s (%s%%) | DP existing: Rp %s | Sisa yang bisa jadi DP: Rp %s',
                                        number_format((float) $r->nilai_kontrak, 0, ',', '.'),
                                        number_format($tertagihNilai, 0, ',', '.'),
                                        number_format((float) $r->tertagih_pct, 1, ',', '.'),
                                        number_format((float) $r->dp_diterima, 0, ',', '.'),
                                        number_format($sisa, 0, ',', '.'),
                                    );
                                }),

                            Textarea::make('notes')
                                ->label('Catatan')
                                ->rows(2),

                            FileUpload::make('bukti_tf_path')->buktiTf(),
                        ])
                        ->modalHeading('Terima Uang Muka Proyek')
                        ->modalDescription('Jurnal otomatis: Dr Kas/Bank, Cr Uang Muka Proyek (221170)')
                        ->action(function (array $data, Project $record) {
                            try {
                                $account = Account::findOrFail($data['cash_account_id']);
                                app(ProjectService::class)->terimaDP(
                                    project: $record,
                                    cashAccount: $account,
                                    amount: (float) $data['amount'],
                                    date: \Carbon\Carbon::parse($data['dp_date']),
                                    notes: $data['notes'] ?? null,
                                    buktiTfPath: $data['bukti_tf_path'] ?? null,
                                );
                                Notification::make()
                                    ->title('DP diterima — jurnal otomatis di-post')
                                    ->success()->send();
                            } catch (\Illuminate\Validation\ValidationException $e) {
                                Notification::make()
                                    ->title('Gagal terima DP')
                                    ->body(collect($e->errors())->flatten()->implode(' '))
                                    ->danger()->send();
                            }
                        }),

                    // Update Progress
                    Action::make('update_progress')
                        ->label('Update Progress')
                        ->icon(Heroicon::OutlinedChartBar)
                        ->color('info')
                        ->authorize(fn (): bool => auth()->user()?->canCurrent(Permission::OperationalManage) ?? false)
                        ->visible(fn (Project $p): bool => $p->isBerjalan())
                        ->schema([
                            DatePicker::make('update_date')
                                ->label('Tanggal Update')
                                ->required()
                                ->default(now())
                                ->native(false),

                            TextInput::make('progress_pct')
                                ->label('Progress Fisik (%)')
                                ->required()
                                ->numeric()
                                ->minValue(0)
                                ->maxValue(100)
                                ->step(0.1)
                                ->suffix('%')
                                ->helperText(fn (Project $r) => 'Progress sekarang: ' . $r->progress_pct . '% (tidak boleh mundur)'),

                            Textarea::make('notes')
                                ->label('Catatan Update')
                                ->rows(2)
                                ->placeholder('contoh: Galian selesai, mulai timbunan'),
                        ])
                        ->action(function (array $data, Project $record) {
                            try {
                                app(ProjectService::class)->updateProgress(
                                    project: $record,
                                    progressPct: (float) $data['progress_pct'],
                                    notes: $data['notes'] ?? null,
                                    date: \Carbon\Carbon::parse($data['update_date']),
                                );
                                Notification::make()
                                    ->title('Progress diperbarui ke ' . $data['progress_pct'] . '%')
                                    ->success()->send();
                            } catch (\Illuminate\Validation\ValidationException $e) {
                                Notification::make()
                                    ->title('Gagal update progress')
                                    ->body(collect($e->errors())->flatten()->implode(' '))
                                    ->danger()->send();
                            }
                        }),

                    // Tagih Termin
                    Action::make('tagih_termin')
                        ->label('Tagih Termin')
                        ->icon(Heroicon::Banknotes)
                        ->color('warning')
                        ->authorize(fn (): bool => auth()->user()?->canCurrent(Permission::InvoiceCreate) ?? false)
                        ->visible(fn (Project $p): bool => $p->isBerjalan() && (float) $p->progress_pct > (float) $p->tertagih_pct)
                        ->schema([
                            DatePicker::make('invoice_date')
                                ->label('Tanggal Invoice')
                                ->required()
                                ->default(now())
                                ->native(false),

                            TextInput::make('termin_pct')
                                ->label('Persen Termin (%)')
                                ->required()
                                ->numeric()
                                ->minValue(0.01)
                                ->step(0.01)
                                ->suffix('%')
                                ->live(onBlur: true)
                                // Pratinjau: bruto, potongan DP proporsional, dan nilai invoice bersih.
                                ->helperText(function (Project $r, $state): string {
                                    $rp = fn ($n) => 'Rp ' . number_format((float) $n, 0, ',', '.');
                                    $maxPct = max(0, min(100, (float) $r->progress_pct) - (float) $r->tertagih_pct);
                                    $sisaDp = max(0, (float) $r->dp_diterima - (float) $r->dp_dipotong);
                                    $info = sprintf('Progress fisik %s%% · tertagih %s%% · maks. termin %s%% · sisa uang muka %s',
                                        $r->progress_pct, $r->tertagih_pct, rtrim(rtrim(number_format($maxPct, 2, ',', '.'), '0'), ','), $rp($sisaDp));

                                    $pct = (float) $state;
                                    if ($pct <= 0) {
                                        return $info;
                                    }
                                    $gross = round((float) $r->nilai_kontrak * $pct / 100, 2);
                                    $potong = app(ProjectService::class)->dpDeduction($r, $pct);

                                    return $info . sprintf(' — Termin %s%%: %s − potongan uang muka %s = invoice %s',
                                        $pct, $rp($gross), $rp($potong), $rp($gross - $potong));
                                }),

                            Textarea::make('description')
                                ->label('Keterangan Termin')
                                ->rows(2)
                                ->placeholder('contoh: Termin galian & land clearing'),
                        ])
                        ->modalHeading('Tagih Termin Proyek')
                        ->action(function (array $data, Project $record) {
                            try {
                                $invoice = app(ProjectService::class)->tagihTermin(
                                    project: $record,
                                    terminPct: (float) $data['termin_pct'],
                                    invoiceDate: \Carbon\Carbon::parse($data['invoice_date']),
                                    description: $data['description'] ?? null,
                                );
                                Notification::make()
                                    ->title('Termin ' . $data['termin_pct'] . '% berhasil ditagih')
                                    ->body($invoice->invoice_number . ' — Rp ' . number_format($invoice->amount, 0, ',', '.'))
                                    ->success()->send();
                            } catch (\Illuminate\Validation\ValidationException $e) {
                                Notification::make()
                                    ->title('Gagal tagih termin')
                                    ->body(collect($e->errors())->flatten()->implode(' '))
                                    ->danger()->send();
                            }
                        }),

                    // Tutup Proyek
                    Action::make('selesai')
                        ->label('Tutup Proyek')
                        ->icon(Heroicon::CheckCircle)
                        ->color('gray')
                        ->authorize(fn (): bool => auth()->user()?->canCurrent(Permission::OperationalManage) ?? false)
                        ->visible(fn (Project $p): bool => $p->isBerjalan())
                        ->requiresConfirmation()
                        ->modalDescription('Pastikan semua progress sudah 100% dan semua termin sudah ditagih.')
                        ->action(function (Project $record) {
                            try {
                                app(ProjectService::class)->selesai($record);
                                Notification::make()->title('Proyek ditutup')->success()->send();
                            } catch (\Illuminate\Validation\ValidationException $e) {
                                Notification::make()
                                    ->title('Gagal tutup')
                                    ->body(collect($e->errors())->flatten()->implode(' '))
                                    ->danger()->send();
                            }
                        }),

                    EditAction::make(),
                ])
                ->label('Aksi')
                ->icon(Heroicon::EllipsisVertical)
                ->button(),
            ]);
    }

    /** Jurnal DP proyek yang punya bukti transfer. */
    private static function dpJournalsWithBukti(Project $project): \Illuminate\Support\Collection
    {
        return \App\Models\JournalEntry::withoutGlobalScopes()
            ->where('company_id', $project->company_id)
            ->fromSource($project)
            ->where('document_number', 'like', 'DP-%')
            ->whereNotNull('bukti_tf_path')
            ->orderBy('entry_date')
            ->get();
    }
}
