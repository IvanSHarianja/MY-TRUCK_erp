<?php

namespace App\Services\Accounting;

use App\Models\Account;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Buku Besar (General Ledger): per akun — saldo awal, setiap baris jurnal
 * dalam periode DARI–SAMPAI, dan saldo berjalan.
 *
 * Aturan sama dengan Neraca Saldo (TrialBalanceService) supaya saldo akhir
 * per akun cocok dengan Neraca Saldo:
 *   - hanya jurnal status `posted` (draft & void tidak dihitung)
 *   - jurnal `pembalik` tidak dihitung (efek void = 0)
 *   - saldo dinyatakan sesuai SALDO NORMAL akun (debit: D−K, kredit: K−D)
 * Periode memakai TANGGAL jurnal (entry_date).
 *
 * Total per akun selalu dihitung lewat agregat (murah). Rincian baris hanya
 * dimuat bila jumlahnya ≤ $lineLimit — selebihnya layar menampilkan ringkasan
 * per akun dan user diminta mempersempit filter atau mengunduh Excel.
 */
class GeneralLedgerService
{
    /** Batas baris rincian di layar. Excel/PDF memakai batasnya sendiri. */
    public const SCREEN_LINE_LIMIT = 1500;

    /**
     * @param  int|null  $accountId  null = semua akun yang punya saldo/mutasi;
     *                               akun induk = gabungan semua sub-akunnya.
     * @return array{
     *   accounts: list<array{id: int, code: string, name: string, normal_balance: string,
     *     opening: float, debit: float, kredit: float, closing: float, lines: list<array<string, mixed>>}>,
     *   line_count: int,
     *   totals: array{debit: float, kredit: float},
     *   truncated: bool,
     * }
     */
    public function build(int $companyId, Carbon $dari, Carbon $sampai, ?int $accountId = null, ?int $lineLimit = null): array
    {
        $empty = ['accounts' => [], 'line_count' => 0, 'totals' => ['debit' => 0.0, 'kredit' => 0.0], 'truncated' => false];

        $accounts = $this->accountsInScope($companyId, $accountId);
        if ($accounts->isEmpty()) {
            return $empty;
        }

        $ids   = $accounts->pluck('id')->all();
        $from  = $dari->toDateString();
        $until = $sampai->copy()->addDay()->toDateString();   // batas atas eksklusif (kolom date di SQLite bisa berjam)

        $opening = $this->baseQuery($companyId, $ids)
            ->where('je.entry_date', '<', $from)
            ->groupBy('jl.account_id')
            ->selectRaw('jl.account_id, SUM(jl.debit) - SUM(jl.kredit) AS net')
            ->pluck('net', 'account_id');

        $movement = $this->baseQuery($companyId, $ids)
            ->where('je.entry_date', '>=', $from)
            ->where('je.entry_date', '<', $until)
            ->groupBy('jl.account_id')
            ->selectRaw('jl.account_id, SUM(jl.debit) AS debit, SUM(jl.kredit) AS kredit, COUNT(*) AS n')
            ->get()
            ->keyBy('account_id');

        $lineCount = (int) $movement->sum('n');
        $truncated = $lineLimit !== null && $lineCount > $lineLimit;

        $lines = $truncated ? collect() : $this->baseQuery($companyId, $ids)
            ->where('je.entry_date', '>=', $from)
            ->where('je.entry_date', '<', $until)
            ->orderBy('je.entry_date')
            ->orderBy('je.entry_number')
            ->orderBy('jl.id')
            ->get([
                'jl.account_id', 'jl.debit', 'jl.kredit', 'jl.description as line_description',
                'je.id as entry_id', 'je.entry_date', 'je.entry_number', 'je.document_number',
                'je.description as entry_description',
            ])
            ->groupBy('account_id');

        $result = [];
        $grandDebit = 0.0;
        $grandKredit = 0.0;

        foreach ($accounts as $acc) {
            $sign  = $acc->normal_balance === 'kredit' ? -1 : 1;
            $open  = round($sign * (float) ($opening[$acc->id] ?? 0), 2);
            $mv    = $movement->get($acc->id);
            $debit = round((float) ($mv->debit ?? 0), 2);
            $kred  = round((float) ($mv->kredit ?? 0), 2);

            // "Semua akun": akun tanpa saldo awal & tanpa mutasi tidak ditampilkan.
            if ($accountId === null && $mv === null && abs($open) < 0.005) {
                continue;
            }

            $running = $open;
            $rows = [];
            foreach ($lines->get($acc->id, []) as $l) {
                $d = (float) $l->debit;
                $k = (float) $l->kredit;
                $running = round($running + $sign * ($d - $k), 2);

                $rows[] = [
                    'entry_id'        => (int) $l->entry_id,
                    'date'            => Carbon::parse($l->entry_date)->toDateString(),
                    'entry_number'    => $l->entry_number,
                    'document_number' => $l->document_number,
                    'description'     => $l->line_description ?: $l->entry_description,
                    'debit'           => $d,
                    'kredit'          => $k,
                    'balance'         => $running,
                ];
            }

            $grandDebit  += $debit;
            $grandKredit += $kred;

            $result[] = [
                'id'             => (int) $acc->id,
                'code'           => $acc->code,
                'name'           => $acc->name,
                'normal_balance' => $acc->normal_balance,
                'parent_code'    => $acc->parent_code,
                'opening'        => $open,
                'debit'          => $debit,
                'kredit'         => $kred,
                'closing'        => round($open + $sign * ($debit - $kred), 2),
                'lines'          => $rows,
            ];
        }

        return [
            'accounts'   => $result,
            'tree'       => $this->tree($companyId, $result, $opening, $movement),
            'line_count' => $lineCount,
            'totals'     => ['debit' => round($grandDebit, 2), 'kredit' => round($grandKredit, 2)],
            'truncated'  => $truncated,
        ];
    }

