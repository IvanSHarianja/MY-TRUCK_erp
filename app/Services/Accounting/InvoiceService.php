<?php

namespace App\Services\Accounting;

use App\Mail\InvoiceIssued;
use App\Models\Account;
use App\Models\BusinessUnit;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Support\DocumentSequence;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class InvoiceService
{
    public function __construct(private JournalService $journalService) {}

    /**
     * Auto-generate nomor invoice per company per bulan.
     * Format: INV{YY}{MM}-{NNNN}, contoh: INV2606-0001
     */
    public function generateInvoiceNumber(Company $company, CarbonInterface $date): string
    {
        $prefix = sprintf('INV%02d%02d-', $date->format('y'), $date->format('m'));

        return DocumentSequence::next(
            Invoice::withoutGlobalScopes()->where('company_id', $company->id),
            'invoice_number',
            $prefix,
            4,
        );
    }

    /**
     * Default mapping business_unit code → kode akun pendapatan.
     */
    public function defaultRevenueAccountCode(?BusinessUnit $unit): string
    {
        return match (optional($unit)->code) {
            'RENT' => '441100',  // Pendapatan Sewa Alat Berat
            'ARMD' => '441200',  // Pendapatan Ritase Dump Truck
            'MATL' => '441300',  // Pendapatan Penjualan Material
            'BONG' => '441400',  // Pendapatan Borongan Pengurugan
            default => '441900', // Pendapatan Lain-lain
        };
    }

    /**
     * Resolve akun pendapatan (revenue) untuk invoice.
     * Jika user pilih manual → pakai itu. Jika tidak → fallback ke default per lini.
     * Kalau parent default sudah HEADER (karena di-split jadi sub-akun),
     * otomatis fallback ke first child postable.
     */
    public function resolveRevenueAccount(Invoice $invoice): Account
    {
        if ($invoice->revenue_account_id) {
            $acc = Account::withoutGlobalScopes()->find($invoice->revenue_account_id);
            if ($acc && $acc->isPostable()) return $acc;
        }

        // Sprint 2.5: role-based mapping BU → role revenue. Fallback ke code klasik.
        $role = match (optional($invoice->businessUnit)->code) {
            'RENT'  => \App\Enums\AccountRole::RevenueRent,
            'ARMD'  => \App\Enums\AccountRole::RevenueArmd,
            'MATL'  => \App\Enums\AccountRole::RevenueMatl,
            'BONG'  => \App\Enums\AccountRole::RevenueBong,
            default => \App\Enums\AccountRole::RevenueLain,
        };

        $code = $this->defaultRevenueAccountCode($invoice->businessUnit);

        $acc = Account::findByRoleOrCode($role, $code, $invoice->company_id);

        if (! $acc) {
            throw ValidationException::withMessages([
                'revenue_account_id' => "Akun pendapatan {$code} tidak ditemukan/postable di COA. "
                    . "Tambahkan sub-akun bila parent sudah jadi HEADER, atau pilih manual.",
            ]);
        }

        return $acc;
    }

    /**
     * Resolve akun piutang (receivable). Default: 111200 Piutang Usaha.
     * Fallback ke first child kalau parent sudah HEADER.
     */
    public function resolveReceivableAccount(Invoice $invoice): Account
    {
        if ($invoice->receivable_account_id) {
            $acc = Account::withoutGlobalScopes()->find($invoice->receivable_account_id);
            if ($acc && $acc->isPostable()) return $acc;
        }

        // Piutang per lini bisnis (audit 2026-11-28): invoice baru masuk ke akun
        // "Piutang Usaha — {lini}". Invoice lama tetap memakai akun yang tersimpan
        // di receivable_account_id (pembayaran & void-nya konsisten).
        if ($invoice->business_unit_id && ($perLini = $this->receivableAccountForUnit($invoice->company_id, (int) $invoice->business_unit_id))) {
            return $perLini;
        }

        // Sprint 2.5: role-based (role='receivable_usaha'). Fallback ke code 111200.
        $acc = Account::findByRoleOrCode(
            \App\Enums\AccountRole::ReceivableUsaha,
            '111200',
            $invoice->company_id,
        );

        if (! $acc) {
            throw ValidationException::withMessages([
                'receivable_account_id' => 'Akun Piutang Usaha tidak ditemukan/postable di COA. '
                    . 'Pastikan ada akun dengan role "receivable_usaha" atau kode 111200 yang postable.',
            ]);
        }

        return $acc;
    }

    /**
     * Akun "Piutang Usaha — {lini}" (kode 111200-{KODE LINI}), dibuat otomatis
     * saat pertama dibutuhkan. Menjadi sub-akun 111200 bila 111200 sudah akun
     * induk; selain itu dibuat sejajar supaya 111200 tetap bisa dijurnal.
     * null = PT tanpa akun Piutang Usaha standar (COA custom) → perilaku lama.
     */
    public function receivableAccountForUnit(int $companyId, int $businessUnitId): ?Account
    {
        $existing = Account::withoutGlobalScopes()->where('company_id', $companyId)
            ->where('business_unit_id', $businessUnitId)->where('role', \App\Enums\AccountRole::ReceivableUsaha->value)
            ->where('is_active', true)->postable()->orderBy('code')->first();
        if ($existing) {
            return $existing;
        }

        $bu = \App\Models\BusinessUnit::withoutGlobalScopes()->where('company_id', $companyId)->find($businessUnitId);
        $base = Account::withoutGlobalScopes()->where('company_id', $companyId)->where('code', '111200')->first();
        if (! $bu || ! $base || $base->category !== 'aset') {
            return null;
        }

        $code = '111200-' . strtoupper((string) $bu->code);
        if ($taken = Account::withoutGlobalScopes()->where('company_id', $companyId)->where('code', $code)->first()) {
            // Kode sudah ada (dibuat manual) — pakai bila memang akun piutang postable.
            if ($taken->category === 'aset' && $taken->isPostable()) {
                $taken->forceFill(['business_unit_id' => $bu->id, 'role' => \App\Enums\AccountRole::ReceivableUsaha->value])->save();

                return $taken;
            }

            return null;
        }

        // 111200 tetap akun postable (invoice tanpa lini & invoice lama memakainya);
        // bila 111200 sudah akun induk, akun per lini menjadi sub-akunnya.
        $parent = $base->isHeader() ? $base->code : $base->parent_code;

        return Account::create([
            'company_id'         => $companyId,
            'code'               => $code,
            'parent_code'        => $parent,
            'name'               => 'Piutang Usaha — ' . $bu->name,
            'category'           => 'aset',
            'sub_category'       => 'aset_lancar',
            'normal_balance'     => 'debit',
            'cash_flow_category' => 'operasi',
            'tax_type'           => 'non_pajak',
            'role'               => \App\Enums\AccountRole::ReceivableUsaha->value,
            'business_unit_id'   => $bu->id,
            'is_active'          => true,
        ]);
    }

    /**
     * Issue invoice (draft → terbit) dan auto-buat journal:
     *   Dr Piutang Usaha (amount)
     *   Cr Pendapatan Lini (amount)
     */
    /** true saat InvoiceService sendiri me-void jurnal tambahan invoice (bagian ARMD mobilisasi). */
    public static bool $voidingExtra = false;

    /**
     * Mobilisasi alat berat di invoice Kontrak Rental → pendapatan Armada (ARMD).
     * Satu invoice ke klien, tetapi bagian mobilisasi dijurnal terpisah dengan
     * lini bisnis ARMD supaya Laba Rugi per Lini benar (lini dibaca dari jurnal).
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\ArmadaMobilization>
     */
    private function rentalMobilizations(Invoice $invoice): \Illuminate\Support\Collection
    {
        if ($invoice->source_type !== 'rental_contract' || ! $invoice->exists) {
            return collect();
        }

        return \App\Models\ArmadaMobilization::withoutGlobalScopes()
            ->with('asset')
            ->where('invoice_id', $invoice->id)
            ->whereNotNull('rental_contract_id')
            ->orderBy('tanggal')
            ->get();
    }

    /** Void jurnal tambahan milik invoice (dipanggil saat invoice menjadi void). */
    public function voidExtraJournals(Invoice $invoice): void
    {
        $extras = JournalEntry::withoutGlobalScopes()
            ->where('company_id', $invoice->company_id)
            ->fromSource($invoice)
            ->where('status', 'posted')
            ->where('id', '!=', (int) $invoice->journal_entry_id)
            ->get();

        foreach ($extras as $journal) {
            self::$voidingExtra = true;
            try {
                $this->journalService->void($journal, 'Ikut void invoice ' . $invoice->invoice_number);
            } finally {
                self::$voidingExtra = false;
            }
        }
    }

    public function issue(Invoice $invoice): Invoice
    {
        if ((float) $invoice->amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Nominal invoice harus lebih dari 0.',
            ]);
        }

        $revenue = $this->resolveRevenueAccount($invoice);
        $receivable = $this->resolveReceivableAccount($invoice);

        $company = Company::findOrFail($invoice->company_id);
        $invDate = Carbon::parse($invoice->invoice_date);

        $this->journalService->assertPeriodOpen($company, $invDate->year, $invDate->month);

        // Resolve asset_id dari source untuk tag revenue line — untuk P&L per unit.
        // Rental contract: 1 kontrak = 1 aset → tag lurus.
        // Armada contract: 1 invoice bisa cover multi-aset (dari multi rit_logs).
        //   Untuk MVP, kita tag asset_id kalau semua rit dalam invoice pakai
        //   1 aset yang sama. Kalau campuran, NULL (revenue tidak ter-tag).
        //   Multi-line split per aset bisa jadi upgrade nanti.
        $revenueAssetId = $this->resolveRevenueAssetId($invoice);

        $mobs = $this->rentalMobilizations($invoice);
        $mobTotal = round((float) $mobs->sum('amount'), 2);
        $mainAmount = round((float) $invoice->amount - $mobTotal, 2);
        $armdRevenue = null;
        $armdUnit = null;
        if ($mobTotal > 0) {
            $armdRevenue = Account::findByRoleOrCode(\App\Enums\AccountRole::RevenueArmd, '441200', $company->id)
                ?? throw ValidationException::withMessages([
                    'revenue_account_id' => 'Akun Pendapatan Armada (peran "Pendapatan Ritase Dump Truck (ARMD)" / kode 441200) belum ada — '
                        . 'dibutuhkan untuk mobilisasi alat berat. Tambahkan di Daftar Akun.',
                ]);
            $armdUnit = \App\Models\BusinessUnit::withoutGlobalScopes()->where('company_id', $company->id)->where('code', 'ARMD')->first();
            if ($mainAmount < 0) {
                throw ValidationException::withMessages(['amount' => 'Nominal invoice lebih kecil dari total mobilisasi.']);
            }
        }

        return DB::transaction(function () use ($invoice, $revenue, $receivable, $company, $invDate, $revenueAssetId, $mobs, $mobTotal, $mainAmount, $armdRevenue, $armdUnit) {
            // BUG-15: Lock invoice row + re-check isDraft. Cegah 2 request issue()
            // bareng yang keduanya lolos check di luar tx → double jurnal.
            $lockedInvoice = Invoice::withoutGlobalScopes()
                ->where('id', $invoice->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedInvoice) {
                throw ValidationException::withMessages([
                    'invoice' => "Invoice tidak ditemukan (id: {$invoice->id}).",
                ]);
            }

            if (! $lockedInvoice->isDraft()) {
                throw ValidationException::withMessages([
                    'status' => "Hanya invoice DRAFT yang bisa diterbitkan (status sekarang: {$lockedInvoice->status}).",
                ]);
            }

            $invoice = $lockedInvoice; // Ganti reference ke locked version

            // Bagian ARMD (mobilisasi) — dibuat setelah nomor invoice final.
            $mobJournal = function (string $docNumber) use ($invoice, $company, $invDate, $receivable, $mobs, $mobTotal, $armdRevenue, $armdUnit, &$journal, $mainAmount) {
                if ($mobTotal <= 0) {
                    return null;
                }

                return $this->journalService->createEntryWithLines(
                    company:          $company,
                    date:             $invDate,
                    entryDataFactory: fn (string $entryNumber): array => [
                        'company_id'       => $invoice->company_id,
                        'entry_number'     => $entryNumber,
                        'entry_date'       => $invDate,
                        'document_number'  => $docNumber . '-MOB',
                        'document_type'    => 'invoice',
                        'business_unit_id' => optional($armdUnit)->id,
                        'description'      => 'Invoice ' . $docNumber . ' — mobilisasi alat berat (pendapatan Armada) — ' . optional($invoice->client)->name,
                        'period_year'      => $invDate->year,
                        'period_month'     => $invDate->month,
                        'status'           => 'posted',
                        'created_by'       => Auth::id() ?? $invoice->created_by,
                        'posted_by'        => Auth::id() ?? $invoice->created_by,
                        'posted_at'        => now(),
                        'total_amount'     => $mobTotal,
                        'source_type'      => $invoice->getMorphClass(),
                        'source_id'        => $invoice->id,
                    ],
                    linesFactory: fn (JournalEntry $entry): array => [
                        [
                            'account_id'  => $receivable->id,
                            'description' => 'Piutang mobilisasi dari ' . optional($invoice->client)->name,
                            'debit'       => $mobTotal,
                            'kredit'      => 0,
                        ],
                        ...$mobs->map(fn ($m) => [
                            'account_id'  => $armdRevenue->id,
                            'asset_id'    => $m->asset_id,
                            'description' => ($m->asset ? '[' . $m->asset->asset_code . '] ' : '')
                                . $m->jenisLabel() . ' ' . $m->alat_diangkut . ' (' . $m->tanggal->format('d/m') . ')',
                            'debit'       => 0,
                            'kredit'      => (float) $m->amount,
                        ])->all(),
                    ],
                );
            };

            if ($mainAmount <= 0 && $mobTotal > 0) {
                // Invoice hanya berisi mobilisasi → jurnal utamanya adalah bagian ARMD.
                $invoiceNumber = str_starts_with((string) $invoice->invoice_number, 'DRAFT-')
                    ? $this->assignUniqueInvoiceNumber($invoice, $company, $invDate)
                    : $invoice->invoice_number;
                $journal = $mobJournal($invoiceNumber);
                $journal->update(['document_number' => $invoiceNumber]);
                $invoice->update([
                    'invoice_number'        => $invoiceNumber,
                    'status'                => 'terbit',
                    'journal_entry_id'      => $journal->id,
                    'revenue_account_id'    => $armdRevenue->id,
                    'receivable_account_id' => $receivable->id,
                ]);
                $invoice->refresh();
                $this->sendInvoiceEmail($invoice);

                return $invoice;
            }

            // BUG-11: Refactor pakai createEntryWithLines yang sudah race-safe
            // (retry pada UniqueConstraintViolationException entry_number).
            $journal = $this->journalService->createEntryWithLines(
                company:          $company,
                date:             $invDate,
                entryDataFactory: fn (string $entryNumber): array => [
                    'company_id'       => $invoice->company_id,
                    'entry_number'     => $entryNumber,
                    'entry_date'       => $invDate,
                    'document_number'  => $invoice->invoice_number,
                    'document_type'    => 'invoice',
                    'business_unit_id' => $invoice->business_unit_id,
                    'description'      => 'Invoice ' . $invoice->invoice_number
                        . ' — ' . optional($invoice->client)->name
                        . ($invoice->description ? ' — ' . $invoice->description : ''),
                    'period_year'      => $invDate->year,
                    'period_month'     => $invDate->month,
                    'status'           => 'posted',
                    'created_by'       => Auth::id() ?? $invoice->created_by,
                    'posted_by'        => Auth::id() ?? $invoice->created_by,
                    'posted_at'        => now(),
                    'total_amount'     => $mainAmount,
                ],
                linesFactory:     fn (JournalEntry $entry): array => [
                    [
                        'account_id'  => $receivable->id,
                        'description' => 'Piutang dari ' . optional($invoice->client)->name,
                        'debit'       => $mainAmount,
                        'kredit'      => 0,
                    ],
                    [
                        'account_id'  => $revenue->id,
                        'asset_id'    => $revenueAssetId,
                        'description' => 'Pendapatan dari invoice ' . $invoice->invoice_number,
                        'debit'       => 0,
                        'kredit'      => $mainAmount,
                    ],
                ],
            );

            // BUG-12: Re-generate invoice_number kalau masih DRAFT-* placeholder,
            // dengan retry loop untuk race concurrent (2 draft di bulan sama
            // di-issue bareng → same next number → unique violation).
            $invoiceNumber = $invoice->invoice_number;
            if (str_starts_with((string) $invoiceNumber, 'DRAFT-')) {
                $invoiceNumber = $this->assignUniqueInvoiceNumber($invoice, $company, $invDate);
                $journal->update(['document_number' => $invoiceNumber]);
            }
            $mobJournal($invoiceNumber);

            $invoice->update([
                'invoice_number'        => $invoiceNumber,
                'status'                => 'terbit',
                'journal_entry_id'      => $journal->id,
                'revenue_account_id'    => $revenue->id,
                'receivable_account_id' => $receivable->id,
            ]);

            $invoice->refresh();

            // Kirim email ke client (opsional - graceful fail kalau SMTP belum dikonfigurasi)
            $this->sendInvoiceEmail($invoice);

            return $invoice;
        });
    }

    /**
     * Resolve asset_id untuk revenue line — dipakai tag P&L per unit.
     *
     * Aturan:
     *   - source_type='rental_contract' → RentalContract.asset_id (1:1)
     *   - source_type='armada_contract' → asset_id kalau semua rit_logs
     *     dalam invoice pakai 1 aset yang sama, kalau campuran → NULL
     *     (multi-line split per aset bisa jadi upgrade nanti)
     *   - source_type='material_sale', 'project_termin' → NULL (tidak related aset)
     *   - Manual invoice tanpa source → NULL
     */
    public function resolveRevenueAssetId(Invoice $invoice): ?int
    {
        if (! $invoice->source_type || ! $invoice->source_id) {
            return null;
        }

        if ($invoice->source_type === 'rental_contract') {
            // BUG-35: explicit company scope (defense-in-depth)
            $contract = \App\Models\RentalContract::withoutGlobalScopes()
                ->where('company_id', $invoice->company_id)
                ->find($invoice->source_id);
            return $contract?->asset_id;
        }

        if ($invoice->source_type === 'armada_contract') {
            // Cari distinct asset_id dari rit_logs yang sudah di-link ke invoice ini.
            // Kalau hanya 1 asset unique → tag itu. Kalau lebih → NULL (mixed).
            // BUG-35: explicit company scope
            $assetIds = \App\Models\RitLog::withoutGlobalScopes()
                ->where('company_id', $invoice->company_id)
                ->where('invoice_id', $invoice->id)
                ->distinct()
                ->pluck('asset_id')
                ->filter();

            // Ongkos gendong ikut menentukan: truk self loader-nya juga unit penghasil.
            $mobs = \App\Models\ArmadaMobilization::withoutGlobalScopes()
                ->where('company_id', $invoice->company_id)
                ->where('invoice_id', $invoice->id)
                ->get(['asset_id']);
            if ($mobs->contains(fn ($m) => $m->asset_id === null)) {
                return null;    // ada gendong tanpa unit → tidak bisa dipastikan satu unit
            }
            $assetIds = $assetIds->merge($mobs->pluck('asset_id'))->unique()->values()->all();

            return count($assetIds) === 1 ? (int) $assetIds[0] : null;
        }

        // material_sale, project_termin, atau manual → tidak related aset spesifik
        return null;
    }

    /**
     * Kirim email invoice ke client (tidak crash kalau SMTP gagal).
     */
    private function sendInvoiceEmail(Invoice $invoice): void
    {
        $clientEmail = optional($invoice->client)->email;
        if (! $clientEmail || ! filter_var($clientEmail, FILTER_VALIDATE_EMAIL)) {
            return;  // Skip kalau client tidak punya email
        }

        try {
            Mail::to($clientEmail)->send(new InvoiceIssued($invoice));
        } catch (\Throwable $e) {
            // Log error tapi jangan rollback invoice
            Log::warning('Gagal kirim email invoice ' . $invoice->invoice_number . ': ' . $e->getMessage());
        }
    }

    /**
     * BUG-12: Assign invoice_number dengan retry-on-collision.
     *
     * Race scenario: 2 draft invoice (dari 2 kontrak berbeda) di-issue bareng
     * di bulan sama → generateInvoiceNumber() dua-duanya dapat INVYYYYMM-NNNN
     * yang sama → unique constraint violation saat update.
     *
     * Fix: catch UniqueConstraintViolationException, regenerate nomor
     * (yang sekarang akan dapat +1 dari yang barusan commit).
     */
    private function assignUniqueInvoiceNumber(
        Invoice $invoice,
        Company $company,
        CarbonInterface $date,
        int $maxAttempts = 5,
    ): string {
        $lastException = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $number = $this->generateInvoiceNumber($company, $date);
                $invoice->update(['invoice_number' => $number]);
                return $number;
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                $lastException = $e;
                // Exponential backoff + jitter
                usleep(random_int(10_000 * (2 ** ($attempt - 1)), 10_000 * (2 ** $attempt) + 40_000));
            }
        }

        throw $lastException ?? new \RuntimeException(
            "Gagal generate invoice_number unik setelah {$maxAttempts} percobaan."
        );
    }

    /**
     * Void invoice: panggil JournalService::void untuk balik jurnal piutang.
     * Hanya bisa void invoice yang belum ada pembayaran (paid_amount = 0).
     */
    public function void(Invoice $invoice, ?string $reason = null): Invoice
    {
        if ($invoice->isVoid()) {
            throw ValidationException::withMessages([
                'status' => 'Invoice sudah void.',
            ]);
        }

        if ((float) $invoice->paid_amount > 0) {
            throw ValidationException::withMessages([
                'status' => 'Tidak bisa void invoice yang sudah ada pembayarannya. Batalkan pembayaran dulu.',
            ]);
        }

        return DB::transaction(function () use ($invoice, $reason) {
            if ($invoice->journalEntry && $invoice->journalEntry->isPosted()) {
                $this->journalService->void($invoice->journalEntry, $reason);
            }

            $invoice->update([
                'status'      => 'void',
                'voided_by'   => Auth::id(),
                'voided_at'   => now(),
                'void_reason' => $reason,
            ]);

            return $invoice->refresh();
        });
    }
}
