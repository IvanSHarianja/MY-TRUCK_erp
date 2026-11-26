<?php

namespace App\Filament\Resources\Debts\Pages;

use App\Filament\Resources\Debts\DebtResource;
use App\Services\Accounting\DebtService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateDebt extends CreateRecord
{
    protected static string $resource = DebtResource::class;

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): Model
    {
        // Jadwal yang tidak diubah sama sekali = jadwal otomatis → simpan dengan
        // cara hitung bunga aslinya (persen / nominal), bukan "diisi per cicilan".
        if (empty($data['jadwal']) || $this->isUnchangedSchedule($data)) {
            unset($data['jadwal']);
        } else {
            $data['jadwal'] = array_values($data['jadwal']);
        }

        try {
            return app(DebtService::class)->create(Filament::getTenant(), auth()->user(), $data);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title('Gagal mencatat hutang')
                ->body(collect($e->errors())->flatten()->implode(' '))->send();
            $this->halt();
        }
    }

    private function isUnchangedSchedule(array $data): bool
    {
        $num = fn ($v) => (float) (app(\App\Services\Import\AssetImportService::class)->money($v) ?? 0);
        $tenor = (int) ($data['tenor_bulan'] ?? 0);
        if ($tenor < 1 || $tenor > 360 || empty($data['jatuh_tempo_pertama'])) {
            return false;
        }
        $auto = app(DebtService::class)->scheduleFromInput($num($data['pokok'] ?? 0), (string) ($data['bunga_mode'] ?? 'persen'),
            (float) ($data['bunga_pct'] ?? 0), $num($data['bunga_nominal'] ?? 0), $tenor,
            \Illuminate\Support\Carbon::parse($data['jatuh_tempo_pertama']),
            ! empty($data['pembulatan_angsuran']) ? (int) $data['pembulatan_angsuran'] : null,
            ! empty($data['pembulatan_bunga']) ? (int) $data['pembulatan_bunga'] : null);
        $rows = array_values($data['jadwal']);
        if (count($rows) !== count($auto)) {
            return false;
        }
        foreach ($auto as $i => $a) {
            $r = $rows[$i];
            if (\Illuminate\Support\Carbon::parse($r['due_date'] ?? null)->toDateString() !== $a['due_date']
                || abs($num($r['pokok'] ?? 0) - $a['pokok']) >= 1 || abs($num($r['bunga'] ?? 0) - $a['bunga']) >= 1) {
                return false;
            }
        }

        return true;
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Hutang & jadwal cicilan tersimpan';
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
