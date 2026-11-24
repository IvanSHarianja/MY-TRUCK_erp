<?php

namespace App\Filament\Support;

use App\Models\ArmadaContract;
use App\Models\OperationalCostRequest;
use App\Models\RentalContract;
use App\Models\RentalLog;
use App\Models\RitLog;
use App\Services\Accounting\OperationalCostRequestService;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * Bagian "Biaya yang harus dibayar keuangan" di form log ritase & jam kerja.
 * Nominal diisi admin (default dari standar kontrak) → pengajuan ke menu
 * Biaya Operasional (OperationalCostRequestService). Tidak ada jurnal di sini.
 */
class OperationalCostFields
{
    /** @param list<string> $components kunci OperationalCostRequest::COMPONENTS yang tampil */
    public static function section(array $components): Section
    {
        $fields = [];
        foreach ($components as $k) {
            $field = TextInput::make("biaya_{$k}")
                ->label(OperationalCostRequest::COMPONENTS[$k])
                ->rupiah()
                // Log baru: standar kontrak untuk 1 rit / 1 hari kerja.
                ->default(function ($livewire) use ($k) {
                    $contract = method_exists($livewire, 'getOwnerRecord') ? $livewire->getOwnerRecord() : null;
                    if (! $contract instanceof ArmadaContract && ! $contract instanceof RentalContract) {
                        return null;
                    }
                    $initial = $contract instanceof ArmadaContract
                        ? ['rit_count' => $contract->satuan() === 'per_hari' ? 0 : 1, 'hari_kerja' => 1]
                        : ['jam_kerja' => null];
                    $v = self::defaults($contract, $initial)[$k] ?? 0;

                    return $v > 0 ? number_format($v, 0, ',', '.') : null;
                })
                ->live(onBlur: true)
                ->disabled(fn (?Model $record) => self::processed($record));
            if ($k === 'solar') {
                $field->helperText('Isi bila solar dibeli tunai oleh supir/operator. Solar dari depo / voucher: kosongkan.');
            }
            $fields[] = $field;
        }

        $fields[] = Placeholder::make('biaya_total')
            ->label('Total diajukan')
            ->content(function (Get $get, ?Model $record) use ($components): HtmlString {
                $total = collect($components)->sum(fn ($k) => self::money($get("biaya_{$k}")));
                $req = self::requestFor($record);
                $status = $req && ! $req->isPending()
                    ? ' <span style="color:rgb(22 163 74)">· ' . e(OperationalCostRequest::STATUS[$req->status])
                        . ($req->paid_date ? ' ' . $req->paid_date->format('d/m/Y') : '') . '</span>'
                    : '';

                return new HtmlString('<strong>Rp ' . number_format($total, 0, ',', '.') . '</strong>' . $status);
            })
            ->columnSpanFull();

        return Section::make('Biaya yang harus dibayar keuangan')
            ->description('Diajukan ke keuangan di menu Biaya Operasional (belum dijurnal). Terisi dari standar kontrak — '
                . 'ubah sesuai uang yang benar-benar diberikan; kosongkan bila tidak ada biaya hari ini.')
            ->columns(2)
            ->columnSpanFull()
            ->schema($fields);
    }

    /** Isi default dari standar kontrak (dipanggil saat rit / hari / jam berubah di form baru). */
    public static function fillDefaults(Get $get, Set $set, ArmadaContract|RentalContract $contract): void
    {
        foreach (self::defaults($contract, $get) as $k => $v) {
            $set("biaya_{$k}", $v > 0 ? number_format($v, 0, ',', '.') : null);
        }
    }

