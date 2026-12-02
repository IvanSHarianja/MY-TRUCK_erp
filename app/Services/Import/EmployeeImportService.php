<?php

namespace App\Services\Import;

use App\Models\Asset;
use App\Models\Employee;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Import Karyawan dari Excel (masukan 2026-12-02, contoh "Daftar Karyawan Teravia"):
 *
 *   NO | NAMA | JABATAN | TUGAS
 *   5  | KARSONO | Opt | Excavator Hyunday XG-60
 *   10 | KUATNO | Driver | SL 001  R 1975 FS
 *
 * - Kolom dikenali dari judulnya (judul tabel di atasnya boleh ada).
 * - JABATAN → posisi (Opt → Operator, Driver/Supir → Driver, Admin/Keuangan → Admin, …).
 * - NIK kosong → dibuat otomatis per posisi (DRV-001, OPR-001, …), melanjutkan nomor yang ada.
 * - TUGAS dicocokkan ke Armada & Alat Berat (kode, nopol, atau nama unit) → Aset yang Ditugaskan.
 * - Nama / NIK yang sudah ada di PT ini dilewati, tidak ditimpa.
 */
class EmployeeImportService
{
    public const POSITIONS = [
        'driver'   => 'Driver',
        'operator' => 'Operator',
        'mandor'   => 'Mandor',
        'admin'    => 'Admin',
        'mekanik'  => 'Mekanik',
        'lainnya'  => 'Lainnya',
    ];

    private const NIK_PREFIX = [
        'driver' => 'DRV', 'operator' => 'OPR', 'mandor' => 'MDR', 'admin' => 'ADM', 'mekanik' => 'MKN', 'lainnya' => 'KRY',
    ];

    private const COLUMNS = [
        'name'     => ['nama', 'namakaryawan', 'namalengkap', 'namapegawai'],
        'nik'      => ['nik', 'idkaryawan', 'nokaryawan', 'nomorkaryawan', 'kodekaryawan', 'nip'],
        'position' => ['jabatan', 'posisi', 'bagian', 'divisi', 'pekerjaan'],
        'task'     => ['tugas', 'unit', 'unitkerja', 'kendaraan', 'aset', 'alat', 'pegangunit'],
        'phone'    => ['telepon', 'telp', 'notelp', 'notelepon', 'hp', 'nohp', 'nomorhp', 'wa', 'nowa'],
        'join'     => ['tanggalmasuk', 'tglmasuk', 'mulaikerja', 'tanggalbergabung', 'tmt'],
    ];

    /**
     * @return array{rows: list<array<string, mixed>>, summary: array{total: int, import: int, skip: int, unmatched: int}}
     */
    public function preview(int $companyId, string $path): array
    {
        $rows = $this->plan($companyId, $this->parse($path));
        $toImport = array_filter($rows, fn ($r) => $r['skip'] === null);

        return [
            'rows'    => $rows,
            'summary' => [
                'total'     => count($rows),
                'import'    => count($toImport),
                'skip'      => count($rows) - count($toImport),
                'unmatched' => count(array_filter($toImport, fn ($r) => $r['task'] !== null && $r['asset_id'] === null)),
            ],
        ];
    }

