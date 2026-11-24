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

    public static function range(int $year, ?int $month): string
    {
        return '1 Januari – ' . self::endOf($year, $month);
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