    /** @return array<string, float> */
    public static function defaults(ArmadaContract|RentalContract $contract, Get|array $state): array
    {
        $val = fn (string $key) => $state instanceof Get ? $state($key) : ($state[$key] ?? null);
        $op = $contract->includesOperator();

        if ($contract instanceof ArmadaContract) {
            $rit = (float) $val('rit_count');
            $hari = $contract->satuan() === 'per_hari' ? (float) ($val('hari_kerja') ?: 1) : ($rit > 0 ? 1.0 : 0.0);

            return [
                'gaji'       => $op ? round((float) $contract->gaji_supir_per_hari * $hari) : 0,
                'makan'      => $op ? round((float) $contract->uang_makan_per_hari * $hari) : 0,
                'uang_jalan' => $op ? round((float) $contract->uang_jalan_per_rit * $rit) : 0,
                'premi'      => round((float) $contract->premi_per_rit * $rit),
                'solar'      => 0,
            ];
        }

        // Satu log = satu hari kerja operator; premi mengikuti jam (0 bila jam belum diisi).
        $jam = (float) $val('jam_kerja');
        $hari = $val('jam_kerja') === null || $jam > 0 ? 1.0 : 0.0;

        return [
            'gaji'  => $op ? round((float) $contract->gaji_operator_per_hari * $hari) : 0,
            'makan' => $op ? round((float) $contract->uang_makan_per_hari * $hari) : 0,
            'premi' => round((float) $contract->premi_per_jam * $jam),
            'solar' => 0,
        ];
    }

