<?php

namespace App\Services\Migration;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Membaca workbook pembukuan Excel format "LK EXPEDISI & ALBER" (PT Teravia):
 *
 *   COA     B=Kode  C=Nama Akun  D=Type (Kas, Bank, Akun Piutang, …, HPP, Biaya)
 *   JURNAL  B=Tanggal C=Ref D=Keterangan E=Kode Bantu F=Nama Kode Bantu
 *           G=Kode Akun (rumus dari nama) H=Nama Akun I=Debet J=Kredit
 *
 * Kolom rumus (E, G) dibaca dari NILAI TERSIMPAN (cached) — file harus sudah
 * dihitung & disimpan di Excel. Transaksi dipisahkan baris kosong; pengelompokan
 * dilakukan LkMigrationService.
 */
class LkLedgerReader
{
    /**
     * @return array{
     *   coa: list<array{code:string, name:string, type:string}>,
     *   lines: list<array{row:int, date:?string, ref:string, desc:string, kb:string, kb_name:string, code:string, name:string, debit:float, credit:float, issues:list<string>}>,
     *   hash: string,
     * }
     */
    public function read(string $path): array
    {
        if (! is_file($path)) {
            throw ValidationException::withMessages(['file' => "File tidak ditemukan: {$path}"]);
        }
        ini_set('memory_limit', '2G');

        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $reader->setLoadSheetsOnly(['COA', 'JURNAL']);
            $reader->setReadFilter(new class implements IReadFilter {
                public function readCell($columnAddress, $row, $worksheetName = ''): bool
                {
                    return in_array($columnAddress, ['B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J'], true);
                }
            });
            $ss = $reader->load($path);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['file' => 'File tidak bisa dibaca sebagai Excel: ' . $e->getMessage()]);
        }

        $coaSheet = $ss->getSheetByName('COA');
        $jurnal = $ss->getSheetByName('JURNAL');
        if (! $coaSheet || ! $jurnal) {
            throw ValidationException::withMessages(['file' => 'Sheet "COA" dan "JURNAL" wajib ada (format LK EXPEDISI & ALBER).']);
        }

        $coa = [];
        for ($r = 1, $max = $coaSheet->getHighestDataRow(); $r <= $max; $r++) {
            $code = $this->code($this->value($coaSheet->getCell("B{$r}")));
            $name = trim((string) $this->value($coaSheet->getCell("C{$r}")));
            $type = trim((string) $this->value($coaSheet->getCell("D{$r}")));
            if ($code !== null && $name !== '' && $type !== '') {
                $coa[] = ['code' => $code, 'name' => $name, 'type' => $type];
            }
        }

        $lines = [];
        for ($r = 8, $max = $jurnal->getHighestDataRow(); $r <= $max; $r++) {
            $get = fn (string $col) => $this->value($jurnal->getCell("{$col}{$r}"));
            $issues = [];
            $debit = $this->amount($get('I'), $issues, 'debet');
            $credit = $this->amount($get('J'), $issues, 'kredit');
            $name = trim((string) $get('H'));
            $code = $this->code($get('G'));
            $desc = trim(preg_replace('/\s+/', ' ', (string) $get('D')));
            $date = $this->date($get('B'));

            // Baris tanpa nominal & tanpa akun = pemisah / judul ("Jurnal Kas", "APRIL").
            if ($debit == 0.0 && $credit == 0.0 && $code === null && $name === '') {
                continue;
            }
            $lines[] = [
                'row'     => $r,
                'date'    => $date,
                'ref'     => trim((string) $get('C')),
                'desc'    => $desc,
                'kb'      => $this->kb($get('E')),
                'kb_name' => trim((string) $get('F')),
                'code'    => $code ?? '',
                'name'    => $name,
                'debit'   => $debit,
                'credit'  => $credit,
                'issues'  => $issues,
            ];
        }

        return ['coa' => $coa, 'lines' => $lines, 'hash' => hash_file('sha256', $path)];
    }

    /** Nilai sel; sel rumus → hasil hitungan terakhir yang tersimpan di file. */
    private function value(\PhpOffice\PhpSpreadsheet\Cell\Cell $cell): mixed
    {
        $v = $cell->getValue();
        if ($v instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
            return $v->getPlainText();
        }
        if (is_string($v) && str_starts_with($v, '=') || is_object($v)) {
            return $cell->getOldCalculatedValue();
        }

        return $v;
    }

    private function code(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = is_float($v) ? (string) (int) $v : trim((string) $v);

        return preg_match('/^\d{6}$/', $s) ? $s : null;
    }

    private function kb(mixed $v): string
    {
        $s = trim((string) $v);

        return preg_match('/^#|^0$/', $s) ? '' : $s;   // #N/A / #REF! dari rumus
    }

    /** Nominal: angka, teks "3,375,000" (dicatat sebagai masalah), "-" = 0. */
    private function amount(mixed $v, array &$issues, string $side): float
    {
        if ($v === null || $v === '') {
            return 0.0;
        }
        if (is_int($v) || is_float($v)) {
            return round((float) $v, 2);
        }
        $s = trim((string) $v);
        if ($s === '-' || $s === '') {
            $issues[] = "nominal {$side} berisi \"{$s}\"";

            return 0.0;
        }
        $clean = str_replace([',', ' '], '', $s);
        if (is_numeric($clean)) {
            $issues[] = "nominal {$side} tersimpan sebagai teks \"{$s}\"";

            return round((float) $clean, 2);
        }
        $issues[] = "nominal {$side} tidak terbaca \"{$s}\"";

        return 0.0;
    }

    private function date(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            if (is_numeric($v)) {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $v))->toDateString();
            }
            if ($v instanceof \DateTimeInterface) {
                return Carbon::instance($v)->toDateString();
            }
            $s = trim((string) $v);

            return preg_match('/^\d{1,4}[\/\-.]\d{1,2}[\/\-.]\d{1,4}$/', $s) ? Carbon::parse(str_replace(['/', '.'], '-', $s))->toDateString() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