    /**
     * Ringkasan BERTINGKAT (masukan 2026-11-28): akun induk tampil sebagai judul
     * kelompok dengan total gabungan seluruh sub-akunnya, lalu sub-akun di bawahnya
     * (menjorok sesuai kedalaman). Akun induk yang punya jurnal langsung (data
     * lama) tampil juga sebagai baris akun di dalam kelompoknya sendiri.
     *
     * Total kelompok = Σ (debit − kredit) sub-akun, dinyatakan menurut saldo normal
     * akun induk (mis. Aset Tetap dikurangi Akumulasi Penyusutan).
     *
     * @param  list<array<string, mixed>>  $result
     * @return list<array{type: string, depth: int, id: ?int, code: string, name: string,
     *   opening: float, debit: float, kredit: float, closing: float, children: int}>
     */
    private function tree(int $companyId, array $result, Collection $opening, Collection $movement): array
    {
        if ($result === []) {
            return [];
        }

        $all    = Account::withoutGlobalScopes()->where('company_id', $companyId)->get(['id', 'code', 'name', 'parent_code', 'normal_balance'])->keyBy('code');
        $inData = collect($result)->keyBy('code');

        // Mutasi mentah (D − K) per akun ber-data, lalu dijumlahkan ke semua leluhurnya.
        $agg = [];        // code → [open, debit, kredit, n]
        $childrenOf = []; // parent code → [child codes]
        foreach ($result as $row) {
            $raw = [
                (float) ($opening[$row['id']] ?? 0),
                (float) ($movement->get($row['id'])->debit ?? 0),
                (float) ($movement->get($row['id'])->kredit ?? 0),
            ];
            $code = $row['code'];
            $seen = [];
            while (($parent = $all->get($code)?->parent_code) && $all->has($parent) && ! isset($seen[$parent])) {
                $seen[$parent] = true;
                $childrenOf[$parent][$code] = true;
                $agg[$parent] ??= [0.0, 0.0, 0.0, 0];
                $agg[$parent][0] += $raw[0];
                $agg[$parent][1] += $raw[1];
                $agg[$parent][2] += $raw[2];
                $agg[$parent][3]++;
                $code = $parent;
            }
        }

        $nodes = array_unique(array_merge(array_keys($agg), $inData->keys()->all()));
        $roots = array_values(array_filter($nodes, function ($code) use ($all, $agg) {
            $parent = $all->get($code)?->parent_code;

            return ! $parent || ! isset($agg[$parent]);
        }));
        sort($roots, SORT_STRING);

        $rows = [];
        $walk = function (string $code, int $depth) use (&$walk, &$rows, $all, $agg, $inData, $childrenOf) {
            $acc = $all->get($code);
            if (isset($agg[$code])) {
                $sign = ($acc?->normal_balance === 'kredit') ? -1 : 1;
                // Jurnal langsung di akun induk (data lama) ikut di total kelompok.
                $self = $inData->get($code);
                // Akun induk tanpa jurnal langsung tidak ditampilkan sebagai baris sendiri.
                if ($self && abs($self['opening']) < 0.005 && abs($self['debit']) < 0.005 && abs($self['kredit']) < 0.005) {
                    $self = null;
                }
                [$o, $d, $k, $n] = $agg[$code];
                if ($self) {
                    $selfSign = $self['normal_balance'] === 'kredit' ? -1 : 1;
                    $o += $selfSign * $self['opening'];
                    $d += $self['debit'];
                    $k += $self['kredit'];
                }
                $rows[] = [
                    'type' => 'group', 'depth' => $depth, 'id' => $acc?->id, 'code' => $code, 'name' => (string) $acc?->name,
                    'opening' => round($sign * $o, 2), 'debit' => round($d, 2), 'kredit' => round($k, 2),
                    'closing' => round($sign * ($o + $d - $k), 2), 'children' => $n,
                ];
                if ($self) {
                    $rows[] = ['type' => 'account', 'depth' => $depth + 1, 'children' => 0] + array_intersect_key($self, array_flip(['id', 'code', 'name', 'opening', 'debit', 'kredit', 'closing']));
                }
                $kids = array_keys($childrenOf[$code] ?? []);
                sort($kids, SORT_STRING);
                foreach ($kids as $kid) {
                    $walk($kid, $depth + 1);
                }

                return;
            }
            if ($self = $inData->get($code)) {
                $rows[] = ['type' => 'account', 'depth' => $depth, 'children' => 0] + array_intersect_key($self, array_flip(['id', 'code', 'name', 'opening', 'debit', 'kredit', 'closing']));
            }
        };
        foreach ($roots as $root) {
            $walk($root, 0);
        }

        return $rows;
    }

