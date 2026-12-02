<?php

namespace Tests\Feature\Accounting;

use App\Enums\AccountRole;
use App\Enums\QuickTransactionType;
use App\Models\Account;
use Tests\TestCase;

/**
 * Jenis transaksi "Beban Perjalanan Dinas" dengan akun sendiri (masukan 2026-12-02).
 * Posting quick_tx sendiri diverifikasi di MySQL (enum document_type 'quick_tx'
 * tidak ada di skema SQLite test).
 */
class PerjalananDinasTest extends TestCase
{
    public function test_jenis_transaksi_dan_akun_perjalanan_dinas(): void
    {
        $company = $this->createTenant();
        $type = QuickTransactionType::BebanDinas;

        $this->assertSame('Beban Perjalanan Dinas', $type->label());
        $this->assertSame(AccountRole::OpexPerjalananDinas, $type->fixedRole());
        $this->assertSame('debit', $type->fixedSide());
        $this->assertSame(['kas', 'bank', 'utang', 'karyawan'], $type->allowedMethods());
        $this->assertTrue($type->isBeban());
        $this->assertFalse($type->isBebanHpp(), 'beban operasional, boleh lini UMUM');

        $acc = Account::findByRoleOrCode($type->fixedRole(), $type->fixedAccountCode(), $company->id);
        $this->assertSame('552900', $acc->code);
        $this->assertSame('beban_operasional', $acc->sub_category);

        // COA hasil import ("610006 Biaya Perjalanan dinas") dikenali dari namanya.
        $this->assertSame(AccountRole::OpexPerjalananDinas, AccountRole::suggestFromName('Biaya Perjalanan dinas'));

        // Arus Kas format LAK punya baris sendiri.
        $rows = collect(config('lak_mapping.pengeluaran_kantor.items'));
        $this->assertTrue($rows->contains(fn ($r) => in_array(AccountRole::OpexPerjalananDinas, $r['roles'], true)));
    }
}
