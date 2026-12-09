<?php

namespace App\Services\Migration;

use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetType;
use App\Models\BusinessUnit;
use App\Models\Client;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\LedgerImport;
use App\Models\User;
use App\Services\Accounting\JournalService;
use App\Support\AssetTypeCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Migrasi histori pembukuan Excel "LK EXPEDISI & ALBER" (PT Teravia) ke MY-TRUCK —
 * strategi full history (keputusan 2026-12-08).
 *
 * Tahap (semua aman diulang):
 *   1. syncCoa()      — COA PT disamakan dengan sheet COA (by kode) + peran akun + induk.
 *   2. syncMaster()   — klien dari kode bantu 113-xxx; unit dari akun aset tetap
 *                       (akun aset & akumulasi per unit, perolehan "tercatat").
 *   3. importJournal() — satu jurnal per transaksi (blok dipisah baris kosong),
 *                       lini dari akun, unit dari kode bantu BP / akun aset / nama unit
 *                       di keterangan. Semua jurnal ber-source satu LedgerImport →
 *                       rollback() menghapus satu batch sekaligus.
 *
 * plan() menjalankan semua pemeriksaan tanpa menulis apa pun (pratinjau).
 */
class LkMigrationService
{
    /** Tipe akun Excel → [kategori, sub-kategori, saldo normal, arus kas]. */
    public const TYPE_MAP = [
        'kas'                       => ['aset', 'aset_lancar', 'debit', 'operasi'],
        'bank'                      => ['aset', 'aset_lancar', 'debit', 'operasi'],
        'akun piutang'              => ['aset', 'aset_lancar', 'debit', 'operasi'],
        'persediaan'                => ['aset', 'aset_lancar', 'debit', 'operasi'],
        'aktiva lancar lainnya'     => ['aset', 'aset_lancar', 'debit', 'operasi'],
        'aktiva tetap'              => ['aset', 'aset_tetap', 'debit', 'investasi'],
        'akun akumulasi penyusutan' => ['aset', 'aset_tetap', 'kredit', 'investasi'],
        'akun hutang'               => ['kewajiban', 'kewajiban_lancar', 'kredit', 'operasi'],
        'hutang lancar lainnya'     => ['kewajiban', 'kewajiban_lancar', 'kredit', 'operasi'],
        'hutang jangka panjang'     => ['kewajiban', 'kewajiban_panjang', 'kredit', 'pendanaan'],
        'modal'                     => ['ekuitas', 'ekuitas', 'kredit', 'pendanaan'],
        'pendapatan'                => ['pendapatan', 'pendapatan_usaha', 'kredit', 'operasi'],
        'pendapatan lainnya'        => ['pendapatan', 'pendapatan_lain', 'kredit', 'operasi'],
        'hpp'                       => ['beban', 'beban_hpp', 'debit', 'operasi'],
        'biaya'                     => ['beban', 'beban_operasional', 'debit', 'operasi'],
        'biaya lainnya'             => ['beban', 'beban_lain', 'debit', 'operasi'],
    ];

    /**
     * Peran akun untuk template LK Teravia v1.2: kode → [peran, kata kunci nama].
     * Peran hanya diberikan bila nama akun mengandung kata kuncinya (pengaman bila
     * COA berubah lagi). Kas & bank diberi peran "cash" dari tipenya.
     */
    public const ROLE_MAP = [
        '113001' => [AccountRole::ReceivableUsaha, 'piutang usaha'],
        '113002' => [AccountRole::ReceivableKaryawan, 'piutang karyawan'],
        '114001' => [AccountRole::InventorySparepart, 'spart part'],
        '115005' => [AccountRole::PrepaidOperational, 'uang muka operasional'],
        '211002' => [AccountRole::PayableVendor, 'hutang usaha'],
        '211008' => [AccountRole::UangMukaProyek, 'uang muka kontrak'],
        '211010' => [AccountRole::PayableGaji, 'hutang gaji'],
        '212001' => [AccountRole::PayableBank, 'bpis'],
        '321000' => [AccountRole::EquityModal, 'modal'],
        '323000' => [AccountRole::EquityLabaDitahan, 'ditahan'],
        '324000' => [AccountRole::EquityLabaBerjalan, 'berjalan'],
        '325000' => [AccountRole::EquityPrive, 'prive'],
        '400001' => [AccountRole::RevenueMatl, 'material'],
        '400002' => [AccountRole::RevenueArmd, 'expedisi'],
        '400003' => [AccountRole::RevenueRent, 'alat berat'],
        '400004' => [AccountRole::RevenueBong, 'kontrak'],
        '500001' => [AccountRole::CogsMaterial, 'material'],
        '500006' => [AccountRole::CogsBbm, 'bbm'],
        '500007' => [AccountRole::CogsPremiUangJalan, 'supir'],
        '500008' => [AccountRole::CogsMaintenance, 'pemeliharaan'],
        '610001' => [AccountRole::OpexGaji, 'gaji'],
        '610005' => [AccountRole::OpexAdmin, 'administrasi'],
        '610006' => [AccountRole::OpexPerjalananDinas, 'perjalanan dinas'],
        '630002' => [AccountRole::OpexPenyusutan, 'penyusutan'],
        '700002' => [AccountRole::RevenueLain, 'pendapatan'],
        '800001' => [AccountRole::OpexBunga, 'bunga'],
    ];

