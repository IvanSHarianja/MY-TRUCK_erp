<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\OperationalCostRequest;
use App\Models\User;
use App\Policies\Concerns\UsesRoleMatrix;

/**
 * Pengajuan biaya operasional: dibuat dari log harian (bukan dari menu ini),
 * dibayar keuangan (izin Transaksi & Beban).
 */
class OperationalCostRequestPolicy
{
    use UsesRoleMatrix;

    public function viewAny(User $user): bool { return $this->checkTenantAccess($user); }
    public function view(User $user, OperationalCostRequest $r): bool { return $this->checkTenantAccess($user); }
    public function create(User $user): bool { return false; }
    public function update(User $user, OperationalCostRequest $r): bool { return $this->check($user, Permission::QuickTransaction); }
    public function delete(User $user, OperationalCostRequest $r): bool { return false; }
    public function deleteAny(User $user): bool { return false; }
}
