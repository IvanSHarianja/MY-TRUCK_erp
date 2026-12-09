<?php

namespace App\Filament\Resources\JournalEntries\Tables;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Services\Accounting\JournalService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Tables\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Support\Icons\Heroicon;

class JournalEntriesTable
{
    /**
     * Draft yang menunggu diposting Owner: Saldo Awal, atau ada kas/bank yang
     * berkurang DAN kas/bank yang bertambah (= JournalEntry::needsOwnerApproval,
     * dihitung dari withCount supaya tidak query per baris).
     */
    public static function isPendingTransfer(JournalEntry $r): bool
    {
        return $r->isDraft() && ($r->document_type === 'saldo_awal'
            || ((int) ($r->cash_in_count ?? 0) > 0 && (int) ($r->cash_out_count ?? 0) > 0));
    }

    public static function pendingLabel(JournalEntry $r): string
    {
        return $r->document_type === 'saldo_awal'
            ? 'Saldo awal — menunggu persetujuan Owner'
            : 'Pindah dana — menunggu persetujuan Owner';
    }

    public static function canApproveTransfer(): bool
    {
        return auth()->user()?->canCurrent(\App\Enums\Permission::CashTransferApprove) ?? false;
    }

    public static function canReviewCoa(): bool
    {
        return auth()->user()?->canCurrent(\App\Enums\Permission::JournalPost) ?? false;
    }

    /**
     * "Cek COA" (impor histori): tiap baris bertanda dipilihkan akun yang benar.
     * Akun sama = konfirmasi; akun lain = jurnal reklasifikasi otomatis
     * (jurnal posted tidak diubah). Baris yang dikosongkan tetap menunggu.
     */
    public static function coaReviewAction(): Action
    {
        return Action::make('cek_coa')
            ->label('Cek COA')
            ->icon(Heroicon::ExclamationTriangle)
            ->color('warning')
            ->visible(fn (JournalEntry $record): bool => (int) ($record->coa_pending_count ?? 0) > 0 && static::canReviewCoa())
            ->authorize(fn (): bool => static::canReviewCoa())
            ->modalHeading(fn (JournalEntry $record): string => "Cek COA — {$record->entry_number}")
            ->modalDescription(fn (JournalEntry $record): string => mb_substr((string) $record->description, 0, 160)
                . ' · Pilih akun yang benar. Akun sama dengan tebakan = konfirmasi; akun lain = dibuat jurnal koreksi (reklasifikasi) di tanggal yang sama. Kosongkan bila belum yakin.')
            ->modalSubmitActionLabel('Simpan')
            ->fillForm(fn (JournalEntry $record): array => static::pendingLines($record)->mapWithKeys(fn ($l) => [
                "akun_{$l->id}" => $l->account?->role === \App\Enums\AccountRole::Suspense ? null : $l->account_id,
            ])->all())
            ->schema(fn (JournalEntry $record): array => static::pendingLines($record)->map(function ($l) use ($record) {
                $side = (float) $l->debit > 0 ? 'Debet' : 'Kredit';
                $amount = number_format((float) $l->debit > 0 ? (float) $l->debit : (float) $l->kredit, 0, ',', '.');

                return \Filament\Forms\Components\Select::make("akun_{$l->id}")
                    ->label("{$side} Rp {$amount} — " . mb_substr((string) $l->description, 0, 90))
                    ->helperText(new \Illuminate\Support\HtmlString(e('Sekarang: ' . ($l->account ? "{$l->account->code} {$l->account->name}" : '-'))
                        . '<br>' . e((string) $l->coa_review_note)))
                    ->options(fn (): array => static::postableAccountOptions((int) $record->company_id))
                    ->searchable()
                    ->placeholder('Belum yakin — biarkan menunggu');
            })->values()->all())
            ->action(function (JournalEntry $record, array $data) {
                $done = 0;
                $fixed = [];
                $errors = [];
                foreach (static::pendingLines($record) as $line) {
                    $accId = $data["akun_{$line->id}"] ?? null;
                    if (! $accId) {
                        continue;
                    }
                    try {
                        $acc = Account::withoutGlobalScopes()->where('company_id', $record->company_id)->findOrFail($accId);
                        $kor = app(\App\Services\Accounting\CoaReviewService::class)->resolve($line, $acc, auth()->user());
                        $done++;
                        if ($kor) {
                            $fixed[] = $kor->entry_number;
                        }
                    } catch (\Illuminate\Validation\ValidationException $e) {
                        $errors[] = collect($e->errors())->flatten()->implode(' ');
                    }
                }
                $n = Notification::make()->title("{$done} baris selesai dicek")
                    ->body(($fixed ? 'Jurnal koreksi: ' . implode(', ', $fixed) . '. ' : '') . implode(' ', $errors));
                ($errors ? $n->warning()->persistent() : $n->success())->send();
            });
    }