    /** Lini bisnis dari kode akun (pendapatan, HPP, penyusutan). */
    public const BU_BY_ACCOUNT = [
        'MATL' => ['400001', '500001', '500002', '500003', '500004', '500005'],
        'ARMD' => ['400002', '500006', '500007', '500008', '500009', '500010', '630002'],
        'RENT' => ['400003', '500011', '500012', '500013', '500014', '500015', '500016', '500017', '630003'],
        'BONG' => ['400004', '500018', '500019', '500020', '500021', '500022', '500023', '500024', '500025',
            '500026', '500027', '500028', '500029', '500030'],
    ];

    /** Kode sementara di rencana impor untuk baris yang diparkir di Akun Penampung. */
    public const SUSPENSE = '@penampung';

    private const PLACEHOLDER_NAMES = ['nama kas', 'nama bank', 'bank', 'nama akun', 'pendapatan', 'hutang lainnya'];

    public function __construct(private JournalService $journals) {}

    // =====================================================================
    // Pratinjau
    // =====================================================================

    /**
     * @param array{coa: list<array>, lines: list<array>, hash: string} $data hasil LkLedgerReader::read()
     * @return array<string, mixed>
     */
    public function plan(Company $company, array $data, bool $skipUnclassified = false): array
    {
        $usedCodes = collect($data['lines'])->pluck('code')->filter()->unique()->flip();
        $coaByCode = collect($data['coa'])->keyBy('code');

        $coaPlan = $this->coaPlan($company, $data['coa'], $usedCodes);
        $entries = $this->entries($data['lines']);

        $errors = [];
        $warnings = [];
        $unclassified = [];
        $importable = [];
        $learned = $this->learnDescriptions($data['lines']);
        $projectNames = collect($data['lines'])->filter(fn ($l) => str_starts_with($l['kb'], '113-') && $l['kb_name'] !== '')
            ->map(fn ($l) => $this->projectKey($l['kb_name']))->unique()->flip()->all();
        $review = ['tebakan' => 0, 'penampung' => 0, 'penampung_total' => 0.0];

        foreach ($entries as $e) {
            $bad = array_filter($e['lines'], fn ($l) => $l['code'] === '');
            $unbalanced = abs($e['debit'] - $e['credit']) >= 0.01;
            foreach ($e['lines'] as $l) {
                if ($l['code'] !== '' && ! $coaByCode->has($l['code'])) {
                    $errors[] = "Baris {$l['row']}: kode akun {$l['code']} tidak ada di sheet COA.";
                }
            }
            if ($bad || $unbalanced) {
                if ($skipUnclassified) {
                    // Mode lama: transaksi bermasalah dilewati, diimpor ulang setelah Excel dibetulkan.
                    $unclassified[] = $e;
                    $warnings[] = "DILEWATI — Baris {$e['rows']}: " . ($bad ? count($bad) . ' baris tanpa kode akun' : 'transaksi tidak seimbang') . '.';

                    continue;
                }
                // Default: tebak akun dari baris serupa; yang tidak yakin → Akun Penampung.
                // Semua bertanda "Perlu Dicek COA" untuk dibetulkan Keuangan di MY-TRUCK.
                foreach ($e['lines'] as $i => $l) {
                    if ($l['code'] !== '') {
                        continue;
                    }
                    [$code, $note] = $this->suggestAccount($l, $learned, $projectNames, $coaByCode);
                    $e['lines'][$i]['code'] = $code ?? self::SUSPENSE;
                    $e['lines'][$i]['review'] = $code ? 'tebakan' : 'penampung';
                    $e['lines'][$i]['review_note'] = $note ?? 'Akun kosong di Excel' . ($l['name'] !== '' ? " (\"{$l['name']}\" tidak ada di COA)" : '') . ' — pilih akun yang benar.';
                    if ($code) {
                        $review['tebakan']++;
                    } else {
                        $review['penampung']++;
                        $review['penampung_total'] += $l['debit'] + $l['credit'];
                    }
                }
                if ($unbalanced) {
                    $diff = round($e['debit'] - $e['credit'], 2);
                    $e['lines'][] = [
                        'row' => $e['lines'][array_key_last($e['lines'])]['row'], 'date' => $e['date'], 'ref' => '', 'kb' => '', 'kb_name' => '',
                        'desc' => 'Selisih transaksi tidak seimbang di Excel', 'code' => self::SUSPENSE, 'name' => '',
                        'debit' => $diff < 0 ? -$diff : 0.0, 'credit' => $diff > 0 ? $diff : 0.0, 'issues' => [],
                        'review' => 'penampung',
                        'review_note' => 'Excel tidak seimbang (D ' . number_format($e['debit'], 0, ',', '.') . ' / K ' . number_format($e['credit'], 0, ',', '.') . ') — selisihnya diparkir di sini; pindahkan ke akun yang benar.',
                    ];
                    $e['debit'] = $e['credit'] = max($e['debit'], $e['credit']);
                    $review['penampung']++;
                    $review['penampung_total'] += abs($diff);
                    $warnings[] = "Baris {$e['rows']}: tidak seimbang, selisih Rp " . number_format(abs($diff), 0, ',', '.') . ' ke Akun Penampung.';
                }
            }
            if ($e['multi_date']) {
                $warnings[] = "Baris {$e['rows']}: beberapa tanggal dalam satu transaksi — dicatat di tanggal {$e['date']}.";
            }
            $importable[] = $e;
        }
        foreach ($data['lines'] as $l) {
            foreach ($l['issues'] as $issue) {
                $warnings[] = "Baris {$l['row']}: {$issue}.";
            }
        }

        $existing = LedgerImport::withoutGlobalScopes()->where('company_id', $company->id)->where('file_hash', $data['hash'])->first();
        if ($existing) {
            $errors[] = "File ini sudah diimpor (batch #{$existing->id}, {$existing->created_at->format('d/m/Y H:i')}). Batalkan batch itu dulu bila ingin mengimpor ulang.";
        }
        $other = LedgerImport::withoutGlobalScopes()->where('company_id', $company->id)->where('file_hash', '!=', $data['hash'])->get();
        foreach ($other as $o) {
            $errors[] = "Sudah ada batch impor lain (#{$o->id} — {$o->file_name}). Batalkan dulu supaya histori tidak tercatat dua kali.";
        }

        $sum = fn (array $es, string $k) => round(array_sum(array_column($es, $k)), 2);

        return [
            'coa'           => $coaPlan,
            'entries'       => $importable,
            'unclassified'  => $unclassified,
            'errors'        => $errors,
            'warnings'      => $warnings,
            'units'         => $this->unitPlan($company, $data),
            'clients'       => $this->clientPlan($company, $data['lines']),
            'summary'       => [
                'lines'               => count($data['lines']),
                'entries'             => count($entries),
                'importable_entries'  => count($importable),
                'importable_total'    => $sum($importable, 'debit'),
                'unclassified_entries' => count($unclassified),
                'unclassified_total'  => $sum($unclassified, 'debit'),
                'period_from'         => collect($importable)->min('date'),
                'period_to'           => collect($importable)->max('date'),
                'review_tebakan'      => $review['tebakan'],
                'review_penampung'    => $review['penampung'],
                'review_penampung_total' => round($review['penampung_total'], 2),
            ],
        ];
    }

