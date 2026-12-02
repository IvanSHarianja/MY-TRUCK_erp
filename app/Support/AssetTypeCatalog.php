<?php

namespace App\Support;

use App\Enums\AccountRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Satu-satunya sumber jenis aset & perilakunya (masukan 2026-12-02).
 *
 * Jenis = baris tabel asset_types per PT (bisa ditambah di Master Data → Jenis Aset).
 * Perilaku akuntansi & operasional ditentukan KELOMPOK jenis:
 *
 *   kelompok    akun aset tetap   akumulasi  lini default  satuan pemakaian
 *   alat_berat  112100 Armada     112105     RENT          jam
 *   armada      112100 Armada     112105     ARMD          rit
 *   kendaraan   112120 Kendaraan  112125     UMUM          –
 *   peralatan   112110 Peralatan  112115     UMUM          –
 *   lainnya     112110 Peralatan  112115     UMUM          –
 *
 * BUILTIN = 7 jenis lama; dipakai juga sebagai cadangan bila PT belum punya baris
 * (mis. data uji), jadi aset lama tetap berperilaku sama.
 */
final class AssetTypeCatalog
{
    public const KELOMPOK = [
        'alat_berat' => 'Alat Berat',
        'armada'     => 'Armada / Angkutan',
        'kendaraan'  => 'Kendaraan Operasional',
        'peralatan'  => 'Peralatan Kantor',
        'lainnya'    => 'Lainnya',
    ];

    public const BUILTIN = [
        'dump_truck'            => ['name' => 'Dump Truck', 'kelompok' => 'armada', 'prefix' => 'DT', 'usage_unit' => 'rit'],
        'excavator'             => ['name' => 'Excavator', 'kelompok' => 'alat_berat', 'prefix' => 'EXC', 'usage_unit' => 'jam'],
        'bulldozer'             => ['name' => 'Bulldozer', 'kelompok' => 'alat_berat', 'prefix' => 'DZR', 'usage_unit' => 'jam'],
        'wheel_loader'          => ['name' => 'Wheel Loader', 'kelompok' => 'alat_berat', 'prefix' => 'WL', 'usage_unit' => 'jam'],
        'kendaraan_operasional' => ['name' => 'Kendaraan Operasional', 'kelompok' => 'kendaraan', 'prefix' => 'KND', 'usage_unit' => null],
        'peralatan_kantor'      => ['name' => 'Peralatan Kantor', 'kelompok' => 'peralatan', 'prefix' => 'KTR', 'usage_unit' => null],
        'lainnya'               => ['name' => 'Lainnya', 'kelompok' => 'lainnya', 'prefix' => 'ALT', 'usage_unit' => null],
    ];

    /** Perilaku per kelompok. */
    private const RULES = [
        'alat_berat' => ['fixed' => [AccountRole::FixedAssetArmada, '112100'], 'akum' => '112105', 'bu' => 'RENT', 'usage' => 'jam'],
        'armada'     => ['fixed' => [AccountRole::FixedAssetArmada, '112100'], 'akum' => '112105', 'bu' => 'ARMD', 'usage' => 'rit'],
        'kendaraan'  => ['fixed' => [AccountRole::FixedAssetKendaraan, '112120'], 'akum' => '112125', 'bu' => 'UMUM', 'usage' => null],
        'peralatan'  => ['fixed' => [AccountRole::FixedAssetKantor, '112110'], 'akum' => '112115', 'bu' => 'UMUM', 'usage' => null],
        'lainnya'    => ['fixed' => [AccountRole::FixedAssetKantor, '112110'], 'akum' => '112115', 'bu' => 'UMUM', 'usage' => null],
    ];

    /** @var array<int, array<string, array<string, mixed>>> */
    private static array $cache = [];

    public static function flush(): void
    {
        self::$cache = [];
    }

    /**
     * Semua jenis PT: baris tabel (urut) + jenis bawaan yang belum ada barisnya.
     *
     * @return array<string, array{code:string, name:string, kelompok:string, prefix:?string, bu_code:?string, usage_unit:?string, life:?int, keywords:?string, is_active:bool}>
     */
    public static function all(int $companyId): array
    {
        return self::$cache[$companyId] ??= (function () use ($companyId) {
            $rows = DB::table('asset_types as t')
                ->leftJoin('business_units as b', 'b.id', '=', 't.default_business_unit_id')
                ->where('t.company_id', $companyId)
                ->orderBy('t.sort')->orderBy('t.name')
                ->get(['t.code', 't.name', 't.kelompok', 't.prefix', 'b.code as bu_code', 't.usage_unit', 't.default_life_months', 't.keywords', 't.is_active']);

            $out = [];
            foreach ($rows as $r) {
                $out[$r->code] = [
                    'code' => $r->code, 'name' => $r->name,
                    'kelompok' => isset(self::RULES[$r->kelompok]) ? $r->kelompok : 'lainnya',
                    'prefix' => $r->prefix, 'bu_code' => $r->bu_code, 'usage_unit' => $r->usage_unit,
                    'life' => $r->default_life_months, 'keywords' => $r->keywords, 'is_active' => (bool) $r->is_active,
                ];
            }
            foreach (self::BUILTIN as $code => $b) {
                $out[$code] ??= ['code' => $code, 'name' => $b['name'], 'kelompok' => $b['kelompok'], 'prefix' => $b['prefix'],
                    'bu_code' => null, 'usage_unit' => $b['usage_unit'], 'life' => null, 'keywords' => null, 'is_active' => true];
            }

            return $out;
        })();
    }