    /** @return \Illuminate\Support\Collection<int, \App\Models\JournalEntryLine> */
    public static function pendingLines(JournalEntry $record): \Illuminate\Support\Collection
    {
        return $record->lines()->needsCoaReview()->with('account')->orderBy('sort_order')->get();
    }

    /** @return array<int, string> */
    public static function postableAccountOptions(int $companyId): array
    {
        return Account::withoutGlobalScopes()->where('company_id', $companyId)->where('is_active', true)->postable()
            ->where(fn ($q) => $q->whereNull('role')->orWhere('role', '!=', \App\Enums\AccountRole::Suspense->value))
            ->orderBy('code')->get(['id', 'code', 'name'])
            ->mapWithKeys(fn ($a) => [$a->id => "{$a->code} — {$a->name}"])->all();
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (Builder $query) {
                $cash = array_map('intval', Account::cashAccountIds(Filament::getTenant()?->getKey() ?? 0)) ?: [0];

                return $query->withCount([
                    'lines as cash_in_count'  => fn ($l) => $l->whereIn('account_id', $cash)->where('debit', '>', 0),
                    'lines as cash_out_count' => fn ($l) => $l->whereIn('account_id', $cash)->where('kredit', '>', 0),
                    'lines as coa_pending_count' => fn ($l) => $l->needsCoaReview(),
                ]);
            })
            ->defaultSort('entry_date', 'desc')
            ->columns([
                TextColumn::make('entry_number')
                    ->label('No. Jurnal')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('entry_date')
                    ->label('Tanggal')
                    ->date('d M Y')
                    ->sortable(),

                TextColumn::make('document_number')
                    ->label('No. Bukti')
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('document_type')
                    ->label('Jenis')
                    ->badge()
                    ->toggleable(),

                TextColumn::make('businessUnit.code')
                    ->label('Lini')
                    ->badge()
                    ->toggleable(),

                TextColumn::make('description')
                    ->label('Keterangan')
                    ->limit(50)
                    ->tooltip(fn ($record) => $record->description),

                TextColumn::make('total_amount')
                    ->label('Total')
                    ->money('IDR', 0)
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state, JournalEntry $record): string => match (true) {
                        static::isPendingTransfer($record) => 'warning',
                        $state === 'posted' => 'success',
                        $state === 'void'   => 'danger',
                        default             => 'gray',
                    })
                    ->description(fn (JournalEntry $record): ?string => static::isPendingTransfer($record)
                        ? static::pendingLabel($record)
                        : ((int) ($record->coa_pending_count ?? 0) > 0 ? "⚠ Perlu dicek COA ({$record->coa_pending_count} baris)" : null)),