    /**
     * Transaksi = blok baris berurutan (dipisah baris kosong). Blok tak seimbang
     * yang berurutan digabung sampai seimbang (transaksi yang terpotong baris
     * kosong). Baris bernominal 0 dibuang.
     *
     * @return list<array{rows:string, first_row:int, date:?string, multi_date:bool, debit:float, credit:float, lines:list<array>}>
     */
    public function entries(array $lines): array
    {
        $blocks = [];
        $cur = [];
        $prev = null;
        foreach ($lines as $l) {
            if ($prev !== null && $l['row'] !== $prev + 1 && $cur) {
                $blocks[] = $cur;
                $cur = [];
            }
            $cur[] = $l;
            $prev = $l['row'];
        }
        if ($cur) {
            $blocks[] = $cur;
        }

        $bal = fn (array $ls) => round(array_sum(array_column($ls, 'debit')) - array_sum(array_column($ls, 'credit')), 2);
        $merged = [];
        $i = 0;
        while ($i < count($blocks)) {
            $block = $blocks[$i];
            $j = $i;
            // Gabung dengan blok berikutnya (maks. 3) bila tidak seimbang dan gabungannya seimbang.
            if (abs($bal($block)) >= 0.01) {
                $acc = $block;
                for ($k = $i + 1; $k <= min($i + 3, count($blocks) - 1); $k++) {
                    $acc = array_merge($acc, $blocks[$k]);
                    if (abs($bal($acc)) < 0.01) {
                        $block = $acc;
                        $j = $k;
                        break;
                    }
                }
            }
            $merged[] = $block;
            $i = $j + 1;
        }

        $out = [];
        foreach ($merged as $block) {
            $ls = array_values(array_filter($block, fn ($l) => abs($l['debit']) >= 0.005 || abs($l['credit']) >= 0.005));
            if (! $ls) {
                continue;
            }
            $dates = array_values(array_unique(array_filter(array_column($ls, 'date'))));
            sort($dates);
            $out[] = [
                'rows'       => $ls[0]['row'] . (count($ls) > 1 ? '–' . end($ls)['row'] : ''),
                'first_row'  => $ls[0]['row'],
                'date'       => $dates[0] ?? null,
                'multi_date' => count($dates) > 1,
                'debit'      => round(array_sum(array_column($ls, 'debit')), 2),
                'credit'     => round(array_sum(array_column($ls, 'credit')), 2),
                'lines'      => $ls,
            ];
        }

        return $out;
    }

    // =====================================================================
    // 1. COA
    // =====================================================================

    /** @return array{create: list<array>, update: list<array>, skipped: list<string>, unknown_type: list<string>} */
    private function coaPlan(Company $company, array $coa, Collection $usedCodes): array
    {
        $existing = Account::withoutGlobalScopes()->where('company_id', $company->id)->get()->keyBy('code');
        $create = [];
        $update = [];
        $skipped = [];
        $unknownType = [];
        foreach ($this->coaRows($coa, $usedCodes) as $row) {
            if ($row === null) {
                continue;
            }
            if (! $row['map']) {
                $unknownType[] = "{$row['code']} {$row['name']} (tipe \"{$row['type']}\")";
                continue;
            }
            if ($row['skip']) {
                $skipped[] = "{$row['code']} {$row['name']}";
                continue;
            }
            $acc = $existing->get($row['code']);
            if (! $acc) {
                $create[] = $row;
            } elseif ($acc->name !== $row['name'] || $acc->category !== $row['map'][0] || $acc->parent_code !== $row['parent']) {
                $update[] = $row + ['old_name' => $acc->name];
            }
        }

        return compact('create', 'update', 'skipped') + ['unknown_type' => $unknownType];
    }