    /**
     * Pilihan akun untuk filter: "[kode] nama", akun induk ditandai.
     *
     * @return array<int, string>
     */
    public function accountOptions(int $companyId): array
    {
        $accounts = Account::withoutGlobalScopes()->where('company_id', $companyId)->orderBy('code')->get(['id', 'code', 'name', 'parent_code']);
        $parents  = $accounts->pluck('parent_code')->filter()->flip();

        return $accounts->mapWithKeys(fn ($a) => [
            $a->id => "[{$a->code}] {$a->name}" . (isset($parents[$a->code]) ? ' — semua sub-akun' : ''),
        ])->all();
    }

    /**
     * Satu akun transaksi, gabungan sub-akun dari akun induk, atau semua akun
     * PT. Akun induk ikut dihitung karena data lama bisa punya jurnal langsung.
     */
    private function accountsInScope(int $companyId, ?int $accountId): Collection
    {
        $q = Account::withoutGlobalScopes()->where('company_id', $companyId);

        if ($accountId !== null) {
            $acc = (clone $q)->find($accountId);
            if (! $acc) {
                return collect();
            }
            $q->whereIn('id', Account::descendantIds($acc->code, $companyId, includeSelf: true));
        }

        return $q->orderBy('code')->get(['id', 'code', 'name', 'normal_balance', 'parent_code']);
    }

    private function baseQuery(int $companyId, array $accountIds): Builder
    {
        return DB::table('journal_entry_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $companyId)
            ->where('je.status', 'posted')
            ->where('je.document_type', '!=', 'pembalik')
            ->whereIn('jl.account_id', $accountIds);
    }
}
