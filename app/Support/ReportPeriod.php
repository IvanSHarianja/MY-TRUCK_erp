<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Judul periode laporan yang menyebut cakupannya dengan jelas (audit laporan
 * keuangan 2026-11-24: Laba Rugi "November 2026" berisi Jan–Nov, sedangkan
 * Arus Kas "November 2026" hanya November).
 *
 *   range()  — laporan akumulasi awal tahun s.d. bulan (Laba Rugi, Perubahan Ekuitas)
 *   month()  — laporan satu bulan / satu tahun penuh (Arus Kas, LAK)
 *   asOf()   — posisi pada tanggal (Neraca, Neraca Saldo)
 *
 * Nama bulan Indonesia ditulis langsung — tidak bergantung locale aplikasi / PDF.
 */
class ReportPeriod
{
    private const BULAN = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli',
        'Agustus', 'September', 'Oktober', 'November', 'Desember'];

    private static function endOf(int $year, ?int $month): string
    {
        $m = $month ?? 12;

        return Carbon::create($year, $m, 1)->daysInMonth . ' ' . self::BULAN[$m - 1] . ' ' . $year;
    }

    /** $fromMonth: awal rentang (null/1 = sejak 1 Januari). */
    public static function range(int $year, ?int $month, ?int $fromMonth = null): string
    {
        $from = ($fromMonth !== null && $fromMonth > 1) ? $fromMonth : 1;

        return '1 ' . self::BULAN[$from - 1] . ' – ' . self::endOf($year, $month);
    }

    /** Normalisasi rentang bulan Laba Rugi: dari ≤ sampai; null = Januari / Desember. */
    public static function normalizeRange(?int $fromMonth, ?int $month): array
    {
        $from = $fromMonth && $fromMonth >= 1 && $fromMonth <= 12 ? $fromMonth : null;
        $to   = $month && $month >= 1 && $month <= 12 ? $month : null;
        if ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [$from === 1 ? null : $from, $to];
    }

    public static function month(int $year, ?int $month): string
    {
        return $month
            ? 'Bulan ' . self::BULAN[$month - 1] . ' ' . $year
            : "Tahun {$year} (Januari – Desember)";
    }

    public static function asOf(int $year, ?int $month): string
    {
        return 'Per ' . self::endOf($year, $month);
    }
}