    /** @return array{imported: int, skipped: int, unmatched: int} */
    public function commit(int $companyId, string $path): array
    {
        $preview = $this->preview($companyId, $path);

        $imported = 0;
        DB::transaction(function () use ($companyId, $preview, &$imported) {
            foreach ($preview['rows'] as $r) {
                if ($r['skip'] !== null) {
                    continue;
                }
                Employee::withoutGlobalScopes()->create([
                    'company_id'        => $companyId,
                    'employee_id'       => $r['nik'],
                    'name'              => $r['name'],
                    'position'          => $r['position'],
                    'assigned_asset_id' => $r['asset_id'],
                    'join_date'         => $r['join_date'],
                    'phone'             => $r['phone'],
                    'is_active'         => true,
                ]);
                $imported++;
            }
        });

        return ['imported' => $imported, 'skipped' => $preview['summary']['skip'], 'unmatched' => $preview['summary']['unmatched']];
    }

    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> baris mentah per karyawan */
    public function parse(string $path): array
    {
        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $ss = $reader->load($path);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => 'File tidak bisa dibaca sebagai Excel/CSV.']);
        }

        $out = [];
        $found = false;
        foreach ($ss->getAllSheets() as $sheet) {
            $raw = $sheet->rangeToArray('A1:' . $sheet->getHighestDataColumn() . $sheet->getHighestDataRow(), null, true, false, false);
            $cols = null;
            foreach ($raw as $i => $row) {
                if ($header = $this->headerColumns($row)) {
                    $cols = $header;
                    $found = true;
                    continue;
                }
                if ($cols === null) {
                    continue;
                }
                $get = fn (?int $c) => $c === null ? null : $this->text($row[$c] ?? null);
                $name = $get($cols['name']);
                if ($name === null || preg_match('/^\d+([.,]\d+)?$/', $name)) {
                    continue;   // baris kosong / total
                }
                $out[] = [
                    'source'   => $sheet->getTitle() . ' baris ' . ($i + 1),
                    'name'     => $name,
                    'nik'      => $get($cols['nik'] ?? null),
                    'position' => $get($cols['position'] ?? null),
                    'task'     => $get($cols['task'] ?? null),
                    'phone'    => $get($cols['phone'] ?? null),
                    'join'     => $row[$cols['join'] ?? -1] ?? null,
                ];
            }
        }

        if (! $found) {
            throw ValidationException::withMessages([
                'file' => 'Tabel karyawan tidak ditemukan. Pastikan ada baris judul kolom NAMA dan minimal salah satu dari JABATAN, TUGAS, NIK, atau TELEPON.',
            ]);
        }
        if ($out === []) {
            throw ValidationException::withMessages(['file' => 'Tabel karyawan ditemukan, tetapi tidak berisi data.']);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function plan(int $companyId, array $rows): array
    {
        $existing = Employee::withoutGlobalScopes()->where('company_id', $companyId)->get(['employee_id', 'name']);
        $names = $existing->mapWithKeys(fn ($e) => [$this->key($e->name) => true])->all();
        $niks = $existing->mapWithKeys(fn ($e) => [mb_strtoupper(trim($e->employee_id)) => true])->all();
        $counters = [];
        foreach (self::NIK_PREFIX as $prefix) {
            $counters[$prefix] = $existing->map(fn ($e) => preg_match('/^' . $prefix . '-(\d+)$/i', (string) $e->employee_id, $m) ? (int) $m[1] : 0)->max() ?? 0;
        }
        $assets = Asset::withoutGlobalScopes()->where('company_id', $companyId)->get(['id', 'asset_code', 'name', 'plate_number']);

        $out = [];
        foreach ($rows as $r) {
            $position = $this->position($r['position']);
            $skip = null;
            $key = $this->key($r['name']);
            if (isset($names[$key])) {
                $skip = 'nama sudah ada';
            }

            $nik = $r['nik'] ? mb_substr($r['nik'], 0, 20) : null;
            $generated = false;
            if ($skip === null && $nik !== null && isset($niks[mb_strtoupper($nik)])) {
                $skip = "NIK {$nik} sudah dipakai";
            }
            if ($skip === null && $nik === null) {
                $prefix = self::NIK_PREFIX[$position];
                do {
                    $nik = sprintf('%s-%03d', $prefix, ++$counters[$prefix]);
                } while (isset($niks[$nik]));
                $generated = true;
            }

            [$asset, $ambiguous] = $r['task'] ? $this->matchAsset($r['task'], $assets) : [null, false];

            if ($skip === null) {
                $names[$key] = true;          // nama kembar di file yang sama → baris berikutnya dilewati
                $niks[mb_strtoupper($nik)] = true;
            }

            $out[] = [
                'source'        => $r['source'],
                'name'          => mb_substr($r['name'], 0, 255),
                'nik'           => $nik,
                'nik_generated' => $generated,
                'position'      => $position,
                'position_raw'  => $r['position'],
                'task'          => $r['task'],
                'asset_id'      => $asset?->id,
                'asset_label'   => $asset ? "[{$asset->asset_code}] {$asset->name}" : null,
                'asset_note'    => $r['task'] && ! $asset ? ($ambiguous ? 'cocok ke lebih dari satu unit — pilih manual' : 'unit tidak ditemukan di Armada & Alat Berat') : null,
                'phone'         => $r['phone'] ? mb_substr($r['phone'], 0, 30) : null,
                'join_date'     => $this->date($r['join']),
                'skip'          => $skip,
            ];
        }

        return $out;
    }

    /** JABATAN di file → posisi MY-TRUCK. */
    public function position(?string $raw): string
    {
        $v = preg_replace('/[^a-z]/', '', mb_strtolower((string) $raw));

        return match (true) {
            $v === '' => 'lainnya',
            (bool) preg_match('/^(drv|driver|supir|sopir|pengemudi)/', $v) => 'driver',
            (bool) preg_match('/^(opt|op|operator)/', $v) => 'operator',
            (bool) preg_match('/^(mandor|pengawas|kepalalapangan|korlap)/', $v) => 'mandor',
            (bool) preg_match('/^(mekanik|montir|teknisi)/', $v) => 'mekanik',
            (bool) preg_match('/(admin|keuangan|kasir|akunting|accounting|staff|staf)/', $v) => 'admin',
            default => 'lainnya',
        };
    }

    /**
     * Unit di kolom TUGAS ("DT 002 R 1855 BS", "Excavator Komatsu PC 75") → aset PT ini:
     * kode aset di awal teks, nopol di dalam teks, atau nama unit sama.
     *
     * @return array{0: ?Asset, 1: bool} [aset, ambigu]
     */
    private function matchAsset(string $task, $assets): array
    {
        $t = $this->norm($task);
        if ($t === '') {
            return [null, false];
        }
        $byCode = $assets->filter(fn ($a) => ($c = $this->norm($a->asset_code)) !== '' && strlen($c) >= 3 && str_starts_with($t, $c));
        $byPlate = $assets->filter(fn ($a) => ($p = $this->norm($a->plate_number)) !== '' && strlen($p) >= 4 && str_contains($t, $p));
        $byName = $assets->filter(fn ($a) => ($n = $this->norm($a->name)) !== '' && ($n === $t || (strlen($n) >= 6 && str_contains($t, $n)) || (strlen($t) >= 6 && str_contains($n, $t))));

        foreach ([$byCode->intersect($byPlate), $byCode, $byPlate, $byName] as $candidates) {
            if ($candidates->count() === 1) {
                return [$candidates->first(), false];
            }
            if ($candidates->count() > 1) {
                return [null, true];
            }
        }

        return [null, false];
    }

    private function headerColumns(array $row): ?array
    {
        $cols = [];
        foreach ($row as $idx => $v) {
            $norm = preg_replace('/[^a-z]/', '', mb_strtolower((string) $v));
            foreach (self::COLUMNS as $field => $aliases) {
                if (! isset($cols[$field]) && in_array($norm, $aliases, true)) {
                    $cols[$field] = $idx;
                }
            }
        }
        if (! isset($cols['name']) || count($cols) < 2) {
            return null;
        }

        return $cols;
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

            return Carbon::parse(str_replace('/', '-', (string) $v))->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function text(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_float($v) && floor($v) === $v && abs($v) < 1e15) {
            $v = (string) (int) $v;
        }
        $v = trim(preg_replace('/\s+/', ' ', (string) $v));

        return $v === '' ? null : $v;
    }

    private function key(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower($name));
    }

    private function norm(?string $v): string
    {
        return preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $v));
    }
}
