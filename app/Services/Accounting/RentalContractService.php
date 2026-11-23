<?php

namespace App\Services\Accounting;

use App\Models\BusinessUnit;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\RentalContract;
use App\Support\DocumentSequence;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RentalContractService
{
    public function __construct(private InvoiceService $invoiceService) {}

    /**
     * Auto-generate nomor kontrak per company per tahun.
     * Format: RN{YY}-{NNNN}, contoh: RN26-0001
     */
    public function generateContractNumber(Company $company, ?CarbonInterface $date = null): string
    {
        $date ??= Carbon::today();
        $prefix = sprintf('RN%02d-', $date->format('y'));

        return DocumentSequence::next(
            RentalContract::withoutGlobalScopes()->where('company_id', $company->id),
            'contract_number',
            $prefix,
            4,
        );
    }

    /**
     * Tagih semua jam yang belum ditagih → bikin Invoice + auto-issue.
     */
    public function tagih(RentalContract $contract, ?CarbonInterface $invoiceDate = null): Invoice
    {
        if (! $contract->isAktif()) {
            throw ValidationException::withMessages([
                'status' => "Hanya kontrak status AKTIF yang bisa ditagih (status sekarang: {$contract->status}).",
            ]);
        }

        $contract->load(['client', 'asset']);

        $invDate = $invoiceDate ? Carbon::parse($invoiceDate) : Carbon::today();
        $company = Company::findOrFail($contract->company_id);

        // BusinessUnit RENT
        $rentUnit = BusinessUnit::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('code', 'RENT')
            ->first();

        return DB::transaction(function () use (
            $contract, $invDate, $rentUnit
        ) {
            // BUG-05: Lock contract + query unbilledLogs di DALAM transaction.
            // Sebelumnya: 2 request tagih() bareng → keduanya baca unbilledLogs
            // sama → keduanya bikin invoice → billed_jam double increment.
            // Sekarang: lock contract row + re-query dengan lockForUpdate
            // → request kedua block sampai commit pertama selesai.
            $lockedContract = \App\Models\RentalContract::withoutGlobalScopes()
                ->where('id', $contract->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedContract || ! $lockedContract->isAktif()) {
                throw ValidationException::withMessages([
                    'status' => "Kontrak {$contract->contract_number} tidak bisa ditagih setelah cek concurrent.",
                ]);
            }

            // Re-query unbilled_logs dengan lock — cegah race dua request
            // baca log yang sama & bikin 2 invoice.
            $unbilledLogs = \App\Models\RentalLog::withoutGlobalScopes()
                ->where('rental_contract_id', $contract->id)
                ->whereNull('invoice_id')
                ->lockForUpdate()
                ->get();

            $totalUnbilledJam = round((float) $unbilledLogs->sum('jam_kerja'), 2);

            // Mobilisasi alat berat ikut invoice ini (pendapatannya ke ARMD — lihat InvoiceService::issue).
            $unbilledMobs = \App\Models\ArmadaMobilization::withoutGlobalScopes()
                ->where('rental_contract_id', $contract->id)
                ->whereNull('invoice_id')
                ->lockForUpdate()
                ->orderBy('tanggal')
                ->get();

            if ($totalUnbilledJam <= 0 && $unbilledMobs->isEmpty()) {
                throw ValidationException::withMessages([
                    'jam' => "Tidak ada jam kerja maupun mobilisasi alat yang belum ditagih di kontrak {$contract->contract_number}.",
                ]);
            }

            $contract = $lockedContract; // Ganti reference
            // Setiap log ditagih dengan tarif yang terkunci saat log diinput.
            $amount = round((float) $unbilledLogs->sum(fn ($l) => (float) $l->jam_kerja * $l->effectiveTarif($contract)), 2)
                + round((float) $unbilledMobs->sum('amount'), 2);
            $rincian = $unbilledLogs
                ->groupBy(fn ($l) => (string) $l->effectiveTarif($contract))
                ->sortBy(fn ($g, $tarif) => (float) $tarif)   // urut angka, bukan teks
                ->map(fn ($g, $tarif) => rtrim(rtrim(number_format((float) $g->sum('jam_kerja'), 2, ',', '.'), '0'), ',')
                    . ' jam @ Rp ' . number_format((float) $tarif, 0, ',', '.'))
                ->implode(' + ');

            $invoice = Invoice::create([
                'company_id'       => $contract->company_id,
                'invoice_number'   => 'DRAFT-' . now()->format('ymdHisu'),
                'invoice_date'     => $invDate,
                'due_date'         => \App\Models\Client::dueDateFor($contract->client_id, $invDate),
                'client_id'        => $contract->client_id,
                'business_unit_id' => optional($rentUnit)->id,
                'description'      => implode('; ', array_filter([
                    $rincian !== '' ? sprintf('Sewa %s — %s', optional($contract->asset)->asset_code . ' ' . optional($contract->asset)->name, $rincian) : null,
                    $unbilledMobs->isNotEmpty() ? 'Mobilisasi alat: ' . $unbilledMobs
                        ->map(fn ($m) => "{$m->jenisLabel()} {$m->alat_diangkut} ({$m->tanggal->format('d/m')}) Rp " . number_format((float) $m->amount, 0, ',', '.'))
                        ->implode(', ') : null,
                ])) . " ({$contract->contract_number})",
                'amount'           => $amount,
                'paid_amount'      => 0,
                'status'           => 'draft',
                'source_type'      => 'rental_contract',
                'source_id'        => $contract->id,
                'created_by'       => Auth::id() ?? $contract->created_by,
            ]);

            // GAP-09: link logs DULU sebelum issue (konsisten dengan ArmadaContractService).
            // Alasan sama: resolveRevenueAssetId perlu link logs untuk cari asset_id.
            $unbilledLogs->each(function ($log) use ($invoice) {
                $log->update(['invoice_id' => $invoice->id]);
            });
            $unbilledMobs->each(fn ($m) => $m->update(['invoice_id' => $invoice->id]));

            $invoice = $this->invoiceService->issue($invoice);

            // BUG-05: Atomic increment (bukan read-modify-write)
            if ($totalUnbilledJam > 0) {
                \App\Models\RentalContract::withoutGlobalScopes()
                    ->where('id', $contract->id)
                    ->increment('billed_jam', $totalUnbilledJam);
            }

            return $invoice;
        });
    }

    /**
     * Tutup kontrak (status: aktif → selesai).
     */
    public function selesai(RentalContract $contract, ?CarbonInterface $endDate = null): RentalContract
    {
        if (! $contract->isAktif()) {
            throw ValidationException::withMessages([
                'status' => 'Kontrak sudah tidak aktif.',
            ]);
        }

        if ($contract->unbilled_jam > 0) {
            throw ValidationException::withMessages([
                'jam' => "Masih ada {$contract->unbilled_jam} jam belum ditagih. Tagih dulu sebelum tutup kontrak.",
            ]);
        }
        if ($contract->hasUnbilledMobilization()) {
            throw ValidationException::withMessages([
                'jam' => 'Masih ada mobilisasi alat berat yang belum ditagih. Tagih dulu sebelum tutup kontrak.',
            ]);
        }

        $contract->update([
            'status'   => 'selesai',
            'ended_at' => $endDate ? Carbon::parse($endDate) : Carbon::today(),
        ]);

        return $contract->refresh();
    }
}