    /**
     * Aksi baris "Biaya Operasional" — mengajukan / mengubah biaya log TANPA
     * mengedit log-nya. Dipakai juga untuk log yang sudah ditagih ke klien (form
     * Edit log terkunci) dan log lama yang dibuat sebelum menu Biaya Operasional ada.
     *
     * @param list<string> $components
     */
    public static function action(array $components): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make('biaya_operasional')
            ->label(fn (Model $record) => self::requestFor($record) ? 'Biaya Operasional' : 'Ajukan Biaya')
            ->icon(\Filament\Support\Icons\Heroicon::OutlinedBanknotes)
            ->color(fn (Model $record) => self::requestFor($record) ? 'gray' : 'warning')
            ->authorize(fn () => auth()->user()?->canCurrent(\App\Enums\Permission::OperationalManage) ?? false)
            // Log lama yang biayanya sudah dijurnal otomatis (BBK-RT / BBK-RL) tidak diajukan lagi.
            ->visible(fn (Model $record) => ! $record->journal_entry_id)
            ->modalHeading('Biaya yang harus dibayar keuangan')
            ->modalDescription(fn (Model $record) => self::processed($record)
                ? 'Biaya ini sudah diproses keuangan (' . OperationalCostRequest::STATUS[self::requestFor($record)->status] . '). Untuk mengubah, minta keuangan Batal Bayar di menu Biaya Operasional.'
                : 'Diajukan ke menu Biaya Operasional untuk dibayar keuangan. Terisi dari standar kontrak bila belum pernah diajukan.')
            ->fillForm(function (Model $record) {
                if (self::requestFor($record)) {
                    return self::fillFromRecord([], $record);
                }
                return collect(self::logDefaults($record))
                    ->mapWithKeys(fn ($v, $k) => ["biaya_{$k}" => $v > 0 ? (int) $v : null])->all();
            })
            ->schema([self::section($components)])
            ->modalSubmitAction(fn ($action, Model $record) => self::processed($record) ? false : $action)
            ->action(function (Model $record, array $data) {
                [, $amounts] = self::split($data);
                try {
                    app(OperationalCostRequestService::class)->syncFromLog($record, $amounts ?? [], auth()->user());
                } catch (\Illuminate\Validation\ValidationException $e) {
                    \Filament\Notifications\Notification::make()->danger()->title('Gagal menyimpan biaya')
                        ->body(collect($e->errors())->flatten()->implode(' '))->send();

                    return;
                }
                \Filament\Notifications\Notification::make()->success()
                    ->title(self::requestFor($record) ? 'Biaya diajukan ke keuangan' : 'Tidak ada biaya diajukan')->send();
            });
    }

    /**
     * Biaya default untuk log yang SUDAH ada: standar kontrak × pemakaian log,
     * ditimpa angka "biaya hari ini berbeda" yang dulu diisi di log (override_biaya).
     *
     * @return array<string, float>
     */
    public static function logDefaults(Model $log): array
    {
        $contract = $log instanceof RitLog ? $log->armadaContract : ($log instanceof RentalLog ? $log->rentalContract : null);
        if (! $contract) {
            return [];
        }
        $d = self::defaults($contract, $log->only(['rit_count', 'hari_kerja', 'jam_kerja']));

        if ($log->override_biaya) {
            $over = $log instanceof RitLog
                ? ['uang_jalan' => $log->uang_jalan_supir, 'makan' => $log->uang_makan_supir, 'premi' => $log->premi_supir]
                : ['makan' => $log->uang_makan_operator, 'premi' => $log->premi_operator];
            foreach ($over as $k => $v) {
                if ($v !== null) {
                    $d[$k] = round((float) $v);
                }
            }
        }

        return $d;
    }

    /** Untuk EditAction::mutateRecordDataUsing — isi field dari pengajuan yang ada. */
    public static function fillFromRecord(array $data, Model $record): array
    {
        $req = self::requestFor($record);
        foreach (array_keys(OperationalCostRequest::COMPONENTS) as $k) {
            $data["biaya_{$k}"] = $req && $req->{$k} > 0 ? number_format((float) $req->{$k}, 0, ',', '.') : null;
        }

        return $data;
    }

    /**
     * Pisahkan isian biaya_* dari data log. Null bila tidak ada isian biaya
     * (mis. field dikunci karena sudah diproses keuangan).
     *
     * @return array{0: array, 1: ?array<string, float>}
     */
    public static function split(array $data): array
    {
        $amounts = null;
        foreach (array_keys(OperationalCostRequest::COMPONENTS) as $k) {
            if (array_key_exists("biaya_{$k}", $data)) {
                $amounts[$k] = self::money($data["biaya_{$k}"]);
            }
            unset($data["biaya_{$k}"]);
        }
        unset($data['biaya_total']);

        return [$data, $amounts];
    }

    /** Simpan log baru + pengajuannya (CreateAction::using). */
    public static function createWith(array $data, $relationship): Model
    {
        [$data, $amounts] = self::split($data);

        return DB::transaction(function () use ($data, $amounts, $relationship) {
            $record = $relationship->create($data);
            if ($amounts !== null) {
                app(OperationalCostRequestService::class)->syncFromLog($record, $amounts, auth()->user());
            }

            return $record;
        });
    }

    /** Simpan perubahan log + pengajuannya (EditAction::using). */
    public static function updateWith(Model $record, array $data): Model
    {
        [$data, $amounts] = self::split($data);

        return DB::transaction(function () use ($record, $data, $amounts) {
            $record->update($data);
            $record->refresh();
            $current = $amounts ?? self::currentAmounts($record);
            app(OperationalCostRequestService::class)->syncFromLog($record, $current, auth()->user());

            return $record;
        });
    }

    private static function currentAmounts(Model $record): array
    {
        $req = self::requestFor($record);

        return collect(array_keys(OperationalCostRequest::COMPONENTS))
            ->mapWithKeys(fn ($k) => [$k => (float) ($req?->{$k} ?? 0)])->all();
    }

    public static function requestFor(?Model $record): ?OperationalCostRequest
    {
        if (! $record instanceof RitLog && ! $record instanceof RentalLog) {
            return null;
        }

        return OperationalCostRequest::withoutGlobalScopes()
            ->where('source_type', $record->getMorphClass())->where('source_id', $record->getKey())->first();
    }

    private static function processed(?Model $record): bool
    {
        $req = self::requestFor($record);

        return $req !== null && ! $req->isPending();
    }

    public static function money(mixed $v): float
    {
        return (float) (app(\App\Services\Import\AssetImportService::class)->money($v) ?? 0);
    }
}