    /** @return list<array{code:string, name:string, type:string, map:?array, parent:?string, skip:bool}> */
    private function coaRows(array $coa, Collection $usedCodes): array
    {
        $codes = collect($coa)->pluck('code')->flip();
        $rows = [];
        foreach ($coa as $c) {
            $type = mb_strtolower(trim($c['type']));
            $map = self::TYPE_MAP[$type] ?? null;
            // Akun akumulasi yang tercatat bertipe "Aktiva Tetap" → kredit.
            if ($map && $map[1] === 'aset_tetap' && str_contains(mb_strtolower($c['name']), 'akum')) {
                $map = self::TYPE_MAP['akun akumulasi penyusutan'];
            }
            $parent = null;
            foreach ([substr($c['code'], 0, 3) . '000', substr($c['code'], 0, 2) . '0000', substr($c['code'], 0, 1) . '00000'] as $p) {
                if ($p !== $c['code'] && isset($codes[$p])) {
                    $parent = $p;
                    break;
                }
            }
            $placeholder = in_array(mb_strtolower(trim($c['name'])), self::PLACEHOLDER_NAMES, true) && ! isset($usedCodes[$c['code']]);
            $rows[] = ['code' => $c['code'], 'name' => mb_substr(trim($c['name']), 0, 255), 'type' => $c['type'], 'map' => $map, 'parent' => $parent, 'skip' => $placeholder];
        }

        return $rows;
    }

    /**
     * COA PT disamakan dengan sheet COA: akun baru dibuat, nama / kategori / induk
     * diperbarui (kategori akun yang sudah berjurnal tidak diubah), lalu peran.
     *
     * @return array{created:int, updated:int, roles:list<string>}
     */
    public function syncCoa(Company $company, array $coa, Collection $usedCodes): array
    {
        return DB::transaction(function () use ($company, $coa, $usedCodes) {
            $rows = array_values(array_filter($this->coaRows($coa, $usedCodes), fn ($r) => $r['map'] && ! $r['skip']));
            // Induk dulu (kode berakhiran nol lebih banyak), supaya validasi induk lolos.
            usort($rows, fn ($a, $b) => strlen(rtrim($a['code'], '0')) <=> strlen(rtrim($b['code'], '0')) ?: strcmp($a['code'], $b['code']));

            $created = 0;
            $updated = 0;
            foreach ($rows as $r) {
                [$cat, $sub, $normal, $cf] = $r['map'];
                $acc = Account::withoutGlobalScopes()->where('company_id', $company->id)->where('code', $r['code'])->first();
                $hasLines = $acc && DB::table('journal_entry_lines')->where('account_id', $acc->id)->exists();
                $data = ['name' => $r['name'], 'parent_code' => $r['parent'], 'is_active' => true];
                if (! $hasLines) {
                    $data += ['category' => $cat, 'sub_category' => $sub, 'normal_balance' => $normal, 'cash_flow_category' => $cf];
                }
                if ($acc) {
                    $acc->fill($data);
                    if ($acc->isDirty()) {
                        $acc->save();
                        $updated++;
                    }
                } else {
                    Account::create($data + ['company_id' => $company->id, 'code' => $r['code'], 'category' => $cat, 'sub_category' => $sub,
                        'normal_balance' => $normal, 'cash_flow_category' => $cf, 'tax_type' => 'non_pajak']);
                    $created++;
                }
            }

            return ['created' => $created, 'updated' => $updated, 'roles' => $this->applyRoles($company, $coa)];
        });
    }

    /** @return list<string> catatan peran yang tidak bisa diberikan */
    private function applyRoles(Company $company, array $coa): array
    {
        $types = collect($coa)->mapWithKeys(fn ($c) => [$c['code'] => mb_strtolower(trim($c['type']))]);
        $accounts = Account::withoutGlobalScopes()->where('company_id', $company->id)->get()->keyBy('code');
        $managed = collect(self::ROLE_MAP)->map(fn ($m) => $m[0]->value)->push(AccountRole::Cash->value)->unique()->all();
        $notes = [];

        // Peran yang dikelola template ini dibersihkan dulu, lalu diberikan ulang.
        Account::withoutGlobalScopes()->where('company_id', $company->id)->whereIn('role', $managed)->update(['role' => null]);

        foreach ($accounts as $code => $acc) {
            if (in_array($types[$code] ?? '', ['kas', 'bank'], true) && $acc->fresh()->isPostable()
                && ! in_array(mb_strtolower(trim($acc->name)), self::PLACEHOLDER_NAMES, true)) {
                DB::table('accounts')->where('id', $acc->id)->update(['role' => AccountRole::Cash->value]);
            }
        }
        foreach (self::ROLE_MAP as $code => [$role, $keyword]) {
            $acc = $accounts->get($code);
            if (! $acc) {
                $notes[] = "{$code} tidak ada — peran {$role->label()} tidak diberikan";
                continue;
            }
            if (! str_contains(mb_strtolower($acc->name), $keyword)) {
                $notes[] = "{$code} \"{$acc->name}\" tidak cocok dengan peran {$role->label()} — dilewati";
                continue;
            }
            DB::table('accounts')->where('id', $acc->id)->update(['role' => $role->value]);
        }

        return $notes;
    }

    // =====================================================================
    // 2. Master data
    // =====================================================================

