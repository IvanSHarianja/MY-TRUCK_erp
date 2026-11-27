<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\EmployeeAdvanceEntry;
use App\Models\User;
use App\Policies\Concerns\UsesRoleMatrix;

/** Kasbon karyawan: dicairkan / dibatalkan oleh keuangan (izin Transaksi & Beban). */
class EmployeeAdvanceEntryPolicy
{
    use UsesRoleMatrix;

    public function viewAny(User $user): bool { return $this->checkTenantAccess($user); }
    public function view(User $user, EmployeeAdvanceEntry $e): bool { return $this->checkTenantAccess($user); }
    public function create(User $user): bool { return $this->check($user, Permission::QuickTransaction); }
    public function update(User $user, EmployeeAdvanceEntry $e): bool { return false; }
    public function delete(User $user, EmployeeAdvanceEntry $e): bool { return $this->check($user, Permission::QuickTransaction); }
    public function deleteAny(User $user): bool { return false; }
}
