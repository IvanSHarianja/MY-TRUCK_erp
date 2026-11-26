<?php

namespace App\Services\Import;

use App\Enums\AccountRole;
use App\Models\Account;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Export COA ke Excel & update COA PT yang sudah ada dari Excel (masukan 2026-11-26).
 *
 * Satu format untuk keduanya, jadi alurnya: Export → ubah di Excel → Import Update,
 * baik ke PT yang sama maupun ke PT lain (samakan COA antar PT).
 *
 * Aturan update (dicocokkan per KODE):
 *   - kode ada di PT      → kolom yang terisi & berbeda diperbarui;
 *   - kode belum ada      → akun baru dibuat;
 *   - akun yang tidak ada di file TIDAK dihapus (hapus / nonaktifkan manual);
 *   - sel kosong          → nilai lama dipertahankan;
 *   - kategori akun yang sudah punya jurnal tidak boleh diubah.
 */
class CoaSyncService
{
    /** Judul kolom → field. Urutan = urutan kolom export. */
    public const COLUMNS = [
        'Kode'              => 'code',
        'Nama Akun'         => 'name',
        'Kategori'          => 'category',
        'Sub-Kategori'      => 'sub_category',
        'Saldo Normal'      => 'normal_balance',
        'Kategori Arus Kas' => 'cash_flow_category',
        'Peran'             => 'role',
        'Kode Parent'       => 'parent_code',
        'Aktif'             => 'is_active',
        'Catatan'           => 'notes',
    ];

    private const CATEGORIES = ['aset', 'kewajiban', 'ekuitas', 'pendapatan', 'beban', 'penutup'];
    private const NORMAL = ['debit', 'kredit'];
    private const CASH_FLOW = ['operasi', 'investasi', 'pendanaan', 'non_kas'];

    // ── Export ───────────────────────────────────────────────────────────