    /** @return list<array{code:string, name:string, exists:bool}> */
    private function clientPlan(Company $company, array $lines): array
    {
        $existing = Client::withoutGlobalScopes()->where('company_id', $company->id)->pluck('code')->flip();

        return collect($lines)->filter(fn ($l) => str_starts_with($l['kb'], '113-') && $l['kb_name'] !== '')
            ->unique('kb')->sortBy('kb')
            ->map(fn ($l) => ['code' => $l['kb'], 'name' => $l['kb_name'], 'exists' => isset($existing[$l['kb']])])
            ->values()->all();
    }

    /**
     * Unit dari akun aset tetap yang punya transaksi: harga = saldo debet akun,
     * tanggal = transaksi pertama, akun akumulasi pasangannya, beban penyusutan
     * & umur dari jurnal penyusutan terakhir.
     *
     * @return list<array<string, mixed>>
     */
    public function unitPlan(Company $company, array $data): array
    {
        $coa = collect($data['coa'])->keyBy('code');
        $byAccount = collect($data['lines'])->filter(fn ($l) => $l['code'] !== '')->groupBy('code');
        $fixed = collect($data['coa'])->filter(fn ($c) => mb_strtolower(trim($c['type'])) === 'aktiva tetap'
            && ! str_contains(mb_strtolower($c['name']), 'akum') && $byAccount->has($c['code']));
        $akums = collect($data['coa'])->filter(fn ($c) => str_contains(mb_strtolower($c['name']), 'akum'));
        $existing = Asset::withoutGlobalScopes()->where('company_id', $company->id)->get();

        $units = [];
        foreach ($fixed as $c) {
            $ls = $byAccount->get($c['code']);
            $price = round($ls->sum('debit') - $ls->sum('credit'), 2);
            if ($price <= 0) {
                continue;
            }
            $tokens = $this->unitTokens($c['name']);
            // Pasangan akumulasi: nopol / model yang sama → nama sama ("Akum. Penyusutan <nama>")
            // → akun tepat sesudahnya.
            $next = str_pad((string) ((int) $c['code'] + 1), 6, '0', STR_PAD_LEFT);
            $norm = fn (string $s) => trim(preg_replace('/\s+/', ' ', mb_strtolower($s)));
            $unitKey = $norm($this->unitName($c['name']));
            $akum = ($tokens ? $akums->first(fn ($a) => array_intersect($tokens, $this->unitTokens($a['name'])) !== []) : null)
                ?? $akums->first(fn ($a) => $norm(preg_replace('/^akum\.?\s*penyusutan\s*/i', '', $a['name'])) === $unitKey)
                ?? $akums->first(fn ($a) => $a['code'] === $next);
            $type = $this->guessType($c['name']);
            $monthly = 0.0;
            $expenseCode = null;
            if ($akum && $byAccount->has($akum['code'])) {
                $deps = $byAccount->get($akum['code'])->where('credit', '>', 0)->sortBy('row');
                $last = $deps->last();
                $monthly = (float) ($last['credit'] ?? 0);
            }
            $expenseCode = $this->expenseAccountFor($type, $data['coa']);
            $plate = preg_match('/\b([A-Z]{1,2})\s?-?\s?(\d{1,4})\s?-?\s?([A-Z]{1,3})\b/', strtoupper($c['name']), $m) ? "{$m[1]} {$m[2]} {$m[3]}" : null;
            $match = $existing->first(fn (Asset $a) => (int) $a->account_id && ($acc = Account::withoutGlobalScopes()->find($a->account_id)) && $acc->code === $c['code']);

            $units[] = [
                'account_code'   => $c['code'],
                'name'           => $this->unitName($c['name']),
                'type'           => $type,
                'plate'          => $plate,
                'purchase_date'  => $ls->min('date'),
                'price'          => $price,
                'akumulasi_code' => $akum['code'] ?? null,
                'expense_code'   => $expenseCode,
                'life_months'    => $this->standardLife($monthly > 0 ? $price / $monthly : 96),
                'tokens'         => $tokens,
                'exists'         => (bool) $match,
            ];
        }

        return $units;
    }

    /**
     * Buat klien & unit yang belum ada.
     *
     * @return array{clients:int, assets:int}
     */
    public function syncMaster(Company $company, array $data): array
    {
        return DB::transaction(function () use ($company, $data) {
            $this->ensureAssetTypes($company, $this->unitPlan($company, $data));
            $clients = 0;
            foreach ($this->clientPlan($company, $data['lines']) as $c) {
                if (! $c['exists']) {
                    Client::create(['company_id' => $company->id, 'code' => mb_substr($c['code'], 0, 20), 'name' => mb_substr($c['name'], 0, 255), 'is_active' => true]);
                    $clients++;
                }
            }

            $accounts = Account::withoutGlobalScopes()->where('company_id', $company->id)->get()->keyBy('code');
            $assets = 0;
            $seq = [];
            foreach ($this->unitPlan($company, $data) as $u) {
                if ($u['exists']) {
                    continue;
                }
                $prefix = AssetTypeCatalog::prefix($company->id, $u['type']);
                $seq[$prefix] ??= (int) Asset::withoutGlobalScopes()->where('company_id', $company->id)->where('asset_code', 'like', "{$prefix}-%")->count();
                $code = sprintf('%s-%03d', $prefix, ++$seq[$prefix]);
                Asset::create([
                    'company_id'                      => $company->id,
                    'asset_code'                      => $code,
                    'name'                            => mb_substr($u['name'], 0, 255),
                    'type'                            => $u['type'],
                    'plate_number'                    => $u['plate'],
                    'purchase_date'                   => $u['purchase_date'],
                    'purchase_price'                  => (int) round($u['price']),
                    'salvage_value'                   => 0,
                    'useful_life_months'              => $u['life_months'],
                    'depreciation_method'             => 'straight_line',
                    'account_id'                      => $accounts->get($u['account_code'])?->id,
                    'akumulasi_account_id'            => $u['akumulasi_code'] ? $accounts->get($u['akumulasi_code'])?->id : null,
                    'depreciation_expense_account_id' => $u['expense_code'] ? $accounts->get($u['expense_code'])?->id : null,
                    // Pembelian sudah ada di histori jurnal → tanpa jurnal perolehan AST.
                    'perolehan'                       => 'tercatat',
                    'status'                          => 'aktif',
                    'notes'                           => "Dari migrasi LK (akun {$u['account_code']}).",
                ]);
                $assets++;
            }

            return compact('clients', 'assets');
        });
    }