    public static function get(int $companyId, ?string $code): ?array
    {
        return $code === null ? null : (self::all($companyId)[$code] ?? null);
    }

    /** @return array<string, string> kode => nama (aktif saja, plus $keep bila sudah dipakai record). */
    public static function options(int $companyId, ?string $keep = null): array
    {
        return collect(self::all($companyId))
            ->filter(fn ($t) => $t['is_active'] || $t['code'] === $keep)
            ->mapWithKeys(fn ($t) => [$t['code'] => $t['name']])->all();
    }

    public static function label(int $companyId, ?string $code): string
    {
        return self::get($companyId, $code)['name'] ?? ($code ? Str::headline($code) : '–');
    }

    /** PT aktif: tenant panel, atau {tenant} di route PDF. */
    public static function currentCompanyId(): int
    {
        $tenant = \Filament\Facades\Filament::getTenant() ?? request()?->route('tenant');

        return (int) (is_object($tenant) ? $tenant->getKey() : 0);
    }

    /** Label jenis untuk PT aktif (dipakai view laporan & PDF). */
    public static function labelCurrent(?string $code): string
    {
        return $code === null || $code === '' ? 'Semua jenis' : self::label(self::currentCompanyId(), $code);
    }

    public static function kelompok(int $companyId, ?string $code): string
    {
        return self::get($companyId, $code)['kelompok'] ?? 'lainnya';
    }

    /** @param list<string> $kelompok @return list<string> kode jenis dalam kelompok tsb. */
    public static function codesIn(int $companyId, array $kelompok): array
    {
        return array_values(array_keys(array_filter(self::all($companyId), fn ($t) => in_array($t['kelompok'], $kelompok, true))));
    }

    /** Kode lini bisnis default: isian jenis, kalau kosong menurut kelompok. */
    public static function businessUnitCode(int $companyId, ?string $code): string
    {
        return self::get($companyId, $code)['bu_code'] ?? self::RULES[self::kelompok($companyId, $code)]['bu'];
    }

    /** @return array{0: AccountRole, 1: string} peran & kode akun Aset Tetap */
    public static function fixedAccount(int $companyId, ?string $code): array
    {
        return self::RULES[self::kelompok($companyId, $code)]['fixed'];
    }

    public static function akumulasiCode(int $companyId, ?string $code): string
    {
        return self::RULES[self::kelompok($companyId, $code)]['akum'];
    }

    /** Satuan pemakaian: isian jenis, kalau kosong menurut kelompok (jam/rit) atau null. */
    public static function usageUnit(int $companyId, ?string $code): ?string
    {
        return self::get($companyId, $code)['usage_unit'] ?? self::RULES[self::kelompok($companyId, $code)]['usage'];
    }

    public static function prefix(int $companyId, ?string $code): string
    {
        return (self::get($companyId, $code)['prefix'] ?? null) ?: strtoupper(substr(preg_replace('/[^a-z]/i', '', (string) $code), 0, 3)) ?: 'ALT';
    }

    /** Kode unik untuk jenis baru dari namanya ("Vibro Roller" → vibro_roller). */
    public static function codeFor(int $companyId, string $name): string
    {
        $base = Str::limit(Str::snake(Str::ascii(preg_replace('/[^A-Za-z0-9 ]/', ' ', $name))), 34, '') ?: 'jenis';
        $code = $base;
        for ($i = 2; isset(self::all($companyId)[$code]); $i++) {
            $code = "{$base}_{$i}";
        }

        return $code;
    }

    /** Isi jenis bawaan untuk PT baru. */
    public static function seed(int $companyId): void
    {
        $sort = 0;
        foreach (self::BUILTIN as $code => $b) {
            \App\Models\AssetType::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $companyId, 'code' => $code],
                ['name' => $b['name'], 'kelompok' => $b['kelompok'], 'prefix' => $b['prefix'], 'usage_unit' => $b['usage_unit'],
                    'default_life_months' => 96, 'is_active' => true, 'sort' => $sort += 10],
            );
        }
    }
}
