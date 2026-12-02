<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * Rentang tanggal laporan "Dari tanggal – Sampai tanggal" (masukan 2026-11-28:
 * semua laporan keuangan memakai filter tanggal seperti Buku Besar, bukan
 * Tahun/Bulan). Filter memakai TANGGAL jurnal (entry_date) — period_year/month
 * jurnal selalu diturunkan dari tanggal ini, jadi hasil per bulan penuh sama.
 */
final class DateRange
{
    public readonly Carbon $from;
    public readonly Carbon $to;

    public function __construct(CarbonInterface|string $from, CarbonInterface|string $to)
    {
        $a = Carbon::parse($from)->startOfDay();
        $b = Carbon::parse($to)->startOfDay();
        [$this->from, $this->to] = $a->lte($b) ? [$a, $b] : [$b, $a];
    }

    /** Dari isian form / query string; "sampai" kosong → hari ini, "dari" kosong → awal bulan "sampai". */
    public static function fromInput(mixed $from, mixed $to): self
    {
        $to = $to ?: now();

        return new self($from ?: Carbon::parse($to)->startOfMonth(), $to);
    }

    /** Satu bulan (atau setahun bila $month null) — padanan filter Tahun/Bulan lama. */
    public static function month(int $year, ?int $month): self
    {
        return $month
            ? new self(Carbon::create($year, $month, 1), Carbon::create($year, $month, 1)->endOfMonth())
            : new self(Carbon::create($year, 1, 1), Carbon::create($year, 12, 31));
    }

    /** 1 Januari s.d. akhir bulan — padanan Laba Rugi lama (akumulasi awal tahun). */
    public static function yearToDate(int $year, ?int $month): self
    {
        return new self(Carbon::create($year, 1, 1), Carbon::create($year, $month ?? 12, 1)->endOfMonth());
    }

    /** Batas atas eksklusif (kolom date di SQLite bisa berjam). */
    private function toExclusive(): string
    {
        return $this->to->copy()->addDay()->toDateString();
    }

    /** entry_date di dalam rentang. */
    public function whereBetween(Builder|\Illuminate\Database\Eloquent\Builder $q, string $column = 'je.entry_date'): Builder|\Illuminate\Database\Eloquent\Builder
    {
        return $q->where($column, '>=', $this->from->toDateString())->where($column, '<', $this->toExclusive());
    }

    /** entry_date s.d. akhir rentang (posisi / kumulatif). */
    public function whereUntil(Builder|\Illuminate\Database\Eloquent\Builder $q, string $column = 'je.entry_date'): Builder|\Illuminate\Database\Eloquent\Builder
    {
        return $q->where($column, '<', $this->toExclusive());
    }

    /** entry_date sebelum awal rentang (saldo awal). */
    public function whereBefore(Builder|\Illuminate\Database\Eloquent\Builder $q, string $column = 'je.entry_date'): Builder|\Illuminate\Database\Eloquent\Builder
    {
        return $q->where($column, '<', $this->from->toDateString());
    }

    public function fromDate(): string
    {
        return $this->from->toDateString();
    }

    public function toDate(): string
    {
        return $this->to->toDateString();
    }

    /** "1 November 2026 – 28 November 2026" */
    public function label(): string
    {
        return self::tanggal($this->from) . ' – ' . self::tanggal($this->to);
    }

    /** "Per 28 November 2026" */
    public function asOfLabel(): string
    {
        return 'Per ' . self::tanggal($this->to);
    }

    public static function tanggal(CarbonInterface $d): string
    {
        $bulan = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

        return $d->day . ' ' . $bulan[$d->month - 1] . ' ' . $d->year;
    }

    /** Untuk URL PDF / ekspor. */
    public function query(): array
    {
        return ['dari' => $this->fromDate(), 'sampai' => $this->toDate()];
    }
}