    // =====================================================================
    // 3. Jurnal
    // =====================================================================

    /**
     * Impor jurnal hasil plan() sebagai satu batch. Wajib: tidak ada error.
     */
    public function importJournal(Company $company, User $user, array $plan, string $fileName, string $hash): LedgerImport
    {
        if ($plan['errors']) {
            throw ValidationException::withMessages(['file' => 'Masih ada ' . count($plan['errors']) . ' error — lihat pratinjau.']);
        }

        return DB::transaction(function () use ($company, $user, $plan, $fileName, $hash) {
            $accounts = Account::withoutGlobalScopes()->where('company_id', $company->id)->get()->keyBy('code');
            $usesSuspense = collect($plan['entries'])->flatMap(fn ($e) => $e['lines'])->contains('code', self::SUSPENSE);
            if ($usesSuspense) {
                $accounts->put(self::SUSPENSE, app(\App\Services\Accounting\CoaReviewService::class)->suspenseAccount($company->id));
            }
            $bus = BusinessUnit::withoutGlobalScopes()->where('company_id', $company->id)->pluck('id', 'code');
            $assets = Asset::withoutGlobalScopes()->where('company_id', $company->id)->get();
            $assetByAccount = [];
            foreach ($assets as $a) {
                foreach ([$a->account_id, $a->akumulasi_account_id] as $accId) {
                    if ($accId) {
                        $assetByAccount[$accId] = $a->id;
                    }
                }
            }
            $assetTokens = $assets->mapWithKeys(fn (Asset $a) => [$a->id => $this->unitTokens($a->name . ' ' . $a->plate_number)])->all();
            // Loop biasa: flatMap/array_merge menomori ulang key numerik ("400001") → peta rusak.
            $buOfCode = [];
            foreach (self::BU_BY_ACCOUNT as $bu => $codes) {
                foreach ($codes as $code) {
                    $buOfCode[$code] = $bu;
                }
            }

            $batch = LedgerImport::create([
                'company_id' => $company->id, 'file_name' => mb_substr($fileName, 0, 255), 'file_hash' => $hash,
                'period_from' => $plan['summary']['period_from'], 'period_to' => $plan['summary']['period_to'],
                'created_by' => $user->id,
            ]);

            $stats = ['entries' => 0, 'lines' => 0, 'total' => 0.0, 'asset_tagged' => 0, 'bu' => [], 'mixed_bu' => 0,
                'review_tebakan' => 0, 'review_penampung' => 0];
            foreach ($plan['entries'] as $e) {
                $date = Carbon::parse($e['date']);
                $this->journals->assertPeriodOpen($company, $date->year, $date->month);

                // Lini: akun P&L dengan nominal terbesar.
                $weight = [];
                foreach ($e['lines'] as $l) {
                    if ($bu = $buOfCode[$l['code']] ?? null) {
                        $weight[$bu] = ($weight[$bu] ?? 0) + abs($l['debit'] - $l['credit']);
                    }
                }
                arsort($weight);
                $buCode = array_key_first($weight) ?? 'UMUM';
                if (count($weight) > 1) {
                    $stats['mixed_bu']++;
                }
                $stats['bu'][$buCode] = ($stats['bu'][$buCode] ?? 0) + 1;

                $lines = [];
                foreach ($e['lines'] as $i => $l) {
                    $acc = $accounts->get($l['code']);
                    $assetId = $assetByAccount[$acc->id] ?? $this->assetFromText($l['kb_name'] ?: '', $assetTokens)
                        ?? (in_array($acc->category, ['pendapatan', 'beban'], true) ? $this->assetFromText($l['desc'], $assetTokens) : null);
                    if ($assetId) {
                        $stats['asset_tagged']++;
                    }
                    $prefix = $l['kb'] !== '' ? "[{$l['kb']} {$l['kb_name']}] " : '';
                    $lines[] = [
                        'account_id'  => $acc->id,
                        'asset_id'    => $assetId,
                        'description' => mb_substr($prefix . $l['desc'], 0, 255),
                        'debit'       => $l['debit'],
                        'kredit'      => $l['credit'],
                        'coa_review'  => $l['review'] ?? null,
                        'coa_review_note' => isset($l['review_note']) ? mb_substr("Baris Excel {$l['row']}: {$l['review_note']}", 0, 255) : null,
                    ];
                    if (isset($l['review'])) {
                        $stats['review_' . $l['review']]++;
                    }
                }

                $this->journals->createEntryWithLines(
                    company: $company,
                    date: $date,
                    entryDataFactory: fn (string $n): array => [
                        'company_id'       => $company->id,
                        'entry_number'     => $n,
                        'entry_date'       => $date,
                        'document_number'  => 'LK-' . $e['first_row'],
                        'document_type'    => 'manual',
                        'source_type'      => $batch->getMorphClass(),
                        'source_id'        => $batch->id,
                        'business_unit_id' => $bus[$buCode] ?? $bus['UMUM'] ?? null,
                        'description'      => mb_substr($e['lines'][0]['desc'] ?: 'Impor jurnal LK', 0, 500),
                        'period_year'      => $date->year,
                        'period_month'     => $date->month,
                        'status'           => 'posted',
                        'created_by'       => $user->id,
                        'posted_by'        => $user->id,
                        'posted_at'        => now(),
                        'total_amount'     => $e['debit'],
                    ],
                    linesFactory: fn (): array => $lines,
                );
                $stats['entries']++;
                $stats['lines'] += count($lines);
                $stats['total'] += $e['debit'];
            }

            $batch->update([
                'entries' => $stats['entries'], 'lines' => $stats['lines'], 'total' => round($stats['total'], 2),
                'summary' => $stats + ['skipped_unclassified' => count($plan['unclassified']),
                    'skipped_unclassified_total' => $plan['summary']['unclassified_total']],
            ]);

            return $batch->refresh();
        });
    }