                TextColumn::make('createdBy.name')
                    ->label('Dibuat oleh')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('posted_at')
                    ->label('Tgl Post')
                    ->dateTime('d M Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'draft'  => 'Draft',
                        'posted' => 'Posted',
                        'void'   => 'Void',
                    ]),
                SelectFilter::make('document_type')
                    ->label('Jenis Bukti')
                    ->options([
                        'manual'      => 'Manual',
                        'invoice'     => 'Invoice',
                        'bkm'         => 'BKM',
                        'bkk'         => 'BKK',
                        'jual_beli'   => 'Jual Beli',
                        'penyusutan'  => 'Penyusutan',
                        'penyesuaian' => 'Penyesuaian',
                        'penutup'     => 'Penutup',
                        'pembalik'    => 'Pembalik',
                        'saldo_awal'  => 'Saldo Awal',
                    ]),
                Filter::make('menunggu_owner')
                    ->label('Menunggu persetujuan Owner (pindah dana / saldo awal)')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->pendingOwnerApproval(Filament::getTenant()?->getKey() ?? 0)),
                SelectFilter::make('business_unit_id')
                    ->label('Lini Bisnis')
                    ->relationship('businessUnit', 'name'),
                SelectFilter::make('period_month')
                    ->label('Bulan')
                    ->options([
                        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
                        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
                        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
                    ]),
            ])
            ->recordActions([
                Action::make('lihat_bukti')->liatBukti(),

                Action::make('post')
                    ->icon(Heroicon::CheckCircle)
                    ->color('success')
                    ->authorize(fn (): bool => auth()->user()?->canCurrent(\App\Enums\Permission::JournalPost) ?? false)
                    // Draft pindah dana: tombol Post hanya untuk pemberi persetujuan (Owner).
                    ->visible(fn (JournalEntry $record): bool => $record->isDraft()
                        && (! static::isPendingTransfer($record) || static::canApproveTransfer()))
                    ->label(fn (JournalEntry $record): string => static::isPendingTransfer($record) ? 'Setujui & Post' : 'Post')
                    ->requiresConfirmation()
                    ->modalHeading(fn (JournalEntry $record): string => static::isPendingTransfer($record)
                        ? ($record->document_type === 'saldo_awal' ? 'Setujui saldo awal?' : 'Setujui pindah dana?') : 'Post Jurnal')
                    ->modalDescription(fn (JournalEntry $record): \Illuminate\Support\HtmlString => new \Illuminate\Support\HtmlString(
                        (static::isPendingTransfer($record)
                            ? e('Rp ' . number_format((float) $record->total_amount, 0, ',', '.') . ' — ' . $record->description
                                . '. Setelah di-post, saldo rekening berubah dan jurnal hanya bisa di-void.')
                            : 'Setelah di-post, jurnal tidak bisa diedit lagi. Hanya bisa di-void (dibalik).')
                        . ($record->bukti_tf_url
                            ? '<br><a href="' . e($record->bukti_tf_url) . '" target="_blank" class="text-primary-600 underline">Lihat bukti transfer</a>'
                            : (static::isPendingTransfer($record) ? '<br><em>Belum ada bukti transfer dilampirkan.</em>' : ''))))
                    // Sidik isi saat jendela dibuka — tolak bila draft diubah sebelum dikonfirmasi.
                    ->fillForm(fn (JournalEntry $record): array => ['fingerprint' => $record->contentFingerprint()])
                    ->schema([\Filament\Forms\Components\Hidden::make('fingerprint')])
                    ->action(function (JournalEntry $record, array $data) {
                        $fresh = $record->fresh();
                        if (! $fresh || ! $fresh->isDraft() || ($data['fingerprint'] ?? null) !== $fresh->contentFingerprint()) {
                            Notification::make()->warning()->title('Jurnal berubah')
                                ->body('Draft ini diubah atau sudah diproses orang lain sejak jendela konfirmasi dibuka. Periksa lagi sebelum memposting.')
                                ->persistent()->send();

                            return;
                        }
                        try {
                            app(JournalService::class)->post($fresh);
                            Notification::make()
                                ->title('Jurnal berhasil di-post')
                                ->success()
                                ->send();
                        } catch (\Illuminate\Validation\ValidationException $e) {
                            Notification::make()
                                ->title('Gagal post jurnal')
                                ->body(collect($e->errors())->flatten()->implode(' '))
                                ->danger()
                                ->send();
                        }
                    }),

                static::coaReviewAction(),

                Action::make('void')
                    ->label('Void')
                    ->icon(Heroicon::XCircle)
                    ->color('danger')
                    ->visible(fn (JournalEntry $record): bool => $record->isPosted()
                        && (auth()->user()?->can('void', $record) ?? false))
                    ->requiresConfirmation()
                    ->modalHeading('Void Jurnal')
                    ->modalDescription('Akan dibuatkan jurnal pembalik otomatis. Jurnal asli tetap ada (untuk audit trail).')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Alasan Void')
                            ->required()
                            ->rows(2),
                    ])
                    ->action(function (JournalEntry $record, array $data) {
                        try {
                            app(JournalService::class)->void($record, $data['reason']);
                            Notification::make()
                                ->title('Jurnal di-void & jurnal pembalik dibuat')
                                ->success()
                                ->send();
                        } catch (\Illuminate\Validation\ValidationException $e) {
                            Notification::make()
                                ->title('Gagal void jurnal')
                                ->body(collect($e->errors())->flatten()->implode(' '))
                                ->danger()
                                ->send();
                        }
                    }),

                EditAction::make()
                    ->visible(fn (JournalEntry $record): bool => $record->isDraft()),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->action(function ($records) {
                            $deleted = 0;
                            foreach ($records as $record) {
                                if ($record->isDraft()) {
                                    $record->delete();
                                    $deleted++;
                                }
                            }
                            Notification::make()
                                ->title("$deleted jurnal draft dihapus")
                                ->body('Jurnal posted/void tidak ikut dihapus (audit trail).')
                                ->success()
                                ->send();
                        }),
                ]),
            ]);
    }
}
