<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BusinessUnit;
use App\Models\Client;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Material;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mode "Salin dari PT yang sudah ada" saat Daftarkan PT Baru.
 *
 * Selalu disalin : COA (kode, induk, Peran, sub-kategori, arus kas, pajak,
 *                  aktif/nonaktif, catatan), lini bisnis, pemetaan akun.
 * Opsional       : material (TANPA stok & harga pokok rata-rata), klien,
 *                  vendor, karyawan (tanpa unit yang dipegang).
 * Tidak disalin  : transaksi, jurnal, saldo, invoice, kontrak, aset, hutang,
 *                  user, tanda tangan/cap.
 *
 * PT sumber hanya PT tempat user aktif sebagai Owner.
 */
class CompanyCopyService
{
    public const OPTIONAL = [
        'materials' => 'Material (tanpa stok)',
        'clients'   => 'Klien',
        'vendors'   => 'Vendor / Supplier',
        'employees' => 'Karyawan / Supir / Operator',
    ];

    /** @var array<string, int> jumlah yang disalin, untuk notifikasi */
    public array $report = [];

    /** PT yang boleh dijadikan sumber oleh user ini. */
    public static function sourceOptions(User $user): Collection
    {
        return $user->companies()
            ->wherePivot('is_active', true)
            ->wherePivot('role', 'owner')
            ->orderBy('name')
            ->get();
    }

    /** @param array<int, string> $include kunci dari self::OPTIONAL */
    public function copy(Company $source, Company $target, User $user, array $include = []): void
    {
        if (! self::sourceOptions($user)->contains('id', $source->id)) {
            throw ValidationException::withMessages([
                'copy_source_id' => 'Anda hanya bisa menyalin dari PT tempat Anda menjadi Owner.',
            ]);
        }
        if ($source->id === $target->id) {
            throw ValidationException::withMessages(['copy_source_id' => 'PT sumber dan PT baru tidak boleh sama.']);
        }

        $this->report = [];

        DB::transaction(function () use ($source, $target, $include) {
            $this->copyAccounts($source, $target);
            $this->copyRows(BusinessUnit::class, $source, $target, ['code', 'name', 'description', 'color', 'is_active'], 'business_units');
            // Jenis Aset (termasuk jenis tambahan PT sumber). Lini default tidak disalin (id berbeda per PT).
            $this->copyRows(\App\Models\AssetType::class, $source, $target,
                ['code', 'name', 'kelompok', 'prefix', 'usage_unit', 'default_life_months', 'keywords', 'is_active', 'sort'], 'asset_types');

            if (in_array('materials', $include, true)) {
                $this->copyRows(Material::class, $source, $target,
                    ['code', 'name', 'jenis', 'harga_per_satuan', 'satuan', 'notes', 'is_active'], 'materials',
                    ['current_stock' => 0, 'current_mac' => 0, 'harga_pokok' => 0]);
            }
            if (in_array('clients', $include, true)) {
                $this->copyRows(Client::class, $source, $target,
                    ['code', 'name', 'contact_person', 'phone', 'email', 'address', 'npwp', 'is_active'], 'clients');
            }
            if (in_array('vendors', $include, true)) {
                $this->copyRows(Vendor::class, $source, $target,
                    ['code', 'name', 'type', 'contact_person', 'phone', 'email', 'address', 'npwp', 'is_active'], 'vendors');
            }
            if (in_array('employees', $include, true)) {
                $this->copyRows(Employee::class, $source, $target,
                    ['employee_id', 'name', 'position', 'join_date', 'phone', 'is_active'], 'employees',
                    ['assigned_asset_id' => null]);
            }

            // Pengaturan operasional yang bukan identitas PT.
            if ($source->harga_solar_default !== null) {
                $target->forceFill(['harga_solar_default' => $source->harga_solar_default])->save();
            }
        });
    }

    private function copyAccounts(Company $source, Company $target): void
    {
        $accounts = Account::withoutGlobalScopes()
            ->where('company_id', $source->id)
            ->orderByRaw('LENGTH(code)')->orderBy('code')   // induk sebelum sub-akun
            ->get();

        $idMap = [];
        foreach ($accounts as $a) {
            $new = Account::withoutGlobalScopes()->updateOrCreate(
                ['company_id' => $target->id, 'code' => $a->code],
                [
                    'parent_code'        => $a->parent_code,
                    'name'               => $a->name,
                    'category'           => $a->category,
                    'sub_category'       => $a->sub_category,
                    'normal_balance'     => $a->normal_balance,
                    'cash_flow_category' => $a->cash_flow_category,
                    'role'               => $a->role,
                    'tax_type'           => $a->tax_type,
                    'is_active'          => $a->is_active,
                    'notes'              => $a->notes,
                ],
            );
            $idMap[$a->id] = $new->id;
        }
        $this->report['accounts'] = count($idMap);

        $mappings = AccountMapping::withoutGlobalScopes()->where('company_id', $source->id)->get();
        foreach ($mappings as $m) {
            if (! isset($idMap[$m->account_id])) {
                continue;
            }
            AccountMapping::withoutGlobalScopes()->updateOrCreate(
                ['company_id' => $target->id, 'transaction_type' => $m->transaction_type],
                ['account_id' => $idMap[$m->account_id]],
            );
        }
    }

    /**
     * @param class-string<\Illuminate\Database\Eloquent\Model> $model
     * @param array<int, string> $fields
     */
    private function copyRows(string $model, Company $source, Company $target, array $fields, string $key, array $overrides = []): void
    {
        $rows = $model::withoutGlobalScopes()->where('company_id', $source->id)->orderBy('id')->get();
        $keyField = in_array('code', $fields, true) ? 'code' : null;

        foreach ($rows as $row) {
            $data = collect($fields)->mapWithKeys(fn ($f) => [$f => $row->getAttribute($f)])->all() + $overrides;
            $data['company_id'] = $target->id;

            if ($keyField && $row->{$keyField} !== null) {
                $model::withoutGlobalScopes()->updateOrCreate(
                    ['company_id' => $target->id, $keyField => $row->{$keyField}],
                    $data,
                );
            } else {
                (new $model)->forceFill($data)->save();
            }
        }
        $this->report[$key] = $rows->count();
    }
}
