<?php

namespace App\Services\Accounting;

use App\Enums\QuickTransactionType;
use App\Models\Account;
use App\Models\BusinessUnit;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Support\DocumentSequence;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Service untuk halaman "Transaksi & Beban Terpadu".
 *
 * Resolve mapping enum → akun fixed (via Account::findPostableByCode),
 * gabung dengan counterAccount yang user pilih, generate JournalEntry posted
 * dengan document_type='quick_tx' supaya bisa difilter di table.
 */
class QuickTransactionService
{
    public function __construct(
        protected JournalService $journalService,
    ) {
    }

    /**
     * Post quick transaction → return JournalEntry yang sudah posted.
     *
     * Validasi yang dilakukan:
     * - amount > 0
     * - counterAccount: milik tenant + postable + match allowed set per (type, method)
     * - businessUnit: milik tenant (jika dikirim)
     * - period: belum closed
     * - fixed account: ada & postable di COA tenant
     */
    public function post(
        Company $company,
        QuickTransactionType $type,
        Account $counterAccount,
        float $amount,
        ?CarbonInterface $date = null,
        ?int $businessUnitId = null,
        ?string $description = null,
        ?string $method = null,
        ?string $buktiTfPath = null,
        ?int $assetId = null,
        ?int $employeeId = null,
        ?CarbonInterface $dueDate = null,
        ?array $allocations = null,
        ?string $maintenanceType = null,
        ?int $vendorId = null,
        float $adminFee = 0,
        ?int $paidEmployeeId = null,
        float $potongKasbon = 0,
        ?Account $account = null,
    ): JournalEntry {
        // Jenis dari COA PT (pilihan "akun:{id}", masukan 2026-12-02): akun beban /
        // pendapatan apa pun di Daftar Akun. Perilaku mengikuti jenis induknya
        // (Beban Administrasi / Pendapatan Lain); akun HPP wajib lini operasional & boleh per unit.
        if ($account !== null) {
            $this->assertCoaAccount($company, $account);
            $type = $account->category === 'pendapatan' ? QuickTransactionType::PendapatanLain : QuickTransactionType::BebanKantor;
        }
        $label = $account ? $account->name : $type->label();
        $allowsAsset = $account ? $account->sub_category === 'beban_hpp' : $type->allowsAsset();
        $isHpp = $account ? $account->sub_category === 'beban_hpp' : $type->isBebanHpp();

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Nominal harus lebih dari 0.',
            ]);
        }

        $txDate = $date ? Carbon::parse($date) : Carbon::today();
        $this->journalService->assertPeriodOpen($company, $txDate->year, $txDate->month);

        // === Tenant scope validation: counterAccount ===
        if ($counterAccount->company_id !== $company->id) {
            throw ValidationException::withMessages([
                'counter_account_id' => 'Akun tidak valid untuk tenant ini.',
            ]);
        }
        if (!$counterAccount->isPostable()) {
            throw ValidationException::withMessages([
                'counter_account_id' => "Akun [{$counterAccount->code}] {$counterAccount->name} adalah HEADER. Pilih sub-akun spesifik.",
            ]);
        }

        // === Allowed-set validation: counterAccount harus match opsi yang valid untuk (type, method) ===
        // Cegah malicious payload (e.g. user kirim akun 1-101 untuk BebanPenyusutan)
        $resolvedMethod = $method ?: $this->inferMethodFromAccount($type, $counterAccount);
        if (!in_array($resolvedMethod, $type->allowedMethods(), true)) {
            throw ValidationException::withMessages([
                'method' => "Metode '{$resolvedMethod}' tidak diizinkan untuk transaksi {$label}.",
            ]);
        }

        $allowedAccountIds = $this->counterAccountOptions($company, $type, $resolvedMethod)
            ->pluck('id')
            ->all();

        if (!in_array($counterAccount->id, $allowedAccountIds, true)) {
            throw ValidationException::withMessages([
                'counter_account_id' => "Akun [{$counterAccount->code}] {$counterAccount->name} tidak valid sebagai akun lawan untuk transaksi {$label}. "
                    . 'Pilih dari daftar yang tersedia.',
            ]);
        }

        // === Tenant scope validation: businessUnit ===
        $businessUnit = null;
        if ($businessUnitId) {
            $businessUnit = BusinessUnit::query()
                ->where('company_id', $company->id)
                ->find($businessUnitId);

            if (!$businessUnit) {
                throw ValidationException::withMessages([
                    'business_unit_id' => 'Lini bisnis tidak valid untuk tenant ini.',
                ]);
            }
        } else {
            $businessUnit = BusinessUnit::query()
                ->where('company_id', $company->id)
                ->where('code', 'UMUM')
                ->first();
        }

        // === Bayar gaji / uang jalan ke karyawan + potong kasbon (masukan 2026-11-26) ===
        $potong = round(max(0, $potongKasbon));
        $paidEmployee = null;
        $potongLine = null;
        if ($potong > 0) {
            if (! in_array($type, [QuickTransactionType::BebanGaji, QuickTransactionType::BebanUangJalan], true)
                || ! in_array($resolvedMethod, ['kas', 'bank'], true)) {
                throw ValidationException::withMessages(['potong_kasbon' =>
                    'Potong kasbon hanya untuk pembayaran Gaji / Uang Jalan secara tunai atau transfer.']);
            }
            $paidEmployee = $paidEmployeeId
                ? \App\Models\Employee::withoutGlobalScopes()->where('company_id', $company->id)->find($paidEmployeeId)
                : null;
            $potongLine = app(EmployeeAdvanceService::class)->creditLine($company->id, $paidEmployee?->id, $potong, $amount);
        }

        // === Belum dibayar ke karyawan → wajib pilih karyawan ===
        $employee = null;
        if ($resolvedMethod === 'karyawan') {
            $employee = $employeeId
                ? \App\Models\Employee::withoutGlobalScopes()->where('company_id', $company->id)->find($employeeId)
                : null;
            if (! $employee) {
                throw ValidationException::withMessages([
                    'employee_id' => 'Pilih karyawan yang belum dibayar / yang menalangi biaya ini.',
                ]);
            }
            if ($dueDate && Carbon::parse($dueDate)->lt($txDate)) {
                throw ValidationException::withMessages(['due_date' => 'Tanggal rencana bayar tidak boleh sebelum tanggal transaksi.']);
            }
        }

        // === Unit (aset) untuk Laba Rugi per Unit & Biaya Standar vs Aktual ===
        $asset = null;
        if ($assetId) {
            if (! $allowsAsset) {
                throw ValidationException::withMessages([
                    'asset_id' => "Transaksi {$label} tidak dicatat per unit.",
                ]);
            }
            $asset = \App\Models\Asset::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->find($assetId);
            if (! $asset) {
                throw ValidationException::withMessages([
                    'asset_id' => 'Unit tidak valid untuk tenant ini.',
                ]);
            }
        }

        // === Beban HPP wajib dialokasikan ke lini bisnis operasional (bukan UMUM) ===
        // Alasan: HPP masuk ke Laba Kotor per lini bisnis. Kalau di-tag UMUM,
        // Income Statement Matrix per lini jadi kelihatan lebih untung dari kenyataan.
        if ($isHpp && $businessUnit && $businessUnit->code === 'UMUM') {
            throw ValidationException::withMessages([
                'business_unit_id' => "{$label} adalah HPP dan harus dialokasikan "
                    . 'ke lini bisnis operasional (RENT / ARMD / MATL / BONG), bukan UMUM.',
            ]);
        }

        // === Guard: counterAccount TIDAK BOLEH sama dengan fixedAccount ===
        //
        // Kenapa: jurnal Dr X / Cr X (akun sama di kedua sisi) balanced secara
        // matematika tapi net effect = 0. Tidak ada perubahan saldo di GL.
        // User yang salah pilih (mis. dropdown "Akun Kas / Bank" pilih akun
        // modal) → jurnal terpost tapi tidak berpengaruh apa-apa.
        //
        // Fixed account di-resolve di bawah, tapi kita cek pre-emptively:
        // kalau fixedRole == role counter, artinya user memilih akun dengan
        // role yang sama dengan role fixed → potensial conflict.

        // === Resolve fixed account: role first, fallback code (Sprint 2.5) ===
        // Tenant pakai kode custom → set role di master COA, sistem otomatis pakai
        // akun tsb. Tenant pakai kode standar → tetap jalan via fallback code.
        $fixedRole = $type->fixedRole();
        $fixedCode = $type->fixedAccountCode();
        $fixedAccount = $account ?? Account::findByRoleOrCode($fixedRole, $fixedCode, $company->id);

        if (!$fixedAccount) {
            throw ValidationException::withMessages([
                'type' => sprintf(
                    'Akun untuk %s tidak ditemukan. Sistem mencari akun dengan role "%s" (%s) '
                    . 'ATAU akun dengan kode "%s". Buka menu Daftar Akun (COA), tambah akun baru '
                    . 'atau set role di akun existing.',
                    $type->label(),
                    $fixedRole->value,
                    $fixedRole->label(),
                    $fixedCode,
                ),
            ]);
        }

        // === Guard: hutang yang tercatat di menu Hutang & Cicilan dibayar dari sana ===
        // Satu pintu (keputusan 2026-11-18): kalau dibayar dari sini, cicilannya
        // tetap "belum lunas" di menu Hutang dan bisa terbayar dua kali.
        if ($account === null && $type === QuickTransactionType::BayarUtang
            && \App\Models\Debt::withoutGlobalScopes()->where('company_id', $company->id)
                ->where('payable_account_id', $fixedAccount->id)->where('status', 'aktif')->exists()) {
            throw ValidationException::withMessages([
                'type' => "Ada hutang vendor yang masih berjalan di menu Hutang & Cicilan untuk akun [{$fixedAccount->code}] {$fixedAccount->name}. "
                    . 'Bayar lewat menu Hutang & Cicilan → Jadwal & Bayar, supaya cicilannya tercatat lunas. '
                    . 'Hutang lama yang belum ada di sana: catat dulu lewat Catat Hutang (kosongkan "Dana Diterima di").',
            ]);
        }

        // === Guard: counterAccount tidak boleh sama dengan fixedAccount ===
        // Jurnal Dr X / Cr X (akun sama di kedua sisi) balanced tapi net = 0.
        // Ini gejala user salah pilih di dropdown counter (mis. pilih akun modal
        // untuk field "Akun Kas / Bank"). Reject dengan pesan jelas.
        if ($counterAccount->id === $fixedAccount->id) {
            throw ValidationException::withMessages([
                'counter_account_id' => sprintf(
                    'Akun lawan (%s) tidak boleh sama dengan akun sistem (%s) untuk %s. '
                    . 'Pilih akun kas/bank yang berbeda — biasanya akun dengan role "Kas & Bank Utama". '
                    . 'Kalau kedua sisi ke akun yang sama, jurnal tidak akan berdampak apa-apa.',
                    "[{$counterAccount->code}] {$counterAccount->name}",
                    "[{$fixedAccount->code}] {$fixedAccount->name}",
                    $label,
                ),
            ]);
        }

        // === Build Dr/Cr berdasarkan fixedSide ===
        [$drAccountId, $crAccountId] = match ($type->fixedSide()) {
            'debit' => [$fixedAccount->id, $counterAccount->id],
            'kredit' => [$counterAccount->id, $fixedAccount->id],
        };

        $desc = $description !== null && trim($description) !== ''
            ? trim($description)
            : $label;
        // Sama dengan jurnal maintenance: "[DT-001] ..." supaya terbaca di Buku Besar.
        $lineDesc = $asset ? '[' . $asset->asset_code . '] ' . $desc : $desc;

        // Satu nota untuk beberapa unit: baris beban per unit, total = nominal.
        $allocLines = $this->allocationLines($company, $label, $allowsAsset, $allocations, $amount, $desc);

        // Biaya admin transfer bank (masukan 2026-11-26): dijurnal ke Beban Administrasi,
        // kas yang keluar = nominal + biaya admin (kas masuk = nominal − biaya admin).
        $fee = round(max(0, $adminFee), 2);
        $feeAccount = null;
        $kasDiKredit = $type->fixedSide() === 'debit';
        if ($fee > 0) {
            if (! in_array($resolvedMethod, ['kas', 'bank'], true)) {
                throw ValidationException::withMessages(['admin_fee' => 'Biaya admin transfer hanya untuk pembayaran tunai / transfer bank.']);
            }
            if (! $kasDiKredit && $fee >= $amount) {
                throw ValidationException::withMessages(['admin_fee' => 'Biaya admin harus lebih kecil dari nominal yang diterima.']);
            }
            $feeAccount = Account::findByRoleOrCode(\App\Enums\AccountRole::OpexAdmin, '552500', $company->id)
                ?? throw ValidationException::withMessages(['admin_fee' => 'Akun Beban Administrasi (552500) belum ada di Daftar Akun.']);
        }

        // Race-safe: createEntryWithLines retry pada unique constraint violation
        // bila entry_number bentrok dengan request concurrent.
        return \Illuminate\Support\Facades\DB::transaction(function () use (
            $company, $type, $label, $account, $txDate, $businessUnit, $desc, $amount, $buktiTfPath, $drAccountId, $crAccountId,
            $asset, $lineDesc, $allocLines, $employee, $counterAccount, $dueDate,
            $maintenanceType, $vendorId, $fee, $feeAccount, $kasDiKredit, $potong, $potongLine, $paidEmployee,
        ) {
        $journal = $this->journalService->createEntryWithLines(
            company: $company,
            date: $txDate,
            entryDataFactory: fn(string $entryNumber): array => [
                'company_id' => $company->id,
                'entry_number' => $entryNumber,
                'entry_date' => $txDate,
                'document_number' => $this->generateDocumentNumber($company, $type, $txDate),
                'document_type' => 'quick_tx',
                'business_unit_id' => optional($businessUnit)->id,
                'description' => $desc,
                'period_year' => $txDate->year,
                'period_month' => $txDate->month,
                'status' => 'posted',
                'created_by' => Auth::id(),
                'posted_by' => Auth::id(),
                'posted_at' => now(),
                'total_amount' => $amount + ($kasDiKredit ? $fee : 0),
                'bukti_tf_path' => $buktiTfPath,
            ],
            linesFactory: fn(JournalEntry $entry): array => array_values(array_filter([
                ...($allocLines !== null
                    ? array_map(fn ($l) => $l + ['account_id' => $drAccountId, 'kredit' => 0], $allocLines)
                    : [[
                        'account_id' => $drAccountId,
                        // Hanya sisi beban yang ditandai unit (kas bukan biaya unit).
                        'asset_id' => $asset?->id,
                        'description' => $lineDesc,
                        // Kas masuk (pendapatan / setoran): kas yang diterima = nominal − biaya admin.
                        'debit' => $kasDiKredit ? $amount : $amount - $fee,
                        'kredit' => 0,
                    ]]),
                $fee > 0 ? [
                    'account_id' => $feeAccount->id,
                    'description' => 'Biaya admin transfer bank',
                    'debit' => $fee,
                    'kredit' => 0,
                ] : null,
                $potongLine,
                // Kas keluar = nominal + biaya admin − potongan kasbon (baris kas hilang bila 0).
                ($kasDiKredit ? $amount + $fee - $potong : $amount) > 0 ? [
                    'account_id' => $crAccountId,
                    'description' => $employee ? "{$desc} — belum dibayar ke {$employee->name}"
                        : ($paidEmployee ? "{$desc} — dibayar ke {$paidEmployee->name}" : $desc),
                    'debit' => 0,
                    'kredit' => $kasDiKredit ? $amount + $fee - $potong : $amount,
                ] : null,
            ])),
        );

        // Beban pemeliharaan per unit → tercatat juga di riwayat pemeliharaan unit
        // (masukan 2026-11-26). Tanpa jurnal kedua: log menunjuk jurnal transaksi ini.
        if ($potongLine) {
            app(EmployeeAdvanceService::class)->recordDeduction($journal, $paidEmployee->id, $potong, $journal, "Potong dari {$label} — {$desc}");
        }

        if ($account === null && $type === QuickTransactionType::BebanSparepart) {
            $this->recordMaintenanceHistory($company, $journal, $txDate, $desc, $asset, $allocLines, $maintenanceType, $vendorId, $buktiTfPath);
        }

        if ($employee) {
            // Muncul di Hutang & Cicilan (jenis Karyawan) dan dibayar dari sana.
            app(DebtService::class)->create($company, \App\Models\User::findOrFail(Auth::id() ?? $journal->created_by), [
                'jenis'               => 'karyawan',
                'kreditur'            => $employee->name,
                'employee_id'         => $employee->id,
                'payable_account_id'  => $counterAccount->id,
                'pokok'               => $amount,
                'tenor_bulan'         => 1,
                'tanggal_mulai'       => $txDate,
                'jatuh_tempo_pertama' => $dueDate ? Carbon::parse($dueDate) : $txDate,
                'source_type'         => $journal->getMorphClass(),
                'source_id'           => $journal->id,
                'notes'               => "{$desc} ({$journal->document_number})",
            ]);
        }

        return $journal;
        });
    }

    /**
     * Satu baris riwayat pemeliharaan per unit yang ditandai di transaksi.
     *
     * @param list<array{asset_id:int, description:string, debit:float}>|null $allocLines
     */
    private function recordMaintenanceHistory(Company $company, JournalEntry $journal, CarbonInterface $date, string $desc,
        ?\App\Models\Asset $asset, ?array $allocLines, ?string $maintenanceType, ?int $vendorId, ?string $buktiTfPath): void
    {
        $units = $allocLines !== null
            ? array_map(fn ($l) => ['asset_id' => $l['asset_id'], 'cost' => $l['debit'], 'desc' => preg_replace('/^\[[^\]]+\]\s*/', '', $l['description'])], $allocLines)
            : ($asset ? [['asset_id' => $asset->id, 'cost' => (float) $journal->lines->firstWhere('asset_id', $asset->id)?->debit, 'desc' => $desc]] : []);
        if ($units === []) {
            return;
        }

        $type = \App\Enums\MaintenanceType::tryFrom((string) $maintenanceType) ?? \App\Enums\MaintenanceType::GantiSparepart;
        $vendor = $vendorId ? \App\Models\Vendor::withoutGlobalScopes()->where('company_id', $company->id)->find($vendorId) : null;

        foreach ($units as $u) {
            \App\Models\AssetMaintenanceLog::create([
                'company_id'       => $company->id,
                'asset_id'         => $u['asset_id'],
                'maintenance_date' => Carbon::parse($date)->toDateString(),
                'type'             => $type->value,
                'description'      => mb_substr($u['desc'], 0, 500),
                'vendor_id'        => $vendor?->id,
                'cost'             => round((float) $u['cost']),
                'journal_entry_id' => $journal->id,
                'bukti_tf_path'    => $buktiTfPath,
                'notes'            => "Dari Transaksi & Beban {$journal->document_number} — ubah / void lewat menu Transaksi & Beban.",
                'created_by'       => Auth::id() ?? $journal->created_by,
            ]);
        }
    }

    /**
     * Rincian per unit untuk satu nota (mis. 1 invoice sparepart untuk beberapa
     * armada). Null bila tidak dipakai.
     *
     * @param  array<int, array{asset_id:mixed, amount:mixed, note?:?string}>|null  $allocations
     * @return list<array{asset_id:int, description:string, debit:float}>|null
     */
    private function allocationLines(Company $company, string $label, bool $allowsAsset, ?array $allocations, float $amount, string $desc): ?array
    {
        $rows = collect($allocations ?? [])->filter(fn ($r) => ! empty($r['asset_id']) || (float) ($r['amount'] ?? 0) > 0)->values();
        if ($rows->isEmpty()) {
            return null;
        }
        if (! $allowsAsset) {
            throw ValidationException::withMessages(['allocations' => "Transaksi {$label} tidak dibagi per unit."]);
        }

        $assets = \App\Models\Asset::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereIn('id', $rows->pluck('asset_id')->filter()->all())->get()->keyBy('id');

        $lines = $rows->map(function ($r, $i) use ($assets, $desc) {
            $n = $i + 1;
            $asset = $assets->get((int) ($r['asset_id'] ?? 0));
            if (! $asset) {
                throw ValidationException::withMessages(['allocations' => "Baris {$n}: pilih unit."]);
            }
            $amt = round((float) ($r['amount'] ?? 0), 2);
            if ($amt <= 0) {
                throw ValidationException::withMessages(['allocations' => "Baris {$n}: nominal harus lebih dari 0."]);
            }
            $note = trim((string) ($r['note'] ?? ''));

            return [
                'asset_id'    => $asset->id,
                'description' => '[' . $asset->asset_code . '] ' . ($note !== '' ? $note : $desc),
                'debit'       => $amt,
            ];
        })->all();

        $total = array_sum(array_column($lines, 'debit'));
        if (abs($total - $amount) >= 0.01) {
            throw ValidationException::withMessages(['allocations' => sprintf(
                'Total rincian per unit (Rp %s) harus sama dengan nominal (Rp %s).',
                number_format($total, 0, ',', '.'), number_format($amount, 0, ',', '.'),
            )]);
        }

        return $lines;
    }

    /** Prefix pilihan jenis dari COA PT: "akun:{id}". */
    public const ACCOUNT_PREFIX = 'akun:';

    /**
     * Isi dropdown Jenis Transaksi (masukan 2026-12-02): jenis bawaan + SEMUA akun
     * beban & pendapatan lain di COA PT ini, dikelompokkan. Akun yang sudah dipakai
     * jenis bawaan tidak diulang; akun induk / nonaktif / penyusutan tidak tampil.
     * Akun baru di Daftar Akun langsung muncul tanpa ubah kode.
     *
     * @return array<string, array<string, string>> grup → [value => label]
     */
    public function typeOptions(Company $company): array
    {
        // Jenis bawaan hanya tampil bila akunnya ada di COA PT ini (COA hasil import tanpa
        // peran akun, mis. PT Teravia, dulu menampilkan 14 jenis yang selalu gagal disimpan).
        $groups = ['Jenis bawaan' => []];
        foreach (QuickTransactionType::cases() as $case) {
            if (Account::findByRoleOrCode($case->fixedRole(), $case->fixedAccountCode(), $company->id)) {
                $groups['Jenis bawaan'][$case->value] = $case->label();
            }
        }

        $labels = [
            'beban_hpp'         => 'Beban Pokok / HPP (dari COA)',
            'beban_operasional' => 'Beban Operasional & Administrasi (dari COA)',
            'beban_lain'        => 'Beban Lain-lain (dari COA)',
            'beban_pajak'       => 'Beban Pajak (dari COA)',
            'pendapatan_usaha'  => 'Pendapatan Usaha diterima tunai (dari COA)',
            'pendapatan_lain'   => 'Pendapatan Lain-lain (dari COA)',
        ];
        foreach ($this->coaAccounts($company) as $acc) {
            $group = $labels[$acc->sub_category] ?? ($acc->category === 'pendapatan' ? $labels['pendapatan_lain'] : $labels['beban_operasional']);
            $groups[$group][self::ACCOUNT_PREFIX . $acc->id] = "[{$acc->code}] {$acc->name}";
        }

        return array_filter($groups);
    }

    /**
     * Pilihan dropdown → [jenis induk, akun COA|null]. Null bila tidak valid.
     *
     * @return array{0: QuickTransactionType, 1: ?Account}|null
     */
    public function resolveType(Company $company, ?string $value): ?array
    {
        $value = (string) $value;
        if (str_starts_with($value, self::ACCOUNT_PREFIX)) {
            $acc = $this->coaAccounts($company)->firstWhere('id', (int) substr($value, strlen(self::ACCOUNT_PREFIX)));

            return $acc ? [$acc->category === 'pendapatan' ? QuickTransactionType::PendapatanLain : QuickTransactionType::BebanKantor, $acc] : null;
        }
        $type = QuickTransactionType::tryFrom($value);

        return $type ? [$type, null] : null;
    }

    /** Akun beban/pendapatan COA yang tampil sebagai jenis transaksi tersendiri. */
    public function coaAccounts(Company $company): \Illuminate\Support\Collection
    {
        return (function () use ($company) {
            $builtin = collect(QuickTransactionType::cases())
                ->map(fn ($t) => Account::findByRoleOrCode($t->fixedRole(), $t->fixedAccountCode(), $company->id)?->id)
                ->filter()->all();

            return Account::withoutGlobalScopes()->where('company_id', $company->id)
                ->whereIn('category', ['beban', 'pendapatan'])
                ->where('is_active', true)
                ->postable()
                ->whereNotIn('id', $builtin ?: [0])
                // Penyusutan hanya lewat jenis bawaan (jurnal non-kas ke akumulasi).
                ->where(fn ($q) => $q->whereNull('role')->orWhere('role', '!=', \App\Enums\AccountRole::OpexPenyusutan->value))
                ->orderBy('code')
                ->get();
        })();
    }

    private function assertCoaAccount(Company $company, Account $account): void
    {
        if (! $this->coaAccounts($company)->contains('id', $account->id)) {
            throw ValidationException::withMessages([
                'type' => "Akun [{$account->code}] {$account->name} tidak bisa dipakai di Transaksi & Beban "
                    . '(bukan akun beban/pendapatan aktif PT ini, akun induk, atau sudah punya jenis bawaan).',
            ]);
        }
    }

    /**
     * Generate document_number deterministic: {PREFIX}{YY}{MM}-{NNNN}
     * Contoh: BBK2606-0001, BKM2606-0042, JM2606-0007
     *
     * Counter per (company, prefix, year-month) — atomic via withoutGlobalScopes scan.
     */
    public function generateDocumentNumber(Company $company, QuickTransactionType $type, CarbonInterface $date): string
    {
        $prefix = sprintf('%s%02d%02d-', $type->documentPrefix(), $date->format('y'), $date->format('m'));

        return DocumentSequence::next(
            JournalEntry::withoutGlobalScopes()->where('company_id', $company->id),
            'document_number',
            $prefix,
            4,
        );
    }

    /**
     * Resolve akun-akun valid untuk counterAccount picker, sesuai metode yang dipilih.
     *
     * - kas/bank → akun aset lancar dengan cash_flow_category='operasi' (postable)
     * - utang    → akun kewajiban_lancar (postable) — biasanya 221100 Utang Usaha Vendor
     * - nonkas   → akun akumulasi penyusutan (untuk penyusutan)
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Account>
     */
    public function counterAccountOptions(
        Company $company,
        QuickTransactionType $type,
        string $method,
    ) {
        $query = Account::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->postable();

        if ($type->isPenyusutan()) {
            // Akumulasi penyusutan: 112105/112115/112125 (sesuai seed COA)
            $codes = array_keys(QuickTransactionType::akumulasiPenyusutanOptions());
            return $query->whereIn('code', $codes)->orderBy('code')->get();
        }

        return match ($method) {
            'kas', 'bank' => $query
                ->orderBy('code')
                ->get(),

            'utang' => $query
                ->where('category', 'kewajiban')
                ->where('sub_category', 'kewajiban_lancar')
                ->where('code', 'like', '2211%')
                ->orderBy('code')
                ->get(),

            // Utang ke karyawan: kewajiban lancar (Utang Gaji / Utang Lain-lain).
            'karyawan' => $query
                ->where('category', 'kewajiban')
                ->where('sub_category', 'kewajiban_lancar')
                ->orderBy('code')
                ->get(),

            default => $query->whereRaw('1=0')->get(),
        };
    }

    /**
     * Fallback: infer method dari struktur counterAccount kalau form tidak kirim method.
     * Dipakai untuk defensive validation.
     */
    protected function inferMethodFromAccount(QuickTransactionType $type, Account $counter): string
    {
        if ($type->isPenyusutan())
            return 'nonkas';
        if ($counter->category === 'kewajiban')
            return 'utang';
        return 'kas'; // default — toh 'kas' dan 'bank' sama-sama mengambil aset lancar operasi
    }
}
