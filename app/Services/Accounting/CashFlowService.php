<?php

namespace App\Services\Accounting;

use App\Models\Account;
use Illuminate\Support\Facades\DB;

class CashFlowService
{
    public function __construct(private CashPositionService $cashPosition) {}

    /**
     * Laporan Arus Kas metode langsung.
     *
     * Logic:
     *  - Cari ID akun "Kas dan Bank" (kode 111100) + Kas Kecil (111110)
     *  - Sum debit (kas masuk) & kredit (kas keluar) untuk akun-akun tersebut
     *  - Pisahkan transaksi 'saldo_awal' (document_type) sebagai saldo awal
     *  - Group berdasarkan cash_flow_category lawan akun (operasi/investasi/pendanaan)
     *
     * @return array{
     *   saldoAwal: float,
     *   kasMasukOperasi: float,
     *   kasKeluarOperasi: float,
     *   kasMasukInvestasi: float,
     *   kasKeluarInvestasi: float,
     *   kasMasukPendanaan: float,
     *   kasKeluarPendanaan: float,
     *   totalKasMasuk: float,
     *   totalKasKeluar: float,
     *   kenaikanBersih: float,
     *   saldoAkhir: float
     * }
     */
    public function getReport(int $companyId, int $year, ?int $month = null, ?\App\Support\DateRange $range = null): array
    {
        $range ??= \App\Support\DateRange::month($year, $month);
        // Sprint 2.5: role-based lookup (role cash / cash_petty) + fallback kode standar.
        // User bebas pakai kode akun apapun (contoh 1000000-01 Bank BCA) asal role di-set benar.
        $kasAccountIds = Account::cashAccountIds($companyId);

        if (empty($kasAccountIds)) {
            return $this->emptyReport();
        }

        // PERIODE LAPORAN (keputusan 2026-11-17): bulan dipilih → bulan itu saja;
        // tanpa bulan → setahun penuh. Dulu arus kas dihitung kumulatif sejak awal
        // (kas masuk tahun lalu muncul di laporan tahun ini) dan saldo awal
        // mengambil SEMUA jurnal saldo_awal tanpa batas tanggal.

        // Saldo awal = posisi kas sebelum periode (semua jurnal, termasuk saldo_awal)
        //            + jurnal saldo_awal yang tanggalnya di dalam periode.
        // Void: jurnal asli status 'void' & pembaliknya sama-sama tidak dihitung —
        // aturan yang sama dengan Neraca Saldo, jadi saldo akhir = saldo kas TB.
        $saldoAwal = (float) DB::table('journal_entry_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $companyId)
            ->where('je.status', 'posted')
            ->where('je.document_type', '!=', 'pembalik')
            ->whereIn('jl.account_id', $kasAccountIds)
            ->where(function ($q) use ($range) {
                $range->whereBefore($q)
                  ->orWhere(fn ($q2) => $range->whereUntil($q2->where('je.document_type', 'saldo_awal')));
            })
            ->select(DB::raw('COALESCE(SUM(jl.debit), 0) - COALESCE(SUM(jl.kredit), 0) as net'))
            ->value('net');

        // Untuk arus kas, kita perlu lihat LAWAN akun (kalau di-debit akun kas, lawan akun ada di kredit dengan amount yang sama)
        // Simplifikasi: per jurnal entry, jika ada line kas yang debit > 0 → kas masuk.
        // Kategori-nya dilihat dari lawan akun di entry yang sama.

        $totals = [
            'operasi'   => ['in' => 0.0, 'out' => 0.0],
            'investasi' => ['in' => 0.0, 'out' => 0.0],
            'pendanaan' => ['in' => 0.0, 'out' => 0.0],
        ];
        foreach ($this->allocations($companyId, $range, $kasAccountIds) as $item) {
            $totals[$item['category']][$item['direction']] += $item['amount'];
        }

        $kasMasukOperasi    = $totals['operasi']['in'];
        $kasKeluarOperasi   = $totals['operasi']['out'];
        $kasMasukInvestasi  = $totals['investasi']['in'];
        $kasKeluarInvestasi = $totals['investasi']['out'];
        $kasMasukPendanaan  = $totals['pendanaan']['in'];
        $kasKeluarPendanaan = $totals['pendanaan']['out'];

        $totalKasMasuk  = $kasMasukOperasi + $kasMasukInvestasi + $kasMasukPendanaan;
        $totalKasKeluar = $kasKeluarOperasi + $kasKeluarInvestasi + $kasKeluarPendanaan;
        $kenaikanBersih = $totalKasMasuk - $totalKasKeluar;
        $saldoAkhir     = $saldoAwal + $kenaikanBersih;

        $posisiKas = $this->cashPosition->getReport($companyId, $year, $month, $range);

        return compact(
            'saldoAwal',
            'kasMasukOperasi',   'kasKeluarOperasi',
            'kasMasukInvestasi', 'kasKeluarInvestasi',
            'kasMasukPendanaan', 'kasKeluarPendanaan',
            'totalKasMasuk',     'totalKasKeluar',
            'kenaikanBersih',    'saldoAkhir',
            'posisiKas',
        );
    }

    /**
     * Rincian transaksi di balik satu angka laporan (klik nominal — masukan 2026-11-28).
     * Jumlah rincian = angka di laporan karena memakai alokasi yang sama.
     *
     * @param  string  $category  operasi | investasi | pendanaan | semua
     * @param  string  $direction in | out
     * @return list<array{entry_id:int, entry_number:string, date:string, document_number:?string, description:string, account:string, amount:float}>
     */
    public function details(int $companyId, int $year, ?int $month, string $category, string $direction, ?\App\Support\DateRange $range = null): array
    {
        $kasAccountIds = Account::cashAccountIds($companyId);
        if (empty($kasAccountIds)) {
            return [];
        }
        $range ??= \App\Support\DateRange::month($year, $month);

        return array_values(array_filter(
            $this->allocations($companyId, $range, $kasAccountIds),
            fn ($i) => $i['direction'] === $direction && ($category === 'semua' || $i['category'] === $category),
        ));
    }

    /**
     * Setiap rupiah kas di periode → satu bagian per akun lawan, dengan
     * kategori (operasi/investasi/pendanaan) & arah (in/out).
     *
     * Audit 2026-11-24: dulu SELURUH nominal kas sebuah jurnal diberi satu kategori
     * (akun lawan pertama) — bayar cicilan pokok + bunga masuk pendanaan semua.
     * Sekarang nominal kas dibagi PROPORSIONAL ke setiap akun lawan (sama dengan LAK).
     *
     * @return list<array<string, mixed>>
     */
    private function allocations(int $companyId, \App\Support\DateRange $range, array $kasAccountIds): array
    {
        $lines = $range->whereBetween(DB::table('journal_entry_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->where('je.company_id', $companyId)
            ->where('je.status', 'posted')
            ->whereNotIn('je.document_type', ['saldo_awal', 'pembalik']))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('journal_entry_lines as k')
                ->whereColumn('k.journal_entry_id', 'je.id')->whereIn('k.account_id', $kasAccountIds))
            ->orderBy('je.entry_date')->orderBy('je.entry_number')->orderBy('jl.id')
            ->get(['jl.journal_entry_id', 'jl.account_id', 'jl.debit', 'jl.kredit', 'jl.description as line_description',
                'a.category', 'a.cash_flow_category', 'a.code', 'a.name',
                'je.entry_number', 'je.entry_date', 'je.document_number', 'je.description as entry_description']);

        $kas = array_flip($kasAccountIds);
        $items = [];

        foreach ($lines->groupBy('journal_entry_id') as $entryLines) {
            $lawan = $entryLines->reject(fn ($l) => isset($kas[$l->account_id]));
            // BUG-21: hanya akun kas → pindah dana antar rekening, bukan arus kas.
            if ($lawan->isEmpty()) {
                continue;
            }

            // Kas bersih jurnal ini: transfer antar rekening + biaya admin dihitung
            // sebagai kas keluar sebesar biayanya saja, bukan masuk & keluar bruto.
            $netKas = round((float) $entryLines->filter(fn ($l) => isset($kas[$l->account_id]))
                ->sum(fn ($l) => (float) $l->debit - (float) $l->kredit), 2);
            if ($netKas == 0.0) {
                continue;
            }
            $direction = $netKas > 0 ? 'in' : 'out';
            $amount = abs($netKas);

            // Kas masuk ↔ lawan di kredit; kas keluar ↔ lawan di debit.
            $side = $direction === 'in' ? 'kredit' : 'debit';
            $targets = $lawan->filter(fn ($l) => (float) $l->{$side} > 0);
            $weight = fn ($l) => (float) $l->{$side};
            if ($targets->isEmpty()) {
                $targets = $lawan;
                $weight = fn ($l) => 1.0;
            }
            $sumWeight = (float) $targets->sum($weight) ?: 1.0;
            $head = $entryLines->first();

            $allocated = 0.0;
            $list = $targets->values();
            foreach ($list as $i => $l) {
                // Sisa pembulatan masuk ke baris terakhir supaya total = kas.
                $part = $i === $list->count() - 1 ? round($amount - $allocated, 2) : round($amount * $weight($l) / $sumWeight, 2);
                $allocated += $part;
                $items[] = [
                    'category'        => self::categoryOf($l),
                    'direction'       => $direction,
                    'entry_id'        => (int) $l->journal_entry_id,
                    'entry_number'    => $head->entry_number,
                    'date'            => \Illuminate\Support\Carbon::parse($head->entry_date)->toDateString(),
                    'document_number' => $head->document_number,
                    'description'     => (string) ($l->line_description ?: $head->entry_description),
                    'account'         => "[{$l->code}] {$l->name}",
                    'amount'          => $part,
                ];
            }
        }

        return $items;
    }

    /**
     * Batas periode laporan kas sebagai kunci YYYYMM: bulan dipilih → bulan itu,
     * tanpa bulan → Januari–Desember tahun itu. Dipakai juga oleh Posisi Kas & LAK.
     *
     * @return array{0: int, 1: int}
     */
    public static function periodKeys(int $year, ?int $month): array
    {
        return $month !== null
            ? [$year * 100 + $month, $year * 100 + $month]
            : [$year * 100 + 1, $year * 100 + 12];
    }

    /**
     * Kategori arus kas akun lawan. Kosong / "non_kas" → ekuitas = pendanaan
     * (setoran modal, prive, pembagian laba), selain itu operasi. Template COA lama
     * mengisi Modal & Laba Ditahan "non_kas" sehingga setoran modal tampil di operasi.
     */
    private static function categoryOf(object $line): string
    {
        $cat = $line->cash_flow_category;
        if (in_array($cat, ['operasi', 'investasi', 'pendanaan'], true)) {
            return $cat;
        }

        return $line->category === 'ekuitas' ? 'pendanaan' : 'operasi';
    }

    public function getSaldoAkhir(int $companyId, int $year, ?int $month = null): float
    {
        return $this->getReport($companyId, $year, $month)['saldoAkhir'];
    }

    private function emptyReport(): array
    {
        return [
            'saldoAwal'           => 0.0,
            'kasMasukOperasi'     => 0.0, 'kasKeluarOperasi'   => 0.0,
            'kasMasukInvestasi'   => 0.0, 'kasKeluarInvestasi' => 0.0,
            'kasMasukPendanaan'   => 0.0, 'kasKeluarPendanaan' => 0.0,
            'totalKasMasuk'       => 0.0, 'totalKasKeluar'     => 0.0,
            'kenaikanBersih'      => 0.0, 'saldoAkhir'         => 0.0,
            'posisiKas'           => ['rows' => [], 'total' => [
                'saldo_awal' => 0.0, 'masuk' => 0.0, 'keluar' => 0.0,
                'transfer_masuk' => 0.0, 'transfer_keluar' => 0.0, 'saldo_akhir' => 0.0,
            ]],
        ];
    }
}