    /** Hapus seluruh jurnal satu batch (periode harus terbuka). */
    public function rollback(LedgerImport $batch): int
    {
        return DB::transaction(function () use ($batch) {
            $company = Company::withoutGlobalScopes()->findOrFail($batch->company_id);
            $q = JournalEntry::withoutGlobalScopes()->where('company_id', $batch->company_id)
                ->where('source_type', $batch->getMorphClass())->where('source_id', $batch->id);
            foreach ((clone $q)->select('period_year', 'period_month')->distinct()->get() as $p) {
                $this->journals->assertPeriodOpen($company, (int) $p->period_year, (int) $p->period_month);
            }
            $ids = (clone $q)->pluck('id');
            // Jurnal pembalik dari void manual atas jurnal impor ikut dihapus.
            $reversals = JournalEntry::withoutGlobalScopes()->whereIn('reversed_by_id', $ids)->pluck('id')
                ->merge(JournalEntry::withoutGlobalScopes()->whereIn('id', JournalEntry::withoutGlobalScopes()->whereIn('id', $ids)->pluck('reversed_by_id')->filter())->pluck('id'));
            $all = $ids->merge($reversals)->unique();
            DB::table('journal_entry_lines')->whereIn('journal_entry_id', $all)->delete();
            DB::table('journal_entries')->whereIn('id', $all)->delete();
            $batch->delete();

            return $all->count();
        });
    }

    // =====================================================================
    // Bantuan
    // =====================================================================

    /** Penanda unit dari nama: nopol (KH-8626-TB) atau model (XG-60, HW-25, D-31PX, PC78, SV 512D). */
    /**
     * Pola keterangan → akun, dipelajari dari baris BERKODE di file yang sama.
     * Kunci: sisi (D/K) + n kata pertama keterangan (huruf saja) untuk n = 6, 4, 3.
     *
     * @return array<string, array<string, int>>
     */
    public function learnDescriptions(array $lines): array
    {
        $learned = [];
        foreach ($lines as $l) {
            if ($l['code'] === '' || ($l['debit'] == 0.0 && $l['credit'] == 0.0)) {
                continue;
            }
            foreach ([6, 4, 3] as $n) {
                $k = $this->descKey($l, $n);
                $learned[$k][$l['code']] = ($learned[$k][$l['code']] ?? 0) + 1;
            }
        }

        return $learned;
    }

    /**
     * Tebakan akun untuk baris tanpa kode. Hanya bila yakin: pola keterangan yang
     * sama muncul ≥ 2× dan ≥ 80% ke satu akun; atau sisi debet dengan kode bantu
     * proyek (113-xxx) → Piutang Usaha.
     *
     * @return array{0: ?string, 1: ?string} [kode, catatan]
     */
    public function suggestAccount(array $line, array $learned, array $projectNames, Collection $coaByCode): array
    {
        foreach ([6, 4, 3] as $n) {
            $counts = $learned[$this->descKey($line, $n)] ?? null;
            if (! $counts) {
                continue;
            }
            arsort($counts);
            $top = (string) array_key_first($counts);
            $total = array_sum($counts);
            if ($counts[$top] >= 2 && $counts[$top] / $total >= 0.8 && $coaByCode->has($top)) {
                $words = implode(' ', array_slice(explode(' ', explode('|', $this->descKey($line, $n), 2)[1]), 0, $n));

                return [$top, "Ditebak: {$counts[$top]} dari {$total} baris lain berketerangan \"{$words} …\" memakai {$top} {$coaByCode[$top]['name']}."];
            }
        }
        // Debet berkode bantu proyek (113-xxx / nama proyek yang dikenal), atau debet transaksi
        // "Pendapatan atas …" bernama proyek (proyek baru yang belum punya kode bantu) → piutang.
        $isProject = str_starts_with($line['kb'], '113-') || isset($projectNames[$this->projectKey($line['kb_name'])]);
        $isRevenue = str_starts_with(mb_strtolower($line['desc']), 'pendapatan');
        if ($line['debit'] > 0 && $line['kb_name'] !== '' && ($isProject || $isRevenue) && $coaByCode->has('113001')) {
            return ['113001', "Ditebak: debet bernama proyek \"{$line['kb_name']}\" → 113001 Piutang Usaha"
                . ($isProject ? '.' : ' (proyek belum punya kode bantu 113 di Excel).')];
        }

        return [null, null];
    }