    public function export(int $companyId): Spreadsheet
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('COA');
        $sheet->fromArray([array_keys(self::COLUMNS)], null, 'A1');
        $sheet->getStyle('A1:J1')->getFont()->setBold(true);
        $sheet->getStyle('A1:J1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('DBEAFE');
        $sheet->freezePane('A2');

        $accounts = Account::withoutGlobalScopes()->where('company_id', $companyId)->get()
            ->sortBy(fn ($a) => $a->code, SORT_NATURAL)->values();
        $row = 2;
        foreach ($accounts as $a) {
            $role = $a->role instanceof AccountRole ? $a->role : AccountRole::tryFrom((string) $a->role);
            $sheet->setCellValueExplicit("A{$row}", $a->code, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->fromArray([[
                $a->name, $a->category, $a->sub_category, $a->normal_balance, $a->cash_flow_category,
                $role?->label(), $a->parent_code, $a->is_active ? 'Ya' : 'Tidak', $a->notes,
            ]], null, "B{$row}");
            $sheet->getCell("H{$row}")->setDataType(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $row++;
        }
        foreach (range('A', 'J') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $last = max(2, $row + 200);
        $this->dropdown($sheet, "C2:C{$last}", self::CATEGORIES);
        $this->dropdown($sheet, "E2:E{$last}", self::NORMAL);
        $this->dropdown($sheet, "F2:F{$last}", self::CASH_FLOW);
        $this->dropdown($sheet, "I2:I{$last}", ['Ya', 'Tidak']);

        // Referensi: sub-kategori & peran yang valid.
        $ref = $book->createSheet()->setTitle('Daftar Peran');
        $ref->fromArray([['Peran (isi kolom Peran dengan teks ini)', 'Kategori', 'Sub-Kategori standar', 'Kode standar']], null, 'A1');
        $ref->getStyle('A1:D1')->getFont()->setBold(true);
        $codes = array_flip(AccountRole::standardCodeMapping());
        $r = 2;
        foreach (AccountRole::cases() as $role) {
            $ref->fromArray([[$role->label(), $role->categoryOf(), $role->defaultSubCategory(), $codes[$role->value] ?? '']], null, "A{$r}");
            $r++;
        }
        $r += 1;
        $ref->setCellValue("A{$r}", 'Sub-Kategori per Kategori');
        $ref->getStyle("A{$r}")->getFont()->setBold(true);
        foreach (self::CATEGORIES as $cat) {
            $r++;
            $ref->setCellValue("A{$r}", $cat);
            $ref->setCellValue("B{$r}", implode(', ', array_keys(Account::validSubCategoriesForCategory($cat))));
        }
        foreach (['A', 'B', 'C', 'D'] as $col) {
            $ref->getColumnDimension($col)->setAutoSize(true);
        }

        $help = $book->createSheet()->setTitle('Petunjuk');
        $lines = [
            'Cara pakai:',
            '1. Ubah / tambah baris di sheet COA, lalu unggah lewat Daftar Akun → Import Update COA (di PT ini atau PT lain).',
            '2. Akun dicocokkan berdasarkan KODE. Kode yang belum ada = akun baru.',
            '3. Sel kosong = nilai lama tidak diubah. Akun yang tidak ada di file TIDAK dihapus.',
            '4. Nonaktifkan akun dengan mengisi kolom Aktif = Tidak.',
            '5. Kategori akun yang sudah punya jurnal tidak bisa diubah.',
            '6. Peran: tulis persis seperti di sheet Daftar Peran (atau kosongkan).',
        ];
        foreach ($lines as $i => $line) {
            $help->setCellValue('A' . ($i + 1), $line);
        }
        $help->getColumnDimension('A')->setWidth(110);

        $book->setActiveSheetIndex(0);

        return $book;
    }

    private function dropdown($sheet, string $range, array $options): void
    {
        $v = $sheet->getCell(explode(':', $range)[0])->getDataValidation();
        $v->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)->setShowDropDown(true)
            ->setFormula1('"' . implode(',', $options) . '"');
        $sheet->setDataValidation($range, $v);
    }

    // ── Import (pratinjau & simpan) ─────────────────────────────────────

    /**
     * @return array{rows: list<array<string, mixed>>, summary: array{baru:int, diubah:int, sama:int, error:int}}
     */
    public function preview(int $companyId, string $path): array
    {
        $parsed = $this->parse($path);
        $existing = Account::withoutGlobalScopes()->where('company_id', $companyId)->get()->keyBy('code');
        $fileCodes = array_column($parsed, 'code');
        $withJournal = array_flip(DB::table('journal_entry_lines')->whereIn('account_id', $existing->pluck('id'))->distinct()->pluck('account_id')->all());
        $roleByText = $this->roleLookup();

        $rows = [];
        $seen = [];
        foreach ($parsed as $p) {
            $errors = [];
            $code = $p['code'];
            if (isset($seen[$code])) {
                $errors[] = "kode dobel (baris {$seen[$code]})";
            }
            $seen[$code] = $p['line'];

            $cur = $existing->get($code);
            $want = [];
            foreach (self::COLUMNS as $field) {
                if ($field === 'code' || ! array_key_exists($field, $p) || $p[$field] === null) {
                    continue;
                }
                $want[$field] = $p[$field];
            }

            // Normalisasi & validasi nilai.
            if (isset($want['category']) && ! in_array($want['category'], self::CATEGORIES, true)) {
                $errors[] = "kategori '{$want['category']}' tidak dikenal";
            }
            if (isset($want['normal_balance']) && ! in_array($want['normal_balance'], self::NORMAL, true)) {
                $errors[] = "saldo normal '{$want['normal_balance']}' harus debit/kredit";
            }
            if (isset($want['cash_flow_category']) && ! in_array($want['cash_flow_category'], self::CASH_FLOW, true)) {
                $errors[] = "kategori arus kas '{$want['cash_flow_category']}' tidak dikenal";
            }
            if (isset($want['role'])) {
                $role = $roleByText[mb_strtolower($want['role'])] ?? null;
                if (! $role) {
                    $errors[] = "peran '{$want['role']}' tidak dikenal (lihat sheet Daftar Peran)";
                }
                $want['role'] = $role?->value;
            }
            if (isset($want['is_active'])) {
                $want['is_active'] = in_array(mb_strtolower((string) $want['is_active']), ['ya', 'y', '1', 'true', 'aktif'], true);
            }

            $category = $want['category'] ?? $cur?->category;
            if (! $cur && (empty($want['name']) || empty($want['category']))) {
                $errors[] = 'akun baru wajib punya Nama Akun & Kategori';
            }
            if (isset($want['sub_category']) && $category
                && ! array_key_exists($want['sub_category'], Account::validSubCategoriesForCategory($category))) {
                $errors[] = "sub-kategori '{$want['sub_category']}' tidak cocok untuk kategori {$category}";
            }
            if ($cur && isset($want['category']) && $want['category'] !== $cur->category && isset($withJournal[$cur->id])) {
                $errors[] = "kategori tidak bisa diubah ({$cur->category} → {$want['category']}): akun sudah punya jurnal";
            }
            if (! empty($want['parent_code']) && ! $existing->has($want['parent_code']) && ! in_array($want['parent_code'], $fileCodes, true)) {
                $errors[] = "kode parent {$want['parent_code']} tidak ditemukan";
            }
            if (! empty($want['parent_code']) && $want['parent_code'] === $code) {
                $errors[] = 'kode parent sama dengan kodenya sendiri';
            }

            // Perubahan dibanding data sekarang.
            $changes = [];
            if ($cur) {
                foreach ($want as $field => $val) {
                    $old = $cur->{$field};
                    $old = $old instanceof \BackedEnum ? $old->value : $old;
                    if ((string) ($old ?? '') !== (string) ($val ?? '') && ! ($field === 'is_active' && (bool) $old === (bool) $val)) {
                        $changes[$field] = ['dari' => $field === 'is_active' ? ($old ? 'Ya' : 'Tidak') : $old, 'ke' => $field === 'is_active' ? ($val ? 'Ya' : 'Tidak') : $val];
                    }
                }
            }

            $rows[] = [
                'line'    => $p['line'],
                'code'    => $code,
                'name'    => $want['name'] ?? $cur?->name,
                'status'  => $errors ? 'error' : (! $cur ? 'baru' : ($changes ? 'diubah' : 'sama')),
                'changes' => $changes,
                'data'    => $want,
                'errors'  => $errors,
            ];
        }

        $count = fn (string $s) => count(array_filter($rows, fn ($r) => $r['status'] === $s));

        return [
            'rows'    => $rows,
            'summary' => ['baru' => $count('baru'), 'diubah' => $count('diubah'), 'sama' => $count('sama'), 'error' => $count('error')],
        ];
    }

    /** @return array{baru:int, diubah:int} */
    public function commit(int $companyId, string $path): array
    {
        $preview = $this->preview($companyId, $path);
        if ($preview['summary']['error'] > 0) {
            throw ValidationException::withMessages(['file' => 'Masih ada baris bermasalah — perbaiki file lalu unggah ulang.']);
        }

        // Induk dulu (kode lebih pendek) supaya parent_code menunjuk akun yang ada.
        $todo = collect($preview['rows'])->whereIn('status', ['baru', 'diubah'])
            ->sortBy(fn ($r) => [strlen($r['code']), $r['code']])->values();

        DB::transaction(function () use ($todo, $companyId) {
            foreach ($todo as $r) {
                $account = Account::withoutGlobalScopes()->where('company_id', $companyId)->where('code', $r['code'])->first()
                    ?? new Account(['company_id' => $companyId, 'code' => $r['code'], 'is_active' => true]);
                $data = $r['status'] === 'baru' ? $r['data'] : array_intersect_key($r['data'], $r['changes']);
                if ($r['status'] === 'baru' && empty($data['normal_balance'])) {
                    $data['normal_balance'] = in_array($data['category'], ['aset', 'beban'], true) ? 'debit' : 'kredit';
                }
                $account->forceFill($data + ['company_id' => $companyId]);
                $account->save();
            }
        });

        return [
            'baru'   => $todo->where('status', 'baru')->count(),
            'diubah' => $todo->where('status', 'diubah')->count(),
        ];
    }

    /** @return list<array<string, mixed>> baris berisi kode, dengan field hanya untuk kolom yang ada di file */
    private function parse(string $path): array
    {
        try {
            $sheet = IOFactory::load($path)->getSheet(0);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['file' => 'File tidak bisa dibaca: ' . $e->getMessage()]);
        }
        $data = $sheet->toArray(null, true, false, false);
        $header = array_map(fn ($h) => mb_strtolower(trim((string) $h)), $data[0] ?? []);

        $map = [];
        foreach (self::COLUMNS as $title => $field) {
            $idx = array_search(mb_strtolower($title), $header, true);
            if ($idx !== false) {
                $map[$field] = $idx;
            }
        }
        if (! isset($map['code'])) {
            throw ValidationException::withMessages(['file' => 'Kolom "Kode" tidak ditemukan di baris pertama. Pakai file hasil Export COA.']);
        }

        $rows = [];
        foreach (array_slice($data, 1) as $i => $line) {
            $code = trim((string) ($line[$map['code']] ?? ''));
            if ($code === '') {
                continue;
            }
            $row = ['line' => $i + 2, 'code' => $code];
            foreach ($map as $field => $idx) {
                if ($field === 'code') {
                    continue;
                }
                $val = trim((string) ($line[$idx] ?? ''));
                $row[$field] = $val === '' ? null
                    : (in_array($field, ['category', 'sub_category', 'normal_balance', 'cash_flow_category'], true) ? mb_strtolower($val) : $val);
            }
            $rows[] = $row;
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'Tidak ada baris akun di sheet pertama.']);
        }

        return $rows;
    }

    /** Teks peran (label atau nilai) → enum. */
    private function roleLookup(): array
    {
        $out = [];
        foreach (AccountRole::cases() as $r) {
            $out[mb_strtolower($r->label())] = $r;
            $out[$r->value] = $r;
        }

        return $out;
    }
}