    private function projectKey(string $name): string
    {
        return trim(preg_replace(['/^proyek\s+/', '/\s+/'], ['', ' '], mb_strtolower(trim($name))));
    }

    private function descKey(array $line, int $n): string
    {
        $d = mb_strtolower($line['desc']);
        $d = preg_replace('/mob\s*-?\s*demob/', 'mobdemob', $d);
        $words = array_values(array_filter(explode(' ', preg_replace('/[^a-z ]+/', ' ', $d)), fn ($w) => strlen($w) > 1));

        return ($line['debit'] > 0 ? 'D' : 'K') . '|' . implode(' ', array_slice($words, 0, $n));
    }

    /**
     * Umur ekonomis dibulatkan ke kelompok harta fiskal (4/8/16/20 tahun). Umur
     * "tersirat" (harga ÷ penyusutan terakhir) sering meleset karena Excel menyusutkan
     * harga awal saja, padahal biaya tambahan sudah dikapitalisasi ke akun aset.
     */
    public function standardLife(float $impliedMonths): int
    {
        $groups = [48, 96, 192, 240];
        usort($groups, fn ($a, $b) => abs($a - $impliedMonths) <=> abs($b - $impliedMonths));

        return $groups[0];
    }

    public function unitTokens(string $text): array
    {
        $t = strtoupper($text);
        $tokens = [];
        if (preg_match_all('/\b([A-Z]{1,2})\s?-?\s?(\d{1,4})\s?-?\s?([A-Z]{1,3})\b/', $t, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $tokens[] = $x[1] . $x[2] . $x[3];
            }
        }
        if (preg_match_all('/\b([A-Z]{1,3})\s?-?\s?(\d{2,3}[A-Z]{0,2})\b/', $t, $m2, PREG_SET_ORDER)) {
            foreach ($m2 as $x) {
                $tokens[] = $x[1] . $x[2];
            }
        }

        return array_values(array_unique(array_filter($tokens, fn ($x) => strlen($x) >= 4)));
    }

    /** Satu-satunya unit yang penandanya muncul di teks, atau null. */
    private function assetFromText(string $text, array $assetTokens): ?int
    {
        if ($text === '') {
            return null;
        }
        $tokens = $this->unitTokens($text);
        if (! $tokens) {
            return null;
        }
        $hits = array_keys(array_filter($assetTokens, fn ($ts) => array_intersect($tokens, $ts) !== []));

        return count($hits) === 1 ? $hits[0] : null;
    }

    private function guessType(string $name): string
    {
        $n = mb_strtolower($name);

        return match (true) {
            str_contains($n, 'excavator')                           => 'excavator',
            str_contains($n, 'dozer')                               => 'bulldozer',
            str_contains($n, 'loader') && ! str_contains($n, 'self') => 'wheel_loader',
            str_contains($n, 'roller') || str_contains($n, 'vibro') => $this->rollerType(),
            str_contains($n, 'truck') || str_contains($n, 'truk')  => 'dump_truck',
            str_contains($n, 'kantor')                              => 'peralatan_kantor',
            default                                                 => 'lainnya',
        };
    }

    /** Jenis "Vibro Roller" (kelompok Alat Berat) — dibuat bila belum ada. */
    private function rollerType(): string
    {
        return 'vibro_roller';
    }

    /** Pastikan jenis aset non-bawaan yang dipakai unit sudah ada di Master Data. */
    public function ensureAssetTypes(Company $company, array $units): void
    {
        foreach (array_unique(array_column($units, 'type')) as $type) {
            if ($type === 'vibro_roller' && ! AssetType::withoutGlobalScopes()->where('company_id', $company->id)->where('code', $type)->exists()) {
                AssetType::create(['company_id' => $company->id, 'code' => 'vibro_roller', 'name' => 'Vibro Roller', 'kelompok' => 'alat_berat',
                    'prefix' => 'VBR', 'keywords' => 'vibro, roller, compactor', 'default_life_months' => 96, 'sort' => 500]);
            }
        }
        AssetTypeCatalog::flush();
    }

    /** Akun beban penyusutan menurut jenis: kendaraan / alat berat / peralatan kantor. */
    private function expenseAccountFor(string $type, array $coa): ?string
    {
        $want = match ($type) {
            'dump_truck'       => 'kendaraan',
            'peralatan_kantor' => 'kantor',
            'lainnya'          => 'kantor',
            default            => 'alat berat',
        };

        return collect($coa)->first(fn ($c) => str_contains(mb_strtolower($c['name']), 'penyusutan')
            && str_contains(mb_strtolower($c['name']), $want) && mb_strtolower(trim($c['type'])) !== 'akun akumulasi penyusutan'
            && ! str_contains(mb_strtolower($c['name']), 'akum'))['code'] ?? null;
    }

    private function unitName(string $accountName): string
    {
        // Nama akun tanpa awalan "KENDARAAN" / "ALAT BERAT"; nopol & model tetap huruf besar.
        return trim(preg_replace('/^(KENDARAAN|ALAT BERAT)\s+/i', '', trim($accountName)));
    }
}
